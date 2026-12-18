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
use Clchevrin\ProdMergit\Model\RenameConflict;

/**
 * Dresse l'état des conflits d'une fusion dans la prod : en cours ({@see self::inspect()}) ou simulée ({@see self::predict()}).
 *
 * Les marqueurs « <<<<<<< » ne suffisent pas : un fichier supprimé d'un côté et modifié de
 * l'autre, ou un binaire modifié des deux côtés, est en conflit sans en contenir aucun. Les
 * compter donnait 0, puis « add -A » tranchait sans rien dire. Le point de vérité est donc
 * l'index de git, qui garde pour chaque fichier non fusionné les versions prod et livraison.
 *
 * Utilisé par mergit:merge (simulation, puis juste après la fusion) et par mergit:audit (à chaque reprise).
 *
 * « Unmerged » décrit un fichier non fusionné par l'empreinte de ses versions (commune, prod, livraison), null là où il n'existe pas.
 *
 * @phpstan-type Unmerged array{path: string, base: string|null, prod: string|null, dev: string|null}
 */
final class ConflictInspector
{
    /**
     * Lignes que git écrit dans un fichier en conflit : ouverture, version commune (merge.conflictStyle=diff3), séparation, fermeture.
     * Sept signes, ou huit dans un fichier renommé des deux côtés.
     */
    private const MARKER_PATTERN = '/^(?:(?:<{7,8}|\|{7,8}|>{7,8})(?: .*)?|={7,8})$/m';

    /** Types de message de « merge-tree », documentés par git pour être lus par un programme. */
    private const BINARY_CONFLICT = 'CONFLICT (binary)';
    private const RENAME_CONFLICT = 'CONFLICT (rename/rename)';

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
        $files = $this->unmergedFiles($repoDir);
        if ([] === $files) {
            return new ConflictReport();
        }

        // Dans l'index, rien ne relie les trois noms d'un fichier renommé des deux côtés ; les messages de la fusion, si.
        $orphans  = array_filter($files, static fn (array $file): bool => null === $file['prod'] && null === $file['dev']);
        $messages = [] === $orphans ? [] : self::messages(explode("\0", $this->git->run(['merge-tree', '--write-tree', '-z', 'HEAD', 'MERGE_HEAD'], $repoDir)->getOutput()));
        $root     = self::root($repoDir);
        $merged   = [];
        foreach ($files as ['path' => $path]) {
            $merged[$path] = is_file("{$root}/{$path}") ? (string) file_get_contents("{$root}/{$path}") : '';
        }
        $report = $this->classify($repoDir, $files, $merged, $this->binaryPaths($repoDir), self::renames($messages));

        return new ConflictReport($report['markers'], $report['deletions'], $report['binaries'], $report['others'], $report['renames']);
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
        $fields = explode("\0", $output);
        $tree   = $fields[0];
        $files  = [];
        for ($i = 1; isset($fields[$i]) && '' !== $fields[$i]; ++$i) {
            [$meta, $path]    = explode("\t", $fields[$i], 2) + ['', ''];
            [, $sha, $stage]  = explode(' ', $meta, 3) + ['', '', ''];
            $files[$path]   ??= ['path' => $path, 'base' => null, 'prod' => null, 'dev' => null];
            // Étape 1 = version commune, 2 = prod, 3 = livraison.
            $files[$path][match ($stage) { '1' => 'base', '2' => 'prod', default => 'dev' }] = $sha;
        }
        if ([] === $files) {
            return new ConflictReport();
        }

        $files    = array_values($files);
        $messages = self::messages($fields);
        $blobs    = $this->contents($repoDir, array_map(static fn (array $file): string => "{$tree}:{$file['path']}", $files));
        $merged   = [];
        foreach ($files as ['path' => $path]) {
            $merged[$path] = $blobs["{$tree}:{$path}"] ?? '';
        }
        $binaryPaths = array_merge(...array_column(array_filter($messages, static fn (array $message): bool => self::BINARY_CONFLICT === $message['type']), 'paths'));
        $report      = $this->classify($repoDir, $files, $merged, $binaryPaths, self::renames($messages));

