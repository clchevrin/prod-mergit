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
 * Retour arrière de la prod : avant le dernier déploiement, ou avant le dernier rollback.
 *
 * La branche revient au commit visé, après un tag sur l'état courant. Pas de checkout d'un ancien
 * commit (HEAD détaché : un Delta prod fait ensuite serait perdu au retour) ni de « git revert » (une
 * fusion annulée par revert reste « déjà fusionnée » : la livraison suivante ne réappliquerait pas son
 * contenu). Seul le code revient en arrière : ce que le serveur a produit reste en place ({@see self::serverFiles()}).
 */
final class ProdRollback
{
    /** Préfixe du tag posé avant un rollback ; « --annuler » y revient. */
    public const TAG_PREFIX = 'avant-rollback-';

    /** Préfixe du tag posé avant l'annulation d'un rollback, pour pouvoir revenir sur l'annulation elle-même. */
    public const UNDO_TAG_PREFIX = 'avant-annulation-';

    /** @param GitRunner $git Exécution de git. */
    public function __construct(private readonly GitRunner $git) {}

    /**
     * Dernier déploiement : dernière fusion sur la ligne principale de la prod.
     *
     * Seuls les premiers parents comptent : une fusion faite en dév et transportée par une ancienne
     * livraison n'est pas un déploiement.
     *
     * @return string|null Commit de fusion, null si la prod n'en a reçu aucune.
     *
     * @throws DeploymentException
     */
    public function lastMerge(string $prodDir): ?string
    {
        $sha = $this->git->mustRun(['rev-list', '--first-parent', '--merges', '-n', '1', 'HEAD'], $prodDir, "Lecture de l'historique de la prod impossible.");

        return '' === $sha ? null : $sha;
    }

    /**
     * @return string|null Dernier tag posé par un rollback (horodatage le plus récent), null s'il n'y en a aucun.
     *
     * @throws DeploymentException
     */
    public function lastRollbackTag(string $prodDir): ?string
    {
        $tag = $this->git->mustRun(
            ['for-each-ref', '--sort=-refname', '--count=1', '--format=%(refname:short)', 'refs/tags/' . self::TAG_PREFIX . '*'],
            $prodDir,
            'Lecture des tags de la prod impossible.',
        );

        return '' === $tag ? null : $tag;
    }

    /**
     * Pose un tag sur l'état courant, puis ramène la prod au commit visé.
     *
     * @param string $tagPrefix {@see self::TAG_PREFIX} ou {@see self::UNDO_TAG_PREFIX}.
     * @param string $since Commit depuis lequel tout changement a été fait sur le serveur.
     *
     * @return array{tag: string, kept: list<string>} Tag posé, qui garde l'état quitté ; fichiers du serveur que le retour aurait changés.
     *
     * @throws DeploymentException
     */
    public function resetTo(string $prodDir, string $target, string $tagPrefix, string $since): array
    {
        $added = $this->paths(['diff-tree', '-r', '-z', '--no-renames', '--name-only', '--diff-filter=A', $target, 'HEAD'], $prodDir);
        $kept  = $this->serverFiles($prodDir, $target, $since, $added);
        $tree  = [] === $kept ? $target : (new SnapshotWriter($this->git))->compose($prodDir, $target, $kept, 'HEAD');

        $tag = $tagPrefix . date('Ymd-His');
        $this->git->mustRun(['tag', $tag, 'HEAD'], $prodDir, "Pose du tag de sauvegarde « {$tag} » impossible : rien n'a été modifié.");
        // Les fichiers d'abord, puis la branche : ce que garde le serveur ne quitte le disque à aucun moment.
        $this->git->mustRun(['read-tree', '--reset', '-u', $tree], $prodDir, "Retour à l'état visé impossible.");
        $this->git->mustRun(['reset', '--quiet', $target], $prodDir, "Retour à l'état visé impossible.");
        (new ProdHistory($this->git))->remember($prodDir);

        $changed = [] === $kept ? [] : [...$added, ...$this->paths(['diff', '--no-renames', '--name-only', '-z', 'HEAD'], $prodDir)];

        return ['tag' => $tag, 'kept' => array_values(array_intersect($kept, $changed))];
    }

    /**
     * Fichiers qui appartiennent au serveur, et gardent leur état actuel quel que soit l'état visé.
     *
     *   - Changé depuis $since et dans aucune livraison : files/contrat.pdf, déposé par un agent. Git le suit depuis le « Delta prod »
     *     suivant, mais il ne vient pas du projet.
     *   - Présent sans être suivi, alors que l'état visé en a une version : .env.local, retiré du projet puis recréé sur le serveur.
     *     Git n'en garde aucune copie, il serait remplacé pour de bon.
     *   - Ignoré par l'état visé : sa version d'alors n'est pas dans git. Le retirer laisserait le site sans ce fichier.
     *
     * @param list<string> $added Fichiers de l'état actuel absents de l'état visé.
     *
     * @return list<string>
     *
     * @throws DeploymentException
     */
    private function serverFiles(string $prodDir, string $target, string $since, array $added): array
    {
        $diff      = ['diff-tree', '-r', '-z', '--no-renames', '--name-only'];
        $changed   = array_values(array_intersect($this->paths([...$diff, $target, 'HEAD'], $prodDir), $this->paths([...$diff, $since, 'HEAD'], $prodDir)));
        $deposited = [] === $changed ? [] : array_diff($changed, $this->delivered($prodDir));

        // Sous Windows, src/foo.php « existe » aussi quand git suit src/Foo.php : le projet l'a renommé, le serveur n'a rien recréé.
        $present   = array_filter($this->paths([...$diff, '--diff-filter=D', $target, 'HEAD'], $prodDir), static fn (string $path): bool => is_file("{$prodDir}/{$path}") || is_link("{$prodDir}/{$path}"));
        $tracked   = [] === $present ? [] : array_flip(array_map(mb_strtolower(...), $this->paths(['ls-files', '-z'], $prodDir)));
        $recreated = array_filter($present, static fn (string $path): bool => !isset($tracked[mb_strtolower($path)]));

        $rules     = $this->git->run(['show', "{$target}:.gitignore"], $prodDir);
        $ignored   = $rules->isSuccessful() ? array_column((new IgnoreChecker($this->git))->matches($rules->getOutput(), $added), 'path') : [];

        return array_values(array_unique([...$deposited, ...$recreated, ...$ignored]));
    }

    /**
     * @return list<string> Chemins qu'une livraison a un jour apportés ou changés ; tout le reste vient du serveur.
     *
     * @throws DeploymentException
     */
    private function delivered(string $prodDir): array
    {
        $deliveries = $this->git->mustRun(['rev-list', '--grep=^' . DeliveryBuilder::SUBJECT, 'HEAD'], $prodDir, 'Lecture des livraisons impossible.');

        return '' === $deliveries ? [] : $this->paths(['diff-tree', '--stdin', '--root', '--no-commit-id', '-r', '-z', '--no-renames', '--name-only'], $prodDir, "{$deliveries}\n");
    }

    /**
     * @param list<string> $args Commande git dont la sortie est une liste de chemins séparés par NUL.
     *
     * @return list<string>
     *
     * @throws DeploymentException
     */
    private function paths(array $args, string $prodDir, ?string $input = null): array
    {
        $output = $this->git->mustRun($args, $prodDir, 'Comparaison avec l’état visé impossible.', [], $input);

        return array_values(array_filter(explode("\0", $output), static fn (string $path): bool => '' !== $path));
    }
}
