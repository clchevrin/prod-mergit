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
use Clchevrin\ProdMergit\Model\ConflictSide;
use Clchevrin\ProdMergit\Model\RenameConflict;
use Clchevrin\ProdMergit\Model\Resolution;
use Clchevrin\ProdMergit\Model\Simulation;

/**
 * Côté prod : applique la livraison pour de bon, puis aide à boucler la fusion.
 *
 * Tout ce qui modifie la prod passe par ici : clone d'une nouvelle prod, commits « Baseline prod »
 * et « Delta prod », fusion, remise en place des suppressions refusées, arbitrage des conflits
 * sans marqueur, commit de déploiement et abandon.
 *
 * Les chemins sont passés à git en « --literal-pathspecs » : « rapport[1].pdf » désigne ce
 * fichier-là, et non un motif qui en attraperait d'autres.
 */
final class ProdMerger
{
    /** Trailer du commit de déploiement qui désigne le commit de livraison fusionné. */
    public const DELIVERY_TRAILER = 'Livraison';

    /** Clé de la configuration locale du dépôt (jamais versionnée) qui désigne une prod déployée par mergit. */
    public const PROD_MARK = 'mergit.prod';

    private readonly ProdHistory $history;

    /** @param GitRunner $git Exécution de git. */
    public function __construct(private readonly GitRunner $git) { $this->history = new ProdHistory($git); }

    /** @return string|null Message d'arrêt si le .git de la prod est abîmé (fichiers effacés à la main) ; null s'il est sain ou absent. */
    public function damage(string $prodDir): ?string
    {
        $damage = file_exists("{$prodDir}/.git") ? $this->git->damage($prodDir) : null;

        return null === $damage ? null : "Le .git de la prod est abîmé ({$damage}) :\n  {$prodDir}/.git\n\n"
            . "Déplacez-le hors du site, puis lancez « mergit:merge » depuis le dossier décompressé : mergit recréera l'historique à\n"
            . "partir de la dernière livraison connue. Aucun fichier du site n'est concerné.";
    }

    /** @return string|null Dernière livraison, remise sur un relais qui n'en avait plus aucune ({@see ProdHistory::restoreRelay()}). */
    public function restoreRelay(string $prodDir, string $relayDir): ?string { return $this->history->restoreRelay($prodDir, $relayDir); }

    /** @return bool True si la prod contient déjà cette livraison : il n'y a rien à fusionner. */
    public function contains(string $prodDir, string $delivery): bool { return $this->git->run(['merge-base', '--is-ancestor', $delivery, 'HEAD'], $prodDir)->isSuccessful(); }

    /**
     * Fichiers de la dernière livraison déployée qui n'existent plus dans la prod, commités comme supprimés ou non.
     *
     * @return list<string>
     */
    public function missingFiles(string $prodDir): array
    {
        $delivery = $this->history->deployed($prodDir);

        return null === $delivery ? [] : self::split($this->git->run(['diff', '--name-only', '-z', '--no-renames', '--diff-filter=D', $delivery], $prodDir)->getOutput());
    }

    /**
     * Remet dans la prod des fichiers de la livraison qui y ont été effacés, et le commite.
     *
     * @param list<string> $paths Chemins relatifs ({@see Simulation::$missing}).
     *
     * @return string Commit créé.
     *
     * @throws DeploymentException
     */
    public function restoreFiles(string $prodDir, string $delivery, array $paths): string
    {
        $this->withPaths($paths, fn (array $spec): string => $this->git->mustRun(
            ['--literal-pathspecs', 'checkout', $delivery, ...$spec],
            $prodDir,
            'Remise en place des fichiers absents impossible.',
        ));

        return $this->commit($prodDir, 'Remise en place de ' . \count($paths) . ' fichier(s) effacé(s) sur le serveur');
    }

