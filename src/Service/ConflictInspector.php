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

use Clchevrin\ProdMergit\Model\ConflictReport;
use Clchevrin\ProdMergit\Model\ConflictSide;
use Clchevrin\ProdMergit\Model\DeletionConflict;
use Clchevrin\ProdMergit\Model\MarkerConflict;

/**
 * Dresse l'état des conflits d'une fusion dans la prod : en cours ({@see self::inspect()}) ou simulée ({@see self::predict()}).
 *
 * Les marqueurs « <<<<<<< » ne suffisent pas : un fichier supprimé d'un côté et modifié de
 * l'autre, ou un binaire modifié des deux côtés, est en conflit sans en contenir aucun. Les
 * compter donnait 0, puis « add -A » tranchait sans rien dire. Le point de vérité est donc
 * l'index de git, qui garde pour chaque fichier non fusionné les versions prod et livraison.
 *
 * Utilisé par mergit:merge (simulation, puis juste après la fusion) et par mergit:audit (à chaque reprise).
 */
final class ConflictInspector
{
    /** Ouverture d'un bloc de conflit : exactement sept « < » en début de ligne, puis espace ou fin de ligne. */
    private const MARKER_PATTERN = '/^<{7}(?: |\r?$)/m';

    /** Type de message de « merge-tree » pour un binaire que git ne sait pas fusionner. */
    private const BINARY_CONFLICT = 'CONFLICT (binary)';

    /** @param GitRunner $git Exécution de git. */
    public function __construct(private readonly GitRunner $git) {}

    /**
     * Classe les fichiers encore non fusionnés du dépôt.
     *
     * @param string $repoDir Racine du dépôt où la fusion est en cours (la prod).
     *
     * @return ConflictReport Conflits classés ; rapport vide si aucune fusion n'est en cours.
     */
    public function inspect(string $repoDir): ConflictReport
    {
        $files       = $this->unmergedFiles($repoDir);
        $binaryPaths = [] === $files ? [] : $this->binaryPaths($repoDir);
        $root        = self::root($repoDir);
        $markers     = $deletions = $binaries = $resolved = [];

        foreach ($files as ['path' => $path, 'inProd' => $inProd, 'inDev' => $inDev]) {
            if ($inProd !== $inDev) {
                // Présent d'un seul côté : l'autre l'a supprimé pendant que celui-ci le modifiait.
                $deletions[] = new DeletionConflict($path, $inProd ? ConflictSide::Dev : ConflictSide::Prod);
            } elseif (!$inProd) {
                // Absent des deux côtés (renommages divergents) : rien à arbitrer, la suppression sera enregistrée.
                continue;
            } elseif (\in_array($path, $binaryPaths, true)) {
                $binaries[] = $path;
            } elseif (null !== ($found = $this->findMarkers("{$root}/{$path}"))) {
                $markers[] = new MarkerConflict($path, "{$root}/{$path}", $found[0], $found[1]);
            } else {
                // Marqueurs retirés à la main : il ne manque que l'indexation, faite au commit de fusion.
                $resolved[] = $path;
            }
        }

        return new ConflictReport($markers, $deletions, $binaries, $resolved);
    }

    /**
     * Classe les conflits qu'annonce une fusion simulée par « git merge-tree --write-tree -z ».
     *
     * Même classement qu'{@see self::inspect()}, mais rien n'est écrit sur le disque : les marqueurs
     * sont cherchés dans l'arbre résultat de la simulation. La ligne d'un {@see MarkerConflict} est
     * donc celle du fichier tel qu'il sera après la fusion. La liste « resolved » reste vide.
     *
     * @param string $repoDir Dépôt où la simulation a eu lieu (la prod).
     * @param string $output Sortie brute de « merge-tree --write-tree -z ».
     *
     * @return ConflictReport Conflits prévus ; rapport vide pour une fusion sans conflit.
     */
    public function predict(string $repoDir, string $output): ConflictReport
    {
        // Sortie -z : arbre, entrées « <mode> <sha> <étape>\t<chemin> » terminées par un champ vide, puis messages.
        $fields  = explode("\0", $output);
        $tree    = $fields[0];
        $files   = [];
        $current = null;
        $i       = 1;

        for (; isset($fields[$i]) && '' !== $fields[$i]; ++$i) {
            [$meta, $path] = explode("\t", $fields[$i], 2) + ['', ''];
            $stage         = substr($meta, -1);

            // Les étapes d'un même fichier se suivent : 1 = base commune, 2 = prod, 3 = livraison.
            if (null === $current || $current['path'] !== $path) {
                if (null !== $current) {
                    $files[] = $current;
                }
                $current = ['path' => $path, 'inProd' => false, 'inDev' => false];
            }
            $current['inProd'] = $current['inProd'] || '2' === $stage;
            $current['inDev']  = $current['inDev'] || '3' === $stage;
        }
        if (null !== $current) {
            $files[] = $current;
        }

        $binaryPaths = $this->binaryMessages($fields, $i + 1);
        $root        = self::root($repoDir);
        $markers     = $deletions = $binaries = [];

        foreach ($files as ['path' => $path, 'inProd' => $inProd, 'inDev' => $inDev]) {
            if ($inProd !== $inDev) {
                $deletions[] = new DeletionConflict($path, $inProd ? ConflictSide::Dev : ConflictSide::Prod);
            } elseif (!$inProd) {
                continue;
            } elseif (\in_array($path, $binaryPaths, true)) {
                $binaries[] = $path;
            } elseif (null !== ($found = $this->markersIn($this->git->run(['cat-file', 'blob', "{$tree}:{$path}"], $repoDir)->getOutput()))) {
                // La version fusionnée, marqueurs compris, est dans l'arbre résultat de la simulation.
                $markers[] = new MarkerConflict($path, "{$root}/{$path}", $found[0], $found[1]);
            } else {
                // Fichier que git laisse sans marqueur (lien symbolique, droits) : une version à choisir, comme un binaire.
                $binaries[] = $path;
            }
        }

        return new ConflictReport($markers, $deletions, $binaries);
    }

