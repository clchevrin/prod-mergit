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

/**
 * Travail du poste pas encore partagé : modifications non commitées, commits pas encore poussés.
 *
 * Cas concret : Alice corrige le titre de la page d'accueil sans commiter, et livre. Bob, à jour du dépôt, livre le
 * lendemain : le titre d'Alice disparaît de la prod, et rien ne l'annonce si Bob a lui aussi touché ce template.
 * Commiter et pousser avant de livrer est la règle de l'équipe ; mergit:pack la rappelle à Alice, au moment où elle
 * livre, sans l'empêcher de livrer.
 */
final class UnsharedWork
{
    /**
     * Fichiers modifiés, ajoutés ou supprimés que git n'a pas encore enregistrés ; ce que le .gitignore écarte n'en est pas.
     *
     * @param \Closure(string): bool|null $skip Vrai pour un chemin à ne pas compter (les archives de mergit:pack).
     *
     * @return list<string>|null Chemins relatifs à la racine du dépôt ; null si le projet n'est pas un dépôt git.
     */
    public static function uncommitted(GitRunner $git, string $projectDir, ?\Closure $skip = null): ?array
    {
        if (!file_exists("{$projectDir}/.git")) {
            return null;
        }
        $status = $git->run(['status', '--porcelain=v1', '-z', '--untracked-files=all'], $projectDir);
        if (!$status->isSuccessful()) {
            return null;
        }

        // « XY chemin », séparés par des NUL ; un renommage ou une copie (X dans l'index, Y sur le disque) est suivi de l'ancien chemin, qui ne compte pas.
        $fields = explode("\0", $status->getOutput());
        $paths  = [];
        for ($i = 0, $count = \count($fields); $i < $count; ++$i) {
            $entry = $fields[$i];
            if (\strlen($entry) < 4) {
                continue;
            }
            if (\in_array($entry[0], ['R', 'C'], true) || \in_array($entry[1], ['R', 'C'], true)) {
                ++$i;
            }
            $path = substr($entry, 3);
            if (null === $skip || !$skip($path)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Commits de la branche courante que sa branche distante n'a pas encore, d'après le dernier fetch.
     *
     * @return array{count: int, upstream: string}|null Null si la branche ne suit aucune branche distante, ou hors dépôt git.
     */
    public static function unpushed(GitRunner $git, string $projectDir): ?array
    {
        if (!file_exists("{$projectDir}/.git")) {
            return null;
        }
        $upstream = $git->run(['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{upstream}'], $projectDir);
        if (!$upstream->isSuccessful()) {
            return null;
        }
        $count = $git->run(['rev-list', '--count', '@{upstream}..HEAD'], $projectDir);

        return $count->isSuccessful() ? ['count' => (int) trim($count->getOutput()), 'upstream' => trim($upstream->getOutput())] : null;
    }
}