    /**
     * « rev-parse » passe avant « config » : sur un dépôt que git refuse (dossier d'un autre compte), « config » se tait, et la prod
     * passerait pour un dossier quelconque.
     *
     * @return bool True si le dossier est une prod déployée par mergit. Sans MERGIT_TARGET_DIR, c'est ce qui
     *              distingue « lancé depuis la prod » d'un poste de dév ou d'un dossier décompressé non configuré.
     *
     * @throws DeploymentException
     */
    public function isProd(string $dir): bool
    {
        return file_exists("{$dir}/.git") && $this->git->run(['rev-parse', '--git-dir'], $dir)->isSuccessful()
            && 'true' === trim($this->git->run(['config', '--local', '--type=bool', '--get', self::PROD_MARK], $dir)->getOutput());
    }

    /**
     * Marque le dépôt comme prod : posé à l'installation, à la « Baseline prod » et à chaque fusion.
     *
     * @throws DeploymentException
     */
    private function mark(string $prodDir): void { $this->git->mustRun(['config', '--local', self::PROD_MARK, 'true'], $prodDir, 'Marquage de la prod impossible.'); }

    /**
     * Message du commit de déploiement : titre normé, puis trailers que mergit:log relira.
     *
     * @param string|null $message Message de l'option -m.
     * @param string $delivery Commit de livraison fusionné.
     * @param string|null $sourceHead HEAD de dév dont l'archive est issue ; null si B n'a pas d'historique.
     *
     * @return string « Déploiement 2026-12-08 09:10 — <message> », ligne vide, trailers.
     */
    public static function deploymentMessage(?string $message, string $delivery, ?string $sourceHead): string
    {
        $subject  = 'Déploiement ' . date('Y-m-d H:i') . (null === $message || '' === trim($message) ? '' : ' — ' . trim($message));
        $trailers = (null === $sourceHead ? '' : DeliveryBuilder::SOURCE_TRAILER . ": {$sourceHead}\n") . self::DELIVERY_TRAILER . ": {$delivery}\n";

        return "{$subject}\n\n{$trailers}";
    }

