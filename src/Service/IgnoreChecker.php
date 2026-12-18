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
use Clchevrin\ProdMergit\Model\Dependency;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Lecture du .gitignore d'un projet : c'est lui qui décide de ce qui est livré, que le projet soit un dépôt git ou non.
 *
 * Les règles sont lues par un dépôt git temporaire, créé hors du projet : rien n'est écrit dans le projet.
 */
final class IgnoreChecker
{
    /** @param GitRunner $git Exécution de git. */
    public function __construct(private readonly GitRunner $git) {}

    /**
     * Dossiers de dépendances utilisés par le projet que son .gitignore laisse passer.
     *
     * @return list<Dependency>
     *
     * @throws DeploymentException
     */
    public function unignoredDependencies(string $projectDir): array
    {
        $used    = self::usedDependencies($projectDir);
        $missing = $this->notIgnored($projectDir, self::folders($used));

        return array_values(array_filter($used, static fn (Dependency $dependency): bool => \in_array("{$dependency->value}/", $missing, true)));
    }

    /**
     * Exclusions de mergit:pack présentes dans le projet que le .gitignore n'ignore pas : elles font partie de ce qui est livré.
     *
     * Une exclusion absente du projet (.idea sur un poste qui n'en a pas) n'a rien à vérifier.
     *
     * @param list<string> $paths Chemins exclus, relatifs à la racine.
     *
     * @return list<string> Les dossiers se terminent par « / ».
     *
     * @throws DeploymentException
     */
    public function deliveredExclusions(string $projectDir, array $paths): array { return $this->notIgnored($projectDir, self::presentPaths($projectDir, $paths)); }

    /**
     * Chemins que le .gitignore du projet n'ignore pas (un dossier se termine par « / »).
     *
     * @param list<string> $paths Chemins relatifs à la racine du projet.
     *
     * @return list<string>
     *
     * @throws DeploymentException
     */
    public function notIgnored(string $projectDir, array $paths): array
    {
        $missing = [];
        foreach ($this->statuses($projectDir, $paths) as $status) {
            if (!$status['ignored']) {
                $missing[] = $status['path'];
            }
        }

        return $missing;
    }

    /** @return list<Dependency> Dossiers de dépendances que le projet utilise ({@see Dependency::isUsedBy()}). */
    public static function usedDependencies(string $projectDir): array
    {
        return array_values(array_filter(Dependency::cases(), static fn (Dependency $dependency): bool => $dependency->isUsedBy($projectDir)));
    }

    /**
     * @param list<Dependency> $dependencies
     *
     * @return list<string> Leurs dossiers, terminés par « / » comme le veut le .gitignore.
     */
    public static function folders(array $dependencies): array { return array_map(static fn (Dependency $dependency): string => "{$dependency->value}/", $dependencies); }

    /**
     * Ceux des chemins qui existent dans le projet : un chemin absent n'a rien à vérifier.
     *
     * @param list<string> $paths Chemins relatifs à la racine.
     *
     * @return list<string> Les dossiers se terminent par « / ».
     */
    public static function presentPaths(string $projectDir, array $paths): array
    {
        $present = [];
        foreach ($paths as $path) {
            if (is_dir("{$projectDir}/{$path}")) {
                $present[] = "{$path}/";
            } elseif (file_exists("{$projectDir}/{$path}")) {
                $present[] = $path;
            }
        }

        return $present;
    }

    /**
     * Sort de chaque chemin dans le .gitignore du projet, lu par un seul dépôt temporaire.
     *
     * git ne sait appliquer un .gitignore qu'au sein d'un dépôt. Le projet n'en est pas forcément un, et rien ne
     * doit y être écrit : un dépôt vide est créé dans le dossier temporaire, son arbre de travail pointé sur le
     * projet (--work-tree), puis supprimé. Sans chemin à vérifier, git n'est pas appelé.
     *
     * @param list<string> $paths Chemins relatifs à la racine du projet (un dossier se termine par « / »).
     *
     * @return list<array{path: string, ignored: bool}> Dans l'ordre reçu.
     *
     * @throws DeploymentException
     */
    public function statuses(string $projectDir, array $paths): array
    {
        return [] === $paths ? [] : $this->withRepository(function (string $gitDir) use ($projectDir, $paths): array {
            $statuses = [];
            foreach ($paths as $path) {
                $check = $this->git->run(
                    ["--git-dir={$gitDir}/.git", "--work-tree={$projectDir}", 'check-ignore', '--quiet', '--no-index', '--', $path],
                    $projectDir,
                );
                // check-ignore : 0 = ignoré, 1 = livré, autre = erreur.
                if (0 !== $check->getExitCode() && 1 !== $check->getExitCode()) {
                    throw DeploymentException::gitFailed('Lecture du .gitignore impossible.', $check);
                }
                $statuses[] = ['path' => $path, 'ignored' => 0 === $check->getExitCode()];
            }

            return $statuses;
        });
    }

