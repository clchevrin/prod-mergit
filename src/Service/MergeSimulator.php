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
use Clchevrin\ProdMergit\Model\ConflictReport;
use Clchevrin\ProdMergit\Model\DeletionConflict;
use Clchevrin\ProdMergit\Model\MarkerConflict;
use Clchevrin\ProdMergit\Model\ProdState;
use Clchevrin\ProdMergit\Model\RenameConflict;
use Clchevrin\ProdMergit\Model\Simulation;

/**
 * Côté prod : calcule ce que la fusion d'une livraison changerait, sans toucher aux fichiers.
 *
 * La fusion est jouée par « git merge-tree --write-tree », qui produit l'arbre résultat et la
 * liste des conflits sans écrire ni dans la copie de travail, ni dans l'index, ni dans HEAD.
 * Les modifications de prod non commitées sont incluses via un commit temporaire, construit à
 * côté ({@see SnapshotWriter}) : la simulation porte sur ce qui est réellement sur le disque.
 *
 * Seul effet de bord : une prod qui a des fichiers mais pas de .git reçoit un « git init »
 * relié au relais — aucun commit, aucun fichier modifié.
 */
final class MergeSimulator
{
    /**
     * @param GitRunner $git Exécution de git.
     * @param SnapshotWriter $snapshot Photographie de la prod.
     * @param ConflictInspector $inspector Classement des conflits prévus.
     */
    public function __construct(
        private readonly GitRunner $git,
        private readonly SnapshotWriter $snapshot,
        private readonly ConflictInspector $inspector,
    ) {}

    /**
     * Simule la fusion de la livraison dans la prod.
     *
     * @param string $prodDir Prod ciblée.
     * @param string $remote Nom du remote vers le relais.
     * @param string $relayDir Chemin du relais.
     * @param string $delivery Commit de livraison, déposé sur {@see DeliveryBuilder::PREVIEW_REF}.
     *
     * @return Simulation Changements et conflits prévus.
     *
     * @throws DeploymentException
     */
    public function simulate(string $prodDir, string $remote, string $relayDir, string $delivery): Simulation
    {
        if (self::isEmpty($prodDir)) {
            if (is_dir($prodDir)) {
                $this->git->tryFolder($prodDir);
            }

            // Nouvelle prod : rien à fusionner, elle sera créée par clone et tout le contenu de la livraison y arrivera.
            $files = $this->git->mustRun(['ls-tree', '-r', '-z', '--name-only', $delivery], $relayDir, 'Lecture de la livraison impossible.');

            return new Simulation(is_dir($prodDir) ? ProdState::Empty : ProdState::Absent, added: self::split($files));
        }

        $created = !file_exists("{$prodDir}/.git");
        if ($created) {
            $this->git->initRepository($prodDir);
        }
        DependencyStore::excludeFrom($this->git, $prodDir);

        $this->git->setRemote($prodDir, $remote, $relayDir);
        $this->fetch($prodDir, $remote, $delivery);
        (new ProdIgnore($this->git))->adopt($prodDir, $delivery);

        // L'état réel de la prod : HEAD s'il n'y a rien en attente, sinon un commit temporaire qui l'inclut. Sans HEAD
        // (.git disparu), ce commit repart si possible de la dernière livraison déployée.
        $head         = $this->head($prodDir);
        $start        = null === $head ? (new ProdHistory($this->git))->startingPoint($prodDir) : null;
        $tree         = $this->snapshot->tree($prodDir);
        $localChanges = null !== $head && $tree !== $this->git->mustRun(['rev-parse', "{$head}^{tree}"], $prodDir, 'Lecture de la prod impossible.');
        $prod         = null !== $head && !$localChanges
            ? $head
            : $this->snapshot->commit($prodDir, $tree, $head ?? $start, 'Simulation mergit : état actuel de la prod (commit temporaire)');

        // Sans ancêtre commun (premier déploiement, .git recréé), git refuse de fusionner si on ne l'y autorise pas.
        $unrelated = !$this->git->run(['merge-base', $prod, $delivery], $prodDir)->isSuccessful();
        $merge     = $this->git->run(['merge-tree', '--write-tree', '-z', ...($unrelated ? ['--allow-unrelated-histories'] : []), $prod, $delivery], $prodDir);

        // Code 0 : fusion propre ; 1 : conflits ; au-delà : la simulation elle-même a échoué.
        if (!\in_array($merge->getExitCode(), [0, 1], true)) {
            throw DeploymentException::gitFailed('Simulation de la fusion impossible (git merge-tree).', $merge);
        }

        $output    = $merge->getOutput();
        $result    = explode("\0", $output, 2)[0];
        $conflicts = $this->inspector->predict($prodDir, $output);
        $changes   = $this->changes($prodDir, $prod, $result, self::conflictedPaths($conflicts));
        $drift     = $this->changes($prodDir, $delivery, $result, self::conflictedPaths($conflicts), renames: false);
        $files     = $this->git->mustRun(['ls-tree', '-r', '-z', '--name-only', $prod], $prodDir, 'Lecture de la prod impossible.');

        return new Simulation(
            null === $head ? ProdState::WithoutHistory : ProdState::Versioned,
            $changes['added'],
            $changes['modified'],
            $changes['deleted'],
            $changes['renamed'],
            $conflicts,
            $unrelated,
            $localChanges,
            $created,
            \count(self::split($files)),
            $head,
            $drift['deleted'],
            $drift['modified'],
            $start,
        );
    }