    /** @return bool True si une fusion attend d'être bouclée dans la prod (MERGE_HEAD présent). */
    public function mergeInProgress(string $prodDir): bool
    {
        return file_exists("{$prodDir}/.git") && $this->git->run(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'], $prodDir)->isSuccessful();
    }

    /**
     * Nouvelle prod (dossier absent ou vide) : crée le dossier au besoin, puis y clone le relais.
     *
     * @return int Nombre de fichiers déposés.
     *
     * @throws DeploymentException
     */
    public function install(string $prodDir, string $remote, string $relayDir): int
    {
        if (!is_dir($prodDir) && !@mkdir($prodDir, 0o777, true) && !is_dir($prodDir)) {
            throw new DeploymentException("Création du dossier de la prod impossible :\n  {$prodDir}");
        }

        $this->git->mustRun(['clone', '--quiet', '--origin', $remote, '--branch', 'main', $relayDir, '.'], $prodDir, "Clone du relais impossible dans la prod :\n  {$prodDir}");
        $this->mark($prodDir);
        $this->history->remember($prodDir);

        return \count(self::split($this->git->mustRun(['ls-files', '-z'], $prodDir, 'Lecture de la prod impossible.')));
    }

    /**
     * Prod en service sans historique : photographie ce qui est en place dans un commit « Baseline prod ».
     *
     * Rien n'est écrasé : la fusion qui suit confronte cet état à la livraison, fichier par fichier.
     *
     * @return string Commit « Baseline prod ».
     *
     * @throws DeploymentException
     */
    public function recordBaseline(string $prodDir, string $remote, string $relayDir): string
    {
        if (!file_exists("{$prodDir}/.git")) {
            $this->git->initRepository($prodDir);
        }
        $this->git->setRemote($prodDir, $remote, $relayDir);
        $this->mark($prodDir);
        DependencyStore::excludeFrom($this->git, $prodDir);

        // .git supprimé : la photo se pose sur la dernière livraison déployée, si elle est connue. La fusion sait alors ce que le
        // serveur a changé depuis, comme si le .git n'avait jamais disparu.
        $start = $this->history->startingPoint($prodDir);
        if (null !== $start) {
            $this->git->mustRun(['update-ref', 'HEAD', $start], $prodDir, 'Reprise de la dernière livraison impossible.');
        }
        $this->stage($prodDir, '--all');

        // Vide, la photo reste utile : c'est elle qui porte le premier commit de la prod.
        return $this->commit($prodDir, 'Baseline prod', allowEmpty: true);
    }

    /**
     * Prod versionnée : commite ce qui a été modifié directement sur le serveur (« Delta prod »).
     *
     * Sans ce commit, git refuserait de fusionner par-dessus des modifications non commitées ; avec
     * lui, elles entrent dans l'historique et un rollback les retrouve.
     *
     * @param bool $untracked False pour laisser de côté les fichiers non suivis : avant un rollback, un PDF
     *                        déposé par un agent n'a rien à voir avec le code qui revient en arrière.
     *
     * @return string|null Commit « Delta prod », null s'il n'y avait rien à commiter.
     *
     * @throws DeploymentException
     */
    public function recordLocalChanges(string $prodDir, bool $untracked = true): ?string
    {
        // Indexer d'abord, même sans vrai changement : un fichier dont seules les fins de ligne diffèrent ferait sinon
        // refuser la fusion (« local changes would be overwritten »). C'est l'index qui dit ensuite s'il y a à commiter.
        $this->stage($prodDir, $untracked ? '--all' : '--update');
        if ($this->git->run(['diff', '--cached', '--quiet'], $prodDir)->isSuccessful()) {
            return null;
        }

        return $this->commit($prodDir, 'Delta prod ' . date('Y-m-d H:i') . ' — modifications faites sur le serveur');
    }

    /**
     * Dit, sans rien écrire, si {@see self::recordLocalChanges()} aurait quelque chose à commiter.
     *
     * « git status » ne convient pas : il compare d'abord les tailles. Cas concret : cache:clear réécrit
     * config/reference.php avec des fins de ligne « \n » là où git l'avait extrait en « \r\n » ; status l'annonce
     * modifié, alors que son contenu, une fois les fins de ligne normalisées, est le même.
     *
     * @param bool $untracked False pour ne pas compter les fichiers non suivis.
     *
     * @throws DeploymentException
     */
    public function hasLocalChanges(string $prodDir, bool $untracked = true): bool
    {
        if (!$this->git->run(['diff', '--quiet', 'HEAD'], $prodDir)->isSuccessful()) {
            return true;
        }

        return $untracked && '' !== $this->git->mustRun(
            ['ls-files', '--others', '--exclude-standard', '--directory', '--no-empty-directory'],
            $prodDir,
            'Lecture de la prod impossible.',
        );
    }

    /**
     * Lance la fusion de la livraison sans la commiter, et prépare le message du commit de déploiement.
     *
     * Le message est déposé dans MERGE_MSG : si des conflits arrêtent la fusion, c'est lui que
     * mergit:audit reprendra pour la boucler.
     *
     * @param string $delivery Commit de livraison, déjà placé sur « main » du relais.
     * @param bool $unrelated True si la prod et la livraison n'ont aucun ancêtre commun.
     * @param string $message Message du commit de déploiement ({@see self::deploymentMessage()}).
     *
     * @throws DeploymentException
     */
    public function merge(string $prodDir, string $remote, string $delivery, bool $unrelated, string $message): void
    {
        $this->mark($prodDir);
        $this->git->mustRun(['fetch', '--no-tags', '--quiet', $remote, "+refs/heads/main:refs/remotes/{$remote}/main"], $prodDir, 'Récupération du relais impossible.');

        $args  = ['merge', '--no-commit', '--no-ff', ...($unrelated ? ['--allow-unrelated-histories'] : []), $delivery];
        $merge = $this->git->run($args, $prodDir, $this->git->identity($prodDir));

        // Conflits ou non, une fusion sans commit laisse MERGE_HEAD : son absence signale un vrai échec.
        if (!$this->mergeInProgress($prodDir)) {
            throw DeploymentException::gitFailed('Fusion impossible dans la prod.', $merge);
        }

        $file = $this->git->gitPath($prodDir, 'MERGE_MSG');
        if (false === file_put_contents($file, $message)) {
            throw new DeploymentException("Écriture du message de déploiement impossible :\n  {$file}");
        }
    }

    /**
     * Suppressions refusées : remet en place, depuis l'état d'avant la fusion, les fichiers que la livraison supprime.
     *
     * Les renommages ne sont pas concernés : un fichier renommé en dév change de nom, il n'est pas supprimé.
     *
     * @return list<string> Fichiers remis en place.
     *
     * @throws DeploymentException
     */
    public function keepDeletedFiles(string $prodDir): array
    {
        $deleted = self::split($this->git->mustRun(
            ['diff', '--cached', '--name-only', '-z', '-M', '--diff-filter=D', 'HEAD'],
            $prodDir,
            'Lecture de la fusion impossible.',
        ));

        if ([] !== $deleted) {
            $this->withPaths($deleted, fn (array $spec): string => $this->git->mustRun(
                ['--literal-pathspecs', 'checkout', 'HEAD', ...$spec],
                $prodDir,
                'Remise en place des fichiers supprimés impossible.',
            ));
        }

        return $deleted;
    }

    /**
     * Arbitre un conflit sans marqueur : fichier supprimé d'un côté et modifié de l'autre, ou binaire modifié des deux.
     *
     * @param string $path Chemin relatif du fichier.
     * @param Resolution $choice Décision ; « plus tard » ne touche à rien.
     * @param ConflictSide|null $deletedIn Côté qui a supprimé le fichier ; null pour un binaire présent des deux côtés.
     *
     * @throws DeploymentException
     */
    public function settle(string $prodDir, string $path, Resolution $choice, ?ConflictSide $deletedIn = null): void
    {
        if (Resolution::Later === $choice) {
            return;
        }

        $keepProd = Resolution::KeepProd === $choice;
        $present  = $keepProd ? ConflictSide::Prod !== $deletedIn : ConflictSide::Dev !== $deletedIn;
        $failure  = "Arbitrage impossible : {$path}";

        // Le côté retenu n'a plus le fichier : on enregistre sa suppression.
        if (!$present) {
            $this->git->mustRun(['--literal-pathspecs', 'rm', '--quiet', '--force', '--', $path], $prodDir, $failure);

            return;
        }

        $this->git->mustRun(['--literal-pathspecs', 'checkout', $keepProd ? '--ours' : '--theirs', '--', $path], $prodDir, $failure);
        $this->git->mustRun(['--literal-pathspecs', 'add', '--', $path], $prodDir, $failure);
    }

    /**
     * Arbitre un fichier renommé des deux côtés, sous deux noms : un seul est gardé, l'autre et l'ancien sont retirés.
     *
     * Git a déposé sous les deux noms le même contenu, déjà fusionné. Sous le nom gardé, le fichier redevient un conflit ordinaire, avec
     * ses trois versions d'origine : s'il porte des marqueurs, il reste à les arbitrer ; indexé tel quel, il partirait en prod avec eux.
     *
     * @throws DeploymentException
     */
    public function settleRename(string $prodDir, RenameConflict $conflict, Resolution $choice): void
    {
        if (Resolution::Later === $choice) {
            return;
        }

        [$kept, $dropped] = Resolution::KeepProd === $choice ? [$conflict->inProd, $conflict->inDev] : [$conflict->inDev, $conflict->inProd];
        $failure          = "Arbitrage impossible : {$conflict->from}";
        $versions         = [
            $this->git->mustRun(['--literal-pathspecs', 'ls-files', '--stage', '-z', '--', $conflict->from], $prodDir, $failure),
            $this->git->mustRun(['ls-tree', '-z', 'HEAD', '--', $conflict->inProd], $prodDir, $failure),
            $this->git->mustRun(['ls-tree', '-z', 'MERGE_HEAD', '--', $conflict->inDev], $prodDir, $failure),
        ];

        // Première entrée : retire ce que l'index sait du fichier. Puis une par version : 1 = commune, 2 = prod, 3 = livraison.
        $entries = '0 ' . str_repeat('0', 40) . "\t{$kept}\0";
        foreach ($versions as $index => $version) {
            if (1 !== preg_match('/^(\d{6}) (?:blob )?([0-9a-f]{40,64})/', $version, $match)) {
                throw new DeploymentException($failure);
            }
            $entries .= "{$match[1]} {$match[2]} " . ($index + 1) . "\t{$kept}\0";
        }

        $this->git->mustRun(['--literal-pathspecs', 'rm', '--quiet', '--force', '--', $conflict->from, $dropped], $prodDir, $failure);
        $this->git->mustRun(['update-index', '-z', '--index-info'], $prodDir, $failure, [], $entries);
    }

    /**
     * Boucle la fusion : indexe les fichiers arbitrés à la main, puis crée le commit de déploiement.
     *
     * Le message est celui de MERGE_MSG, préparé par {@see self::merge()}. Seuls les fichiers de la
     * fusion sont indexés, pas tout le dossier. Cas concret : un agent dépose un PDF pendant
     * l'arbitrage ; avec un « add -A », il entrerait dans le commit de déploiement, et un rollback
     * (retour au premier parent) l'effacerait du disque. Laissé de côté, il partira au prochain Delta prod.
     *
     * @param list<string> $resolved Fichiers où il ne reste rien à arbitrer, pas encore indexés.
     *
     * @return string Commit de déploiement.
     *
     * @throws DeploymentException
     */
    public function finalize(string $prodDir, array $resolved = []): string
    {
        if ([] !== $resolved) {
            $this->withPaths($resolved, fn (array $spec): string => $this->git->mustRun(
                ['--literal-pathspecs', 'add', '-A', ...$spec],
                $prodDir,
                'Indexation des fichiers arbitrés impossible.',
            ));
        }

        $this->git->mustRun(['commit', '--quiet', '--no-edit', '--cleanup=strip'], $prodDir, 'Commit de déploiement impossible.', $this->git->identity($prodDir));
        $this->history->remember($prodDir);

        return $this->git->mustRun(['rev-parse', 'HEAD'], $prodDir, 'Lecture de la prod impossible.');
    }

    /**
     * Abandonne la fusion en cours : fichiers et index reviennent à l'état d'avant la fusion.
     *
     * Le commit « Delta prod » éventuel reste : il porte les modifications faites sur le serveur.
     *
     * @throws DeploymentException
     */
    public function abort(string $prodDir): void
    {
        $this->git->mustRun(['merge', '--abort'], $prodDir, 'Abandon de la fusion impossible.');
    }

    /**
     * Indexe le contenu de la prod (.gitignore respecté).
     *
     * @param string $scope « --all » pour tout le dossier, « --update » pour les seuls fichiers déjà suivis.
     *
     * @throws DeploymentException
     */
    private function stage(string $prodDir, string $scope): void
    {
        $this->git->mustRun(['add', $scope], $prodDir, "Inventaire de la prod impossible (git add {$scope}) :\n  {$prodDir}");
    }

    /**
     * Commite ce qui est indexé.
     *
     * @return string Commit créé.
     *
     * @throws DeploymentException
     */
    private function commit(string $prodDir, string $subject, bool $allowEmpty = false): string
    {
        $this->git->mustRun(['commit', '--quiet', ...($allowEmpty ? ['--allow-empty'] : []), '-m', $subject], $prodDir, 'Commit impossible dans la prod.', $this->git->identity($prodDir));

        return $this->git->mustRun(['rev-parse', 'HEAD'], $prodDir, 'Lecture de la prod impossible.');
    }

    /**
     * Passe une liste de chemins à git par un fichier temporaire plutôt qu'en arguments.
     *
     * Cas concret : 900 suppressions refusées dépasseraient la longueur maximale d'une ligne de
     * commande Windows (32 767 caractères).
     *
     * @param list<string> $paths Chemins relatifs.
     * @param callable(list<string>): mixed $run Reçoit les options à ajouter à la commande git.
     *
     * @throws DeploymentException
     */
    private function withPaths(array $paths, callable $run): void
    {
        $file = sys_get_temp_dir() . '/mergit-paths-' . bin2hex(random_bytes(6));
        if (false === file_put_contents($file, implode("\0", $paths))) {
            throw new DeploymentException("Écriture de la liste de fichiers impossible :\n  {$file}");
        }

        try {
            $run(["--pathspec-from-file={$file}", '--pathspec-file-nul']);
        } finally {
            @unlink($file);
        }
    }

    /** @return list<string> Chemins d'une sortie git séparée par NUL. */
    private static function split(string $output): array
    {
        return array_values(array_filter(explode("\0", $output), static fn (string $path): bool => '' !== $path));
    }
}
