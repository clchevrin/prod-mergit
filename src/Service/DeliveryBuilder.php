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
use Clchevrin\ProdMergit\Model\Delivery;
use Clchevrin\ProdMergit\Model\SourceCheck;

/**
 * Côté B (le dossier décompressé) : prépare le dépôt et le relais, puis construit la livraison.
 *
 * La livraison est un commit ancré sur le sommet de « main » du relais, dont le contenu est
 * exactement celui du dossier (.gitignore respecté). Elle part d'abord sur une référence
 * temporaire, {@see self::PREVIEW_REF} : « main » n'est jamais écrit pour une simple simulation,
 * car c'est l'ancêtre de la prod, et le réécrire ensuite casserait la fusion suivante.
 */
final class DeliveryBuilder
{
    /** Référence du relais qui porte la livraison le temps de la simulation. */
    public const PREVIEW_REF = 'refs/mergit/apercu';

    /** Début du titre d'une livraison, qui la distingue des commits faits dans la prod. */
    public const SUBJECT = 'Livraison ';

    /** Trailer qui consigne, dans chaque livraison, le HEAD de dév dont l'archive est issue. */
    public const SOURCE_TRAILER = 'Source-HEAD';

    /**
     * @param GitRunner $git Exécution de git.
     * @param SnapshotWriter $snapshot Photographie du dossier.
     */
    public function __construct(private readonly GitRunner $git, private readonly SnapshotWriter $snapshot) {}

    /**
     * Crée le dépôt de B s'il n'existe pas (archive décompressée sans son .git).
     *
     * @return bool True si le dépôt vient d'être créé.
     *
     * @throws DeploymentException
     */
    public function prepareSource(string $sourceDir): bool
    {
        if (file_exists("{$sourceDir}/.git")) {
            $damage = $this->git->damage($sourceDir);
            if (null !== $damage) {
                throw new DeploymentException(
                    "Le .git du dossier décompressé est abîmé ({$damage}) :\n  {$sourceDir}/.git\n\n"
                    . 'Supprimez-le, puis relancez : mergit en recréera un. Les fichiers du projet ne sont pas concernés.',
                );
            }

            return false;
        }

        $this->git->initRepository($sourceDir);

        return true;
    }

    /**
     * Crée le relais bare s'il n'existe pas.
     *
     * @return bool True si le relais vient d'être créé.
     *
     * @throws DeploymentException Le chemin existe, n'est pas vide et n'est pas un relais bare.
     */
    public function prepareRelay(string $relayDir): bool
    {
        // Un relais, c'est un dépôt bare à la racine exacte du chemin (« --git-dir » vaut alors « . »).
        // Un dossier situé dans une copie de travail répondrait aussi à « rev-parse », au nom du dépôt parent.
        $damage = $this->relayDamage($relayDir);
        if (null !== $damage) {
            throw new DeploymentException($damage);
        }
        if (is_dir($relayDir)) {
            $answer = $this->git->run(['rev-parse', '--is-bare-repository', '--git-dir'], $relayDir)->getOutput();
            if ("true\n." === trim(str_replace("\r", '', $answer))) {
                return false;
            }
        }

        // Cas concret : MERGIT_RELAY_DIR désigne par erreur la prod ou un dossier de l'application. Un
        // « git init --bare » y sèmerait ses fichiers au milieu des autres, et l'envoi écrirait dans la prod.
        if (is_dir($relayDir) && [] !== array_diff(scandir($relayDir) ?: [], ['.', '..'])) {
            throw new DeploymentException(
                "Le chemin du relais existe, n'est pas vide et n'est pas un relais (dépôt git bare) :\n  {$relayDir}\n\n"
                . 'Vérifiez MERGIT_RELAY_DIR : il doit désigner un dossier dédié au relais (absent ou vide la première fois).',
            );
        }

        $this->git->initRepository($relayDir, bare: true);

        return true;
    }

    /** @return string|null Message d'arrêt si le dossier est un relais abîmé (fichiers effacés à la main) ; null sinon, y compris si ce n'est pas un relais. */
    public function relayDamage(string $relayDir): ?string
    {
        // « objects » et « refs » à la racine : c'est, ou c'était, un dépôt bare.
        $damage = is_dir("{$relayDir}/objects") && is_dir("{$relayDir}/refs") ? $this->git->damage($relayDir) : null;

        return null === $damage ? null : "Le relais est abîmé ({$damage}) :\n  {$relayDir}\n\n"
            . 'Renommez ce dossier, puis relancez : mergit recréera le relais et y remettra la dernière livraison connue de la prod.';
    }