    /**
     * Lit dans l'index les fichiers non fusionnés et les côtés où chacun existe encore.
     *
     * Format porcelain v2 : une ligne par fichier, chemins bruts grâce à -z (sans -z, git
     * cite les chemins accentués en séquences octales).
     *
     * @return list<array{path: string, inProd: bool, inDev: bool}>
     */
    private function unmergedFiles(string $repoDir): array
    {
        $args  = ['--no-optional-locks', 'status', '--porcelain=v2', '-z', '--no-renames', '--untracked-files=no'];
        $files = [];

        foreach (explode("\0", $this->git->run($args, $repoDir)->getOutput()) as $record) {
            // « u <XY> <sub> <m1> <m2> <m3> <mW> <h1> <h2> <h3> <chemin> » : h2 = prod, h3 = livraison, zéros = absent.
            $fields = explode(' ', $record, 11);
            if ('u' === $fields[0] && isset($fields[10])) {
                $files[] = ['path' => $fields[10], 'inProd' => '' !== trim($fields[8], '0'), 'inDev' => '' !== trim($fields[9], '0')];
            }
        }

        return $files;
    }

    /**
     * Chemins que git traite en binaires entre la prod (HEAD) et la livraison (MERGE_HEAD).
     *
     * Git n'écrit aucun marqueur dans un binaire : il y laisse la version prod. Sans cette
     * liste, un binaire en conflit passerait pour un fichier texte déjà résolu.
     *
     * @return list<string>
     */
    private function binaryPaths(string $repoDir): array
    {
        $output = $this->git->run(['diff', '--numstat', '-z', '--no-renames', 'HEAD', 'MERGE_HEAD'], $repoDir)->getOutput();
        $paths  = [];

        foreach (explode("\0", $output) as $record) {
            // « ajouts\tsuppressions\tchemin » ; un binaire n'a pas de lignes : « -\t-\tchemin ».
            if (str_starts_with($record, "-\t-\t")) {
                $paths[] = substr($record, 4);
            }
        }

        return $paths;
    }

    /**
     * Relève, dans les messages de « merge-tree -z », les binaires que git n'a pas su fusionner.
     *
     * Chaque message forme un groupe « <nombre de chemins>, <chemins…>, <type>, <texte> ». Le type
     * est une chaîne stable, documentée par git pour être lue par un programme.
     *
     * @param list<string> $fields Sortie de merge-tree découpée sur NUL.
     * @param int $start Indice du premier groupe de messages.
     *
     * @return list<string>
     */
    private function binaryMessages(array $fields, int $start): array
    {
        $paths = [];
        $i     = $start;

        while (isset($fields[$i]) && '' !== $fields[$i]) {
            $count = max(0, (int) $fields[$i]);
            if (self::BINARY_CONFLICT === ($fields[$i + $count + 1] ?? '')) {
                array_push($paths, ...\array_slice($fields, $i + 1, $count));
            }
            $i += $count + 3;
        }

        return $paths;
    }

    /**
     * Repère les blocs de conflit d'un fichier texte.
     *
     * @return array{int, int}|null Ligne du premier marqueur et nombre de blocs ; null s'il n'en reste aucun.
     */
    private function findMarkers(string $file): ?array { return $this->markersIn(is_file($file) ? (string) file_get_contents($file) : ''); }

    /**
     * Repère les blocs de conflit d'un contenu texte.
     *
     * @return array{int, int}|null Ligne du premier marqueur et nombre de blocs ; null s'il n'y en a aucun.
     */
    private function markersIn(string $content): ?array
    {
        $count = (int) preg_match_all(self::MARKER_PATTERN, $content, $matches, \PREG_OFFSET_CAPTURE);

        return 0 === $count ? null : [substr_count(substr($content, 0, $matches[0][0][1]), "\n") + 1, $count];
    }

    /** @return string Racine du dépôt avec des « / », sans séparateur final. */
    private static function root(string $repoDir): string { return rtrim(str_replace('\\', '/', $repoDir), '/'); }
}