    /**
     * Récupère la livraison depuis la référence temporaire du relais et vérifie que c'est bien la nôtre.
     *
     * Cas concret : deux personnes lancent un dry-run sur le même relais à quelques secondes
     * d'écart. La seconde écrase la référence temporaire : sans ce contrôle, la première simulerait
     * la livraison de l'autre sans s'en apercevoir.
     *
     * @throws DeploymentException
     */
    private function fetch(string $prodDir, string $remote, string $delivery): void
    {
        $this->git->mustRun(['fetch', '--no-tags', '--quiet', $remote, DeliveryBuilder::PREVIEW_REF], $prodDir, 'Récupération de la livraison impossible.');

        if ($delivery !== $this->git->mustRun(['rev-parse', 'FETCH_HEAD'], $prodDir, 'Récupération de la livraison impossible.')) {
            throw new DeploymentException(
                "La livraison déposée sur le relais a été remplacée pendant la simulation : un autre « mergit:merge »\n"
                . 'vient sans doute d’être lancé sur ce relais. Relancez la commande.',
            );
        }
    }

    /**
     * Classe ce qui change entre un état (la prod, ou la livraison) et le résultat de la fusion, hors fichiers en conflit.
     *
     * @param list<string> $conflicted Chemins déjà comptés comme conflits.
     * @param bool $renames False pour compter un renommage comme une suppression et un ajout.
     *
     * @return array{added: list<string>, modified: list<string>, deleted: list<string>, renamed: list<array{from: string, to: string}>}
     *
     * @throws DeploymentException
     */
    private function changes(string $prodDir, string $from, string $result, array $conflicted, bool $renames = true): array
    {
        $diff    = $this->git->mustRun(['diff-tree', '-r', '-z', '--name-status', $renames ? '-M' : '--no-renames', $from, $result], $prodDir, 'Comparaison avec la prod impossible.');
        $fields  = explode("\0", $diff);
        $changes = ['added' => [], 'modified' => [], 'deleted' => [], 'renamed' => []];

        // Sortie -z : « <statut>, <chemin> », ou « R<score>, <ancien>, <nouveau> » pour un renommage.
        $i = 0;
        while (isset($fields[$i]) && '' !== $fields[$i]) {
            $status = substr($fields[$i], 0, 1);
            $path   = $fields[$i + 1] ?? '';
            $target = 'R' === $status ? ($fields[$i + 2] ?? '') : $path;
            $i     += 'R' === $status ? 3 : 2;

            if (\in_array($path, $conflicted, true) || \in_array($target, $conflicted, true)) {
                continue;
            }

            if ('A' === $status) {
                $changes['added'][] = $path;
            } elseif ('D' === $status) {
                $changes['deleted'][] = $path;
            } elseif ('R' === $status) {
                $changes['renamed'][] = ['from' => $path, 'to' => $target];
            } else {
                // M (contenu), T (type : fichier devenu lien, ou l'inverse).
                $changes['modified'][] = $path;
            }
        }

        return $changes;
    }

    /** @return string|null HEAD de la prod, null si elle n'a encore aucun commit. */
    private function head(string $prodDir): ?string
    {
        $head = $this->git->run(['rev-parse', '--verify', '--quiet', 'HEAD'], $prodDir);

        return $head->isSuccessful() ? trim($head->getOutput()) : null;
    }

    /** @return list<string> Tous les chemins cités par le rapport de conflits. */
    private static function conflictedPaths(ConflictReport $report): array
    {
        return [
            ...array_map(static fn (MarkerConflict $conflict): string => $conflict->path, $report->markers),
            ...array_map(static fn (DeletionConflict $conflict): string => $conflict->path, $report->deletions),
            ...$report->binaries,
            ...array_merge(...array_map(static fn (RenameConflict $conflict): array => [$conflict->from, $conflict->inProd, $conflict->inDev], $report->renames)),
        ];
    }

    /** @return list<string> Chemins d'une sortie git séparée par NUL. */
    private static function split(string $output): array
    {
        return array_values(array_filter(explode("\0", $output), static fn (string $path): bool => '' !== $path));
    }

    /** True si le dossier n'existe pas ou ne contient rien. */
    private static function isEmpty(string $dir): bool { return !is_dir($dir) || [] === array_diff(scandir($dir) ?: [], ['.', '..']); }
}