    /**
     * Relie B au relais et y récupère la dernière livraison.
     *
     * @param string $sourceDir Dépôt de B.
     * @param string $remote Nom du remote.
     * @param string $relayDir Chemin du relais.
     *
     * @return string|null Sommet de « main » du relais, null si le relais n'a encore reçu aucune livraison.
     *
     * @throws DeploymentException
     */
    public function fetchRelayTip(string $sourceDir, string $remote, string $relayDir): ?string
    {
        $this->git->setRemote($sourceDir, $remote, $relayDir);

        $tip = $this->git->run(['rev-parse', '--verify', '--quiet', 'refs/heads/main'], $relayDir);
        if (!$tip->isSuccessful()) {
            return null;
        }

        $this->git->mustRun(
            ['fetch', '--no-tags', '--quiet', $remote, "+refs/heads/main:refs/remotes/{$remote}/main"],
            $sourceDir,
            'Lecture du relais impossible.',
        );

        return trim($tip->getOutput());
    }

    /**
     * Garde-fou multi-poste : l'archive doit contenir la dernière livraison.
     *
     * Cas concret : une v2 est livrée le 30/11 (Export.php ajouté, ContactController.php modifié).
     * Un autre poste packe ensuite depuis une branche qui ne l'a pas : sans ce contrôle, sa
     * livraison annulerait la modification du contrôleur sans rien dire. On vérifie donc que le
     * HEAD de dév consigné dans la dernière livraison figure dans l'historique de B. Pas
     * d'échappatoire : pour revenir en arrière, rollback en prod ou revert en dév.
     *
     * Exception : un B qui ne connaît pas du tout ce commit. C'est soit un poste qui n'a pas récupéré la dernière
     * livraison, soit un projet dont le .git a été recréé, et rien ne les distingue : la commande pose la question.
     *
     * @param string $sourceDir Dépôt de B.
     * @param string|null $relayTip Dernière livraison ({@see self::fetchRelayTip()}).
     * @param string|null $relayDir Relais où lire la dernière livraison quand elle n'a pas été récupérée dans B :
     *                              mergit:check vérifie ainsi l'archive sans rien écrire.
     *
     * @return SourceCheck Pourquoi l'archive peut partir.
     *
     * @throws DeploymentException L'archive ne contient pas la dernière livraison.
     */
    public function checkSource(string $sourceDir, ?string $relayTip, ?string $relayDir = null): SourceCheck
    {
        if (null === $relayTip) {
            return SourceCheck::FirstDelivery;
        }

        $readDir  = $relayDir ?? $sourceDir;
        $previous = $this->git->mustRun(
            ['show', '--no-patch', '--format=%(trailers:key=' . self::SOURCE_TRAILER . ',valueonly)', $relayTip],
            $readDir,
            'Lecture de la dernière livraison impossible.',
        );
        if ('' === trim($previous)) {
            return SourceCheck::NoTrailer;
        }

        if (null === $this->head($sourceDir)) {
            return SourceCheck::NoHistory;
        }

        // Code 0 : ancêtre (ou identique). Code 1 : non. Code 128 : commit absent de B.
        $previous = strtok(trim($previous), "\n") ?: '';
        if ($this->git->run(['merge-base', '--is-ancestor', $previous, 'HEAD'], $sourceDir)->isSuccessful()) {
            return SourceCheck::Verified;
        }
        if (!$this->git->run(['cat-file', '-e', "{$previous}^{commit}"], $sourceDir)->isSuccessful()) {
            return SourceCheck::Unknown;
        }

        // Date et titre mis en forme ici plutôt que par git : sous Windows, mieux vaut ne lui passer aucun accent.
        $last = $this->git->mustRun(['show', '--no-patch', '--format=%ct%x00%s', $relayTip], $readDir, 'Lecture de la dernière livraison impossible.');
        $last = explode("\0", $last, 2);
        $when = date('d/m/Y à H:i', (int) $last[0]);
        $what = $last[1] ?? '';

        throw new DeploymentException(
            "L'archive ne contient pas la livraison du {$when} (« {$what} »).\n\n"
            . "Elle a été packée depuis une branche ou un poste qui n'a pas récupéré cette livraison : la déployer\n"
            . "annulerait ses changements sans le dire. Récupérez-la en dév (commit " . substr($previous, 0, 7) . "), puis refaites\n"
            . 'un « mergit:pack ».',
        );
    }

