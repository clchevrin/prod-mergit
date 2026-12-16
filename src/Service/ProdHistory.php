<?php

/*
 * Ce fichier fait partie du paquet prod-mergit.
 *
 * Copyright (c) 2026 Communauté d'agglomération du Saint-Quentinois
 *
 * Licensed under the EUPL
 *
 * Vous pouvez obtenir une copie de la Licence à l'adresse :
 * https://interoperable-europe.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Clchevrin\ProdMergit\Service;

use Clchevrin\ProdMergit\Exception\DeploymentException;

/**
 * Lien entre la prod et le relais : de quelle livraison la prod est-elle issue, et comment le retrouver quand un des deux disparaît.
 *
 * Une fusion a besoin de l'ancêtre commun, la dernière livraison déployée. Sans lui, git ne sait plus qui de la dév ou du
 * serveur a modifié une ligne : tout ce qui diffère passe en conflit, et un fichier supprimé en dév reste en prod. Chacun
 * garde donc de quoi reconstruire l'autre :
 *   - .git de la prod supprimé : la dernière livraison est notée dans .mergit/livraison, le relais en a le contenu ;
 *   - relais supprimé : l'historique de la prod contient ses livraisons, la dernière est renvoyée sur un relais neuf ;
 *   - les deux supprimés : une copie des livraisons est rangée dans .mergit/livraison.bundle.
 * Si .mergit/ a disparu lui aussi, il ne reste rien à quoi se raccrocher : la fusion repart de zéro, sans rien écraser.
 */
final class ProdHistory
{
    /** Dernière livraison déployée, relative à la racine de la prod ; hors de git, elle survit à la suppression du .git. */
    private const MEMORY = '.mergit/livraison';

    /** Copie des livraisons jusqu'à celle-ci (git bundle) : de quoi refaire le relais quand le .git de la prod a disparu aussi. */
    private const COPY     = '.mergit/livraison.bundle';
    private const COPY_REF = 'refs/mergit/livraison';

    private const BLOCK_START = '# >>> prod-mergit : .gitignore de la dernière livraison';
    private const BLOCK_END   = '# <<< prod-mergit';

    /** @param GitRunner $git Exécution de git. */
    public function __construct(private readonly GitRunner $git) {}

    /**
     * Note la livraison dont la prod est issue, après une installation, une fusion ou un retour arrière.
     *
     * @throws DeploymentException
     */
    public function remember(string $prodDir): void
    {
        $file     = "{$prodDir}/" . self::MEMORY;
        $delivery = $this->deployed($prodDir);
        if (null === $delivery) {
            if (is_file($file)) {
                @unlink($file);
            }

            return;
        }
        DependencyStore::excludeFrom($this->git, $prodDir);

        // Simple filet de sécurité : s'il ne peut pas être écrit, le déploiement n'échoue pas pour autant.
        if (is_dir(\dirname($file)) || @mkdir(\dirname($file), 0o777, true)) {
            @file_put_contents($file, "{$delivery}\n");
            $this->git->run(['update-ref', self::COPY_REF, $delivery], $prodDir);
            $this->git->run(['bundle', 'create', '--quiet', self::COPY, self::COPY_REF], $prodDir);
        }
    }

    /**
     * Livraison à partir de laquelle reconstruire l'historique d'une prod dont le .git a disparu.
     *
     * @return string|null Null si elle n'a pas été notée, ou si le relais ne la connaît pas (relais recréé, autre projet).
     */
    public function startingPoint(string $prodDir): ?string
    {
        $file     = "{$prodDir}/" . self::MEMORY;
        $delivery = is_file($file) ? trim((string) file_get_contents($file)) : '';
        if (1 !== preg_match('/^[0-9a-f]{40,64}$/', $delivery)) {
            return null;
        }

        return $this->git->run(['cat-file', '-e', "{$delivery}^{commit}"], $prodDir)->isSuccessful() ? $delivery : null;
    }

    /**
     * Relais sans aucune livraison (supprimé puis recréé, ou vidé) : y remet la dernière que la prod a reçue.
     *
     * @return string|null Livraison remise sur le relais ; null s'il en a déjà une, ou si la prod n'en connaît pas.
     */
    public function restoreRelay(string $prodDir, string $relayDir): ?string
    {
        if (!is_dir($prodDir) || $this->git->run(['rev-parse', '--verify', '--quiet', 'refs/heads/main'], $relayDir)->isSuccessful()) {
            return null;
        }

        $delivery = file_exists("{$prodDir}/.git") ? $this->deployed($prodDir) : null;
        if (null !== $delivery) {
            return $this->git->run(['push', '--quiet', $relayDir, "{$delivery}:refs/heads/main"], $prodDir)->isSuccessful() ? $delivery : null;
        }

        // Prod sans historique non plus : reste la copie rangée à côté des archives de dépendances.
        $copy = realpath("{$prodDir}/" . self::COPY);
        if (false === $copy || !$this->git->run(['fetch', '--quiet', '--no-tags', str_replace('\\', '/', $copy), self::COPY_REF . ':refs/heads/main'], $relayDir)->isSuccessful()) {
            return null;
        }

        return trim($this->git->run(['rev-parse', 'refs/heads/main'], $relayDir)->getOutput());
    }

    /**
     * @return string|null Dernière livraison déployée, d'après l'historique de la prod ; null si elle n'en a reçu aucune.
     */
    public function deployed(string $prodDir): ?string
    {
        $log = $this->git->run(
            ['log', '--first-parent', '--format=%H%x00%s%x00%(trailers:key=' . ProdMerger::DELIVERY_TRAILER . ',valueonly,separator=%x2C)%x1e', 'HEAD'],
            $prodDir,
        );
        if (!$log->isSuccessful()) {
            return null;
        }

        foreach (explode("\x1e", $log->getOutput()) as $record) {
            $fields = explode("\0", trim($record, "\r\n"), 3);
            if (!isset($fields[2])) {
                continue;
            }
            // Une fusion nomme sa livraison ; une prod installée par clone repose directement sur la sienne.
            if ('' !== trim($fields[2])) {
                return trim($fields[2]);
            }
            if (str_starts_with($fields[1], 'Livraison ')) {
                return $fields[0];
            }
        }

        return null;
    }

    /**
     * Fait ignorer par la prod ce que le projet ignore, même si son .gitignore a disparu ou n'y a jamais été.
     *
     * Cas concret : le .gitignore de la prod est supprimé par erreur. Le « Delta prod » suivant commiterait vendor/, var/ et
     * surtout .env.local : suivie par git, la configuration du serveur serait effacée du disque par un rollback.
     *
     * @param string $delivery Livraison dont le .gitignore fait référence.
     *
     * @throws DeploymentException
     */
    public function adoptIgnore(string $prodDir, string $delivery): void
    {
        $ignore  = $this->git->run(['show', "{$delivery}:.gitignore"], $prodDir);
        $file    = $this->git->gitPath($prodDir, 'info/exclude');
        $content = is_file($file) ? (string) file_get_contents($file) : '';
        $kept    = rtrim((string) preg_replace('/^' . preg_quote(self::BLOCK_START, '/') . '.*?^' . preg_quote(self::BLOCK_END, '/') . '\R?/ms', '', $content));
        $block   = $ignore->isSuccessful() ? self::BLOCK_START . "\n" . trim(str_replace("\r", '', $ignore->getOutput())) . "\n" . self::BLOCK_END . "\n" : '';

        if (false === file_put_contents($file, "{$kept}\n{$block}")) {
            throw new DeploymentException("Écriture impossible :\n  {$file}");
        }
    }
}
