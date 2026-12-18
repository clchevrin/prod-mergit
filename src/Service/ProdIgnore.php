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
use Clchevrin\ProdMergit\Model\IgnoreGap;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Ce que la prod garde hors de git : son .gitignore fait foi, pas celui de la livraison.
 *
 * Cas concret : la ligne « /.env.local » disparaît du .gitignore en dév. Le .env.local du poste entre dans la livraison, et la fusion
 * remplacerait celui du serveur sans le dire : pour git, un fichier ignoré ne compte pas, il n'en garde aucune copie.
 */
final class ProdIgnore
{
    /** Lignes que la prod garde après un « non », relatif à sa racine ; hors de .git, elles survivent à sa suppression. */
    private const KEPT = '.mergit/gitignore';

    private const KEPT_HEADER = "# Lignes du .gitignore que cette prod garde, même si la livraison ne les a plus (réponse « non » à mergit:merge).\n"
        . "# Les fichiers qu'elles écartent restent hors de la livraison. Pour recevoir le sien, supprimer celui du serveur.\n";

    private const BLOCK_START = '# >>> prod-mergit : .gitignore de la dernière livraison';
    private const BLOCK_END   = '# <<< prod-mergit';

    private readonly IgnoreChecker $checker;

    /** @param GitRunner $git Exécution de git. */
    public function __construct(private readonly GitRunner $git) { $this->checker = new IgnoreChecker($git); }

    /**
     * Cherche les fichiers que la prod protège et que la livraison apporterait quand même.
     *
     * Ne compte pas : un fichier déjà livré (versionné des deux côtés, la fusion s'en occupe), ni un fichier que la livraison écarte
     * aussi dans son .gitignore (ajouté de force à git en dév, donc voulu).
     *
     * @param string $sourceDir Dépôt de B, relais récupéré.
     * @param string $tree Contenu de la livraison ({@see DeliveryBuilder::inventory()}).
     *
     * @throws DeploymentException
     */
    public function review(string $prodDir, string $sourceDir, string $tree): IgnoreGap
    {
        $prod    = self::read("{$prodDir}/.gitignore");
        $dev     = self::read("{$sourceDir}/.gitignore");
        $missing = array_values(array_diff(self::lines($prod), self::lines($dev)));
        $files   = array_values(array_filter($this->newFiles($prodDir, $sourceDir, $tree), static fn (string $path): bool => is_file("{$prodDir}/{$path}") || is_link("{$prodDir}/{$path}")));

        $kept    = array_column($this->checker->matches(self::read("{$prodDir}/" . self::KEPT), $files), 'path');
        // La ligne du .gitignore l'emporte sur info/exclude, qui sert si le .gitignore de la prod a été effacé.
        $guarded = $this->checker->matches(self::read("{$prodDir}/.git/info/exclude") . "\n{$prod}", array_values(array_diff($files, $kept)));
        $forced  = array_column($this->checker->matches($dev, array_column($guarded, 'path')), 'path');

        return new IgnoreGap($missing, array_values(array_filter($guarded, static fn (array $file): bool => !\in_array($file['path'], $forced, true))), $kept);
    }

    /**
     * Retient des lignes que la livraison n'a plus : la prod continue d'ignorer les fichiers qu'elles écartent, et ils ne sont plus livrés.
     *
     * @param string $delivery Livraison en cours.
     * @param list<string> $lines Lignes au format .gitignore.
     *
     * @throws DeploymentException
     */
    public function keep(string $prodDir, string $delivery, array $lines): void
    {
        $file    = "{$prodDir}/" . self::KEPT;
        $content = self::read($file);
        $new     = array_diff($lines, self::lines($content));
        try {
            (new Filesystem())->dumpFile($file, ('' === $content ? self::KEPT_HEADER : rtrim($content) . "\n") . implode("\n", $new) . "\n");
        } catch (IOExceptionInterface $e) {
            throw new DeploymentException("Écriture impossible :\n  {$file}\n" . $e->getMessage());
        }
        $this->adopt($prodDir, $delivery);
    }

    /**
     * Fait ignorer par la prod ce que le projet ignore, même si son .gitignore a disparu ou n'y a jamais été, et ce qu'elle garde pour elle.
     *
     * Cas concret : le .gitignore de la prod est supprimé par erreur. Le « Delta prod » suivant commiterait vendor/, var/ et
     * surtout .env.local : suivie par git, la configuration du serveur serait effacée du disque par un rollback.
     *
     * @param string $delivery Livraison dont le .gitignore fait référence.
     *
     * @throws DeploymentException
     */
    public function adopt(string $prodDir, string $delivery): void
    {
        $ignore = $this->git->run(['show', "{$delivery}:.gitignore"], $prodDir);
        $file   = $this->git->gitPath($prodDir, 'info/exclude');
        $own    = rtrim((string) preg_replace('/^' . preg_quote(self::BLOCK_START, '/') . '.*?^' . preg_quote(self::BLOCK_END, '/') . '\R?/ms', '', is_file($file) ? (string) file_get_contents($file) : ''));
        $rules  = trim(($ignore->isSuccessful() ? str_replace("\r", '', $ignore->getOutput()) : '') . "\n" . self::read("{$prodDir}/" . self::KEPT));
        $block  = '' === $rules ? '' : self::BLOCK_START . "\n{$rules}\n" . self::BLOCK_END . "\n";

        if (false === file_put_contents($file, "{$own}\n{$block}")) {
            throw new DeploymentException("Écriture impossible :\n  {$file}");
        }
    }

    /**
     * @return list<string> Fichiers de la livraison que la prod n'a encore reçus d'aucune autre ; tous, si elle ne sait plus ce qu'elle a reçu.
     *
     * @throws DeploymentException
     */
    private function newFiles(string $prodDir, string $sourceDir, string $tree): array
    {
        $last  = (new ProdHistory($this->git))->last($prodDir);
        $known = null !== $last && $this->git->run(['cat-file', '-e', "{$last}^{commit}"], $sourceDir)->isSuccessful();
        $args  = $known ? ['diff-tree', '-r', '-z', '--no-renames', '--name-only', '--diff-filter=A', $last, $tree] : ['ls-tree', '-r', '-z', '--name-only', $tree];

        return array_values(array_filter(explode("\0", $this->git->mustRun($args, $sourceDir, 'Lecture de la livraison impossible.')), static fn (string $path): bool => '' !== $path));
    }

    private static function read(string $file): string { return is_file($file) ? str_replace("\r", '', (string) file_get_contents($file)) : ''; }

    /** @return list<string> Lignes utiles d'un .gitignore : ni vides, ni commentaires. */
    private static function lines(string $rules): array
    {
        return array_values(array_unique(array_filter(array_map(rtrim(...), explode("\n", $rules)), static fn (string $line): bool => '' !== $line && '#' !== $line[0])));
    }
}
