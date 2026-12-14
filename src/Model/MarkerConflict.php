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

namespace Clchevrin\ProdMergit\Model;

/** Fichier texte en conflit contenant encore des marqueurs « <<<<<<< ». */
final class MarkerConflict
{
    /**
     * @param string $path         Chemin relatif à la racine du dépôt, au format git (« / »).
     * @param string $absolutePath Chemin absolu sur le disque, avec des « / ».
     * @param int    $line         Ligne du premier marqueur.
     * @param int    $count        Nombre de blocs de conflit dans le fichier.
     */
    public function __construct(
        public readonly string $path,
        public readonly string $absolutePath,
        public readonly int $line,
        public readonly int $count,
    ) {}

    /** @return string « chemin:ligne » du premier marqueur, format que les terminaux et les IDE savent ouvrir. */
    public function location(): string { return "{$this->absolutePath}:{$this->line}"; }
}