        // Fichier que git laisse sans marqueur (lien symbolique, droits) : une version à choisir, comme un binaire.
        return new ConflictReport($report['markers'], $report['deletions'], [...$report['binaries'], ...$report['others']], renames: $report['renames']);
    }

    /**
     * Répartit les fichiers non fusionnés selon ce qu'ils demandent.
     *
     * @param list<Unmerged> $files
     * @param array<string, string> $merged Contenu fusionné par chemin, avec ses marqueurs.
     * @param list<string> $binaryPaths Chemins que git traite en binaires.
     * @param list<RenameConflict> $renames Renommages divergents de la fusion.
     *
     * @return array{markers: list<MarkerConflict>, deletions: list<DeletionConflict>, binaries: list<string>, others: list<string>, renames: list<RenameConflict>}
     *         « others » : ni marqueur, ni suppression, ni binaire.
     */
    private function classify(string $repoDir, array $files, array $merged, array $binaryPaths, array $renames): array
    {
        $present = array_column($files, 'path');
        // Nom déjà choisi à l'audit : l'ancien n'est plus dans l'index, et le fichier gardé est un conflit comme un autre.
        $renames = array_values(array_filter($renames, static fn (RenameConflict $conflict): bool => \in_array($conflict->from, $present, true)));
        $renamed = array_merge(...array_map(static fn (RenameConflict $conflict): array => [$conflict->from, $conflict->inProd, $conflict->inDev], $renames));
        $root    = self::root($repoDir);
        $markers = $deletions = $binaries = $others = $texts = $versions = [];

        foreach ($files as $file) {
            ['path' => $path, 'prod' => $prod, 'dev' => $dev] = $file;
            if (\in_array($path, $renamed, true)) {
                continue;
            }
            if ((null === $prod) !== (null === $dev)) {
                // Présent d'un seul côté : l'autre l'a supprimé pendant que celui-ci le modifiait.
                $deletions[] = new DeletionConflict($path, null === $dev ? ConflictSide::Dev : ConflictSide::Prod);
            } elseif ($prod !== $dev && \in_array($path, $binaryPaths, true)) {
                $binaries[] = $path;
            } elseif ($prod !== $dev && [] !== self::markerLines($merged[$path] ?? '')) {
                $texts[]  = $file;
                $versions = [...$versions, ...array_filter([$file['base'], $prod, $dev], is_string(...))];
            } else {
                // Marqueurs retirés à la main, même contenu des deux côtés, ou absent des deux : il ne manque que l'indexation.
                $others[] = $path;
            }
        }

        $versions = $this->contents($repoDir, $versions);
        foreach ($texts as ['path' => $path, 'base' => $base, 'prod' => $prod, 'dev' => $dev]) {
            $found = self::leftovers($merged[$path] ?? '', null === $base ? null : $versions[$base] ?? '', $versions[(string) $prod] ?? '', $versions[(string) $dev] ?? '');
            if (null === $found) {
                $others[] = $path;
            } else {
                $markers[] = new MarkerConflict($path, "{$root}/{$path}", $found[0], $found[1]);
            }
        }

        return ['markers' => $markers, 'deletions' => $deletions, 'binaries' => $binaries, 'others' => $others, 'renames' => $renames];
    }

    /**
     * Lit dans l'index les fichiers non fusionnés et leurs versions.
     *
     * Format porcelain v2 : une ligne par fichier, chemins bruts grâce à -z (sans -z, git
     * cite les chemins accentués en séquences octales).
     *
     * @return list<Unmerged>
     */
    private function unmergedFiles(string $repoDir): array
    {
        $args  = ['--no-optional-locks', 'status', '--porcelain=v2', '-z', '--no-renames', '--untracked-files=no'];
        $files = [];

        foreach (explode("\0", $this->git->run($args, $repoDir)->getOutput()) as $record) {
            // « u <XY> <sub> <m1> <m2> <m3> <mW> <h1> <h2> <h3> <chemin> » : version commune, prod, livraison ; des zéros = absent.
            $fields = explode(' ', $record, 11);
            if ('u' === $fields[0] && isset($fields[10])) {
                $sha     = static fn (string $field): ?string => '' === trim($field, '0') ? null : $field;
                $files[] = ['path' => $fields[10], 'base' => $sha($fields[7]), 'prod' => $sha($fields[8]), 'dev' => $sha($fields[9])];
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
     * Lit les messages de « merge-tree -z » : des groupes « <nombre de chemins>, <chemins…>, <type>, <texte> », après la liste des fichiers en conflit.
     *
     * @param list<string> $fields Sortie de merge-tree découpée sur NUL.
     *
     * @return list<array{type: string, paths: list<string>}>
     */
    private static function messages(array $fields): array
    {
        $messages = [];
        $i        = (int) array_search('', $fields, true) + 1;

        while (isset($fields[$i]) && '' !== $fields[$i]) {
            $count      = max(0, (int) $fields[$i]);
            $messages[] = ['type' => $fields[$i + $count + 1] ?? '', 'paths' => \array_slice($fields, $i + 1, $count)];
            $i         += $count + 3;
        }

        return $messages;
    }

    /**
     * @param list<array{type: string, paths: list<string>}> $messages
     *
     * @return list<RenameConflict> Fichiers renommés des deux côtés : nom d'avant, nom en prod, nom en dév.
     */
    private static function renames(array $messages): array
    {
        $renames = [];
        foreach ($messages as ['type' => $type, 'paths' => $paths]) {
            if (self::RENAME_CONFLICT === $type && 3 === \count($paths)) {
                $renames[] = new RenameConflict(...$paths);
            }
        }

        return $renames;
    }

    /**
     * Lit plusieurs contenus en une seule commande : un premier déploiement sur une prod sans historique peut avoir des centaines de conflits.
     *
     * @param list<string> $objects Empreintes, ou « <arbre>:<chemin> ».
     *
     * @return array<string, string> Contenu par objet ; rien pour un objet introuvable.
     */
    private function contents(string $repoDir, array $objects): array
    {
        $objects  = array_values(array_unique($objects));
        $output   = [] === $objects ? '' : $this->git->run(['cat-file', '--batch'], $repoDir, [], implode("\n", $objects) . "\n")->getOutput();
        $contents = [];
        $offset   = 0;

        foreach ($objects as $object) {
            // « <empreinte> blob <taille> », puis le contenu ; « <objet> missing » s'il n'existe pas.
            $end    = strpos($output, "\n", $offset);
            $header = substr($output, $offset, (false === $end ? $offset : $end) - $offset);
            $offset = (int) $end + 1;
            if (1 === preg_match('/ blob (\d+)$/', $header, $match)) {
                $contents[$object] = substr($output, $offset, (int) $match[1]);
                $offset           += (int) $match[1] + 1;
            }
        }

        return $contents;
    }

    /**
     * Repère les marqueurs qui restent dans un contenu, sans prendre pour tels ceux que ses versions d'origine portaient déjà.
     *
     * Cas concret : une page d'aide cite « <<<<<<< HEAD » en début de ligne. Prise pour un conflit, elle bloquerait l'audit pour toujours.
     * À l'inverse, un « >>>>>>> » oublié, seul, casse la page en prod.
     *
     * @param string|null $base Version commune ; null si chaque côté a créé le fichier.
     *
     * @return array{int, int}|null Ligne du premier marqueur et nombre de blocs ; null s'il n'en reste aucun.
     */
    private static function leftovers(string $content, ?string $base, string $prod, string $dev): ?array
    {
        $count   = static fn (?string $version): array => array_count_values(array_column(self::markerLines($version ?? ''), 'text'));
        $inBase  = $count($base);
        $inProd  = $count($prod);
        $inDev   = $count($dev);
        $seen    = $blocks = [];
        $first   = null;

        foreach (self::markerLines($content) as ['text' => $text, 'line' => $line]) {
            $seen[$text] = ($seen[$text] ?? 0) + 1;
            $ofProd      = $inProd[$text] ?? 0;
            $ofDev       = $inDev[$text] ?? 0;
            // Citée par un côté, elle peut rester ; ajoutée par chacun, elle peut rester deux fois.
            if ($seen[$text] > max($ofProd, $ofDev, null === $base ? 0 : $ofProd + $ofDev - ($inBase[$text] ?? 0))) {
                $first           ??= $line;
                $blocks[$text[0]]  = ($blocks[$text[0]] ?? 0) + 1;
            }
        }

        return null === $first || [] === $blocks ? null : [$first, max($blocks)];
    }

    /** @return list<array{text: string, line: int}> Lignes d'un contenu qui ont la forme d'un marqueur de conflit. */
    private static function markerLines(string $content): array
    {
        $content = str_replace("\r", '', $content);
        preg_match_all(self::MARKER_PATTERN, $content, $matches, \PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $match): array => ['text' => $match[0], 'line' => substr_count($content, "\n", 0, $match[1]) + 1], $matches[0]);
    }

    /** @return string Racine du dépôt avec des « / », sans séparateur final. */
    private static function root(string $repoDir): string { return rtrim(str_replace('\\', '/', $repoDir), '/'); }
}
