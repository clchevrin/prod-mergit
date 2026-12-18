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
 * Photographie le contenu d'un dossier dans un commit, sans toucher au dépôt.
 *
 * Ni HEAD, ni la branche, ni l'index du dépôt ne bougent : l'inventaire se fait dans un index
 * jetable (GIT_INDEX_FILE), et le commit est créé par « commit-tree », qui n'est rattaché à
 * aucune référence. Cas concret : dans B, un « merge --dry-run » suivi d'un « merge » doivent
 * voir exactement la même archive ; si le premier avait déplacé HEAD, le second consignerait
 * un faux Source-HEAD et le garde-fou bloquerait à tort.
 *
 * Sert dans B (commit de livraison) et en prod (commit temporaire des modifications non commitées, état visé par un rollback).
 */
final class SnapshotWriter
{
    /** @param GitRunner $git Exécution de git. */
    public function __construct(private readonly GitRunner $git) {}

    /**
     * Inventorie le dossier comme le ferait « git add -A », .gitignore respecté, et renvoie l'arbre obtenu.
     *
     * L'index jetable part d'une copie de l'index du dépôt : les fichiers déjà suivis le restent
     * même s'ils correspondent au .gitignore (comme avec un vrai « add -A »), et git réutilise
     * les empreintes déjà calculées au lieu de relire tout le disque.
     *
     * @param string $repoDir Racine du dépôt (copie de travail).
     *
     * @return string Identifiant de l'arbre.
     *
     * @throws DeploymentException
     */
    public function tree(string $repoDir): string
    {
        $own = $this->ownIndex($repoDir);

        return $this->build($repoDir, function (string $index, array $env) use ($repoDir, $own): void {
            if (null !== $own && !copy($own, $index)) {
                throw new DeploymentException("Copie de l'index impossible vers le dossier temporaire : {$index}");
            }
            // Git relit un fichier aussi récent que son index. Datée d'aujourd'hui, la copie ferait passer pour inchangé un fichier
            // modifié dans la seconde qui a suivi un commit, sans changer de taille.
            if (null !== $own) {
                touch($index, (int) filemtime($own));
            }
            $this->git->mustRun(['add', '-A'], $repoDir, "Inventaire du dossier impossible (git add -A) : {$repoDir}", $env);
        });
    }

    /**
     * Compose un arbre à partir d'un autre : le même, sauf pour ces chemins.
     *
     * @param string $tree Arbre ou commit de départ.
     * @param non-empty-list<string> $paths Chemins à changer.
     * @param string|null $from Arbre ou commit où les prendre ; un chemin qui n'y est pas est retiré. Null pour les retirer tous.
     *
     * @return string Identifiant de l'arbre.
     *
     * @throws DeploymentException
     */
    public function compose(string $repoDir, string $tree, array $paths, ?string $from = null): string
    {
        return $this->build($repoDir, function (string $index, array $env) use ($repoDir, $tree, $paths, $from): void {
            $change  = null === $from ? ['rm', '--quiet', '--cached', '--force', '--ignore-unmatch'] : ['restore', '--staged', "--source={$from}"];
            $failure = "Construction de l'arbre impossible (git {$change[0]}) : {$repoDir}";
            $this->git->mustRun(['read-tree', $tree], $repoDir, $failure, $env);
            $this->git->mustRun(['--literal-pathspecs', ...$change, '--pathspec-from-file=-', '--pathspec-file-nul'], $repoDir, $failure, $env, implode("\0", $paths));
        });
    }

    /**
     * Construit un arbre dans un index jetable, retiré quoi qu'il arrive.
     *
     * @param \Closure(string, array<string, string>): void $fill Remplit l'index : son chemin, et les variables qui le désignent à git.
     *
     * @throws DeploymentException
     */
    private function build(string $repoDir, \Closure $fill): string
    {
        $index = sys_get_temp_dir() . '/mergit-index-' . bin2hex(random_bytes(6));
        $env   = ['GIT_INDEX_FILE' => $index];

        try {
            $fill($index, $env);

            return $this->git->mustRun(['write-tree'], $repoDir, "Construction de l'arbre impossible (git write-tree) : {$repoDir}", $env);
        } finally {
            if (is_file($index)) {
                @unlink($index);
            }
        }
    }

    /**
     * Crée un commit à partir d'un arbre, sans le rattacher à aucune branche.
     *
     * @param string $repoDir Dépôt où créer le commit.
     * @param string $tree Arbre à commiter.
     * @param string|null $parent Commit parent ; null pour un commit racine.
     * @param string $subject Première ligne du message.
     * @param array<string, string> $trailers Trailers ajoutés en fin de message (ex. ['Source-HEAD' => sha]).
     *
     * @return string Identifiant du commit.
     *
     * @throws DeploymentException
     */
    public function commit(string $repoDir, string $tree, ?string $parent, string $subject, array $trailers = []): string
    {
        $args = ['commit-tree', $tree, ...(null === $parent ? [] : ['-p', $parent]), '-m', $subject];

        if ([] !== $trailers) {
            $lines = array_map(static fn (string $key, string $value): string => "{$key}: {$value}", array_keys($trailers), $trailers);
            $args  = [...$args, '-m', implode("\n", $lines)];
        }

        return $this->git->mustRun($args, $repoDir, "Création du commit impossible (git commit-tree) : {$repoDir}", $this->git->identity($repoDir));
    }

    /** @return string|null Chemin absolu de l'index du dépôt, null s'il n'en a pas encore (dépôt sans commit ni add). */
    private function ownIndex(string $repoDir): ?string
    {
        $path = $this->git->gitPath($repoDir, 'index');

        return is_file($path) ? $path : null;
    }
}