    /**
     * Chemins que des règles écartent, et la ligne qui décide pour chacun.
     *
     * Les règles sont lues comme un .gitignore posé à la racine ; la réponse ne dépend que de leur texte, pas de ce qui est sur le disque.
     *
     * @param string $rules Contenu du .gitignore ; la dernière ligne qui convient l'emporte.
     * @param list<string> $paths Chemins relatifs à la racine.
     *
     * @return list<array{path: string, line: string}>
     *
     * @throws DeploymentException
     */
    public function matches(string $rules, array $paths): array
    {
        return [] === $paths || '' === trim($rules) ? [] : $this->withRepository(function (string $gitDir) use ($rules, $paths): array {
            (new Filesystem())->dumpFile("{$gitDir}/.git/info/exclude", $rules);
            $check = $this->git->run(["--git-dir={$gitDir}/.git", "--work-tree={$gitDir}", 'check-ignore', '--no-index', '--verbose', '-z', '--stdin'], $gitDir, [], implode("\0", $paths));
            // check-ignore : 0 = au moins un chemin reconnu, 1 = aucun, autre = erreur.
            if (0 !== $check->getExitCode() && 1 !== $check->getExitCode()) {
                throw DeploymentException::gitFailed('Lecture des règles du .gitignore impossible.', $check);
            }

            // Pour chaque chemin reconnu : fichier de règles, numéro de ligne, ligne, chemin. Une ligne en « ! » le laisse passer.
            $matches = [];
            foreach (array_chunk(explode("\0", $check->getOutput()), 4) as $fields) {
                if (isset($fields[3]) && !str_starts_with($fields[2], '!')) {
                    $matches[] = ['path' => $fields[3], 'line' => $fields[2]];
                }
            }

            return $matches;
        });
    }

    /**
     * Prête un dépôt git vide, créé dans le dossier temporaire et supprimé ensuite.
     *
     * @template T
     *
     * @param \Closure(string): T $read Reçoit le dossier du dépôt.
     *
     * @return T
     *
     * @throws DeploymentException
     */
    private function withRepository(\Closure $read): mixed
    {
        $dir = str_replace('\\', '/', sys_get_temp_dir()) . '/prod-mergit-ignore-' . bin2hex(random_bytes(4));
        try {
            $this->git->mustRun(['init', '--quiet', $dir], sys_get_temp_dir(), 'Lecture du .gitignore impossible.');

            return $read($dir);
        } finally {
            try {
                (new Filesystem())->remove($dir);
            } catch (IOExceptionInterface) {
            }
        }
    }

    /**
     * @param list<Dependency> $dependencies Dossiers non ignorés.
     *
     * @return string Message d'erreur, avec les lignes à ajouter au .gitignore.
     */
    public static function explain(array $dependencies): string
    {
        $folders = implode(', ', array_map(static fn (Dependency $dependency): string => "{$dependency->value}/", $dependencies));
        $lines   = implode("\n", array_map(static fn (Dependency $dependency): string => "  /{$dependency->value}/", $dependencies));

        return "Le .gitignore du projet n'ignore pas {$folders}.\n"
            . "Les dépendances ne passent pas par git : mergit les archive à part en prod. Versionnées, elles\n"
            . "rempliraient le relais et seraient livrées deux fois. Ajoutez au .gitignore :\n{$lines}";
    }

    /**
     * @param list<string> $paths Exclusions de mergit:pack que le .gitignore n'ignore pas.
     *
     * @return string Message d'erreur.
     */
    public static function explainExclusions(array $paths): string
    {
        return 'Non ignoré par le .gitignore, donc livré : ' . implode(', ', $paths) . ".\n"
            . "L'exclure de l'archive le ferait passer pour supprimé, et la livraison suivante proposerait de le\n"
            . "supprimer de la prod. N'excluez que ce que le .gitignore ignore, ou ajoutez-le au .gitignore.";
    }
}