    /**
     * @return string Contenu de B, tel qu'il serait livré (arbre git, .gitignore respecté).
     *
     * @throws DeploymentException
     */
    public function inventory(string $sourceDir): string { return $this->snapshot->tree($sourceDir); }

    /**
     * Construit le commit de livraison à côté de B, ancré sur la dernière livraison.
     *
     * @param string $sourceDir Dépôt de B.
     * @param string|null $relayTip Dernière livraison, null pour la première.
     * @param string|null $message Message de l'option -m.
     * @param string|null $tree Contenu de B, s'il a déjà été relevé ({@see self::inventory()}).
     * @param list<string> $without Fichiers à laisser de côté : la prod garde les siens.
     * @param list<string> $keptLines Lignes du .gitignore qui les protègent, à retenir en prod au moment de la fusion.
     *
     * @return Delivery Livraison ; le sommet du relais lui-même si le dossier n'apporte rien de nouveau.
     *
     * @throws DeploymentException
     */
    public function build(string $sourceDir, ?string $relayTip, ?string $message, ?string $tree = null, array $without = [], array $keptLines = []): Delivery
    {
        $head = $this->head($sourceDir);
        $tree = $tree ?? $this->inventory($sourceDir);
        if ([] !== $without) {
            $tree = $this->snapshot->compose($sourceDir, $tree, $without);
        }

        // Dossier identique à la dernière livraison : rien à commiter, on relivre celle-ci telle quelle.
        $lastTree = null === $relayTip ? null : $this->git->mustRun(['rev-parse', "{$relayTip}^{tree}"], $sourceDir, 'Lecture de la dernière livraison impossible.');
        if (null !== $relayTip && $tree === $lastTree) {
            return new Delivery($relayTip, $relayTip, $head, $keptLines);
        }

        $subject  = self::SUBJECT . date('Y-m-d H:i') . (null === $message || '' === trim($message) ? '' : ' — ' . trim($message));
        $trailers = null === $head ? [] : [self::SOURCE_TRAILER => $head];

        return new Delivery($this->snapshot->commit($sourceDir, $tree, $relayTip, $subject, $trailers), $relayTip, $head, $keptLines);
    }

    /**
     * Dépose la livraison sur la référence temporaire du relais, en écrasant un aperçu resté en plan.
     *
     * @throws DeploymentException
     */
    public function publishPreview(string $sourceDir, string $remote, Delivery $delivery): void
    {
        $this->git->mustRun(
            ['push', '--quiet', $remote, "+{$delivery->sha}:" . self::PREVIEW_REF],
            $sourceDir,
            'Envoi de la livraison sur le relais impossible.',
        );
    }

    /**
     * Place la livraison sur « main » du relais : elle devient la dernière livraison, ancêtre des suivantes.
     *
     * Toujours une avance rapide, puisque la livraison est ancrée sur le sommet lu juste avant. Si le
     * relais refuse, c'est qu'un autre envoi y est arrivé entre-temps : rien n'est forcé, et le
     * garde-fou Source-HEAD tranchera au prochain passage.
     *
     * @throws DeploymentException
     */
    public function promote(string $sourceDir, string $remote, Delivery $delivery): void
    {
        // Rien de nouveau depuis la dernière livraison : « main » la porte déjà.
        if (!$delivery->isNew()) {
            return;
        }

        $push = $this->git->run(['push', '--quiet', $remote, "{$delivery->sha}:refs/heads/main"], $sourceDir);
        if (!$push->isSuccessful()) {
            throw DeploymentException::gitFailed(
                "Le relais a refusé la livraison : un autre envoi y est sans doute arrivé pendant cette exécution.\n"
                . 'Relancez « mergit:merge » : le garde-fou vérifiera que cette archive contient la nouvelle livraison.',
                $push,
            );
        }
    }

    /** Retire la référence temporaire du relais ; sans effet si elle n'existe plus. */
    public function dropPreview(string $relayDir): void
    {
        $this->git->run(['update-ref', '-d', self::PREVIEW_REF], $relayDir);
    }

    /** @return string|null HEAD de B, null si B n'a encore aucun commit. */
    private function head(string $sourceDir): ?string
    {
        $head = $this->git->run(['rev-parse', '--verify', '--quiet', 'HEAD'], $sourceDir);

        return $head->isSuccessful() ? trim($head->getOutput()) : null;
    }
}
