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

/**
 * État de la prod au moment de la simulation, qui décide de la façon dont la fusion s'y prendra.
 *
 * Le rapport l'annonce toujours en clair, nouvelle prod ou prod en service : une faute de frappe
 * dans MERGIT_TARGET_DIR se voit ainsi avant de répondre à « Lancer la fusion ? ».
 */
enum ProdState: string
{
    /** Dossier inexistant : nouvelle prod, le dossier sera créé puis rempli par clone du relais. */
    case Absent = 'absent';

    /** Dossier vide : nouvelle prod, remplie par clone du relais. */
    case Empty = 'empty';

    /** Prod en service sans historique : des fichiers mais aucun commit (pas de .git, ou .git créé par un dry-run). */
    case WithoutHistory = 'without-history';

    /** Prod en service : dépôt git avec au moins un commit. */
    case Versioned = 'versioned';

    /** @return bool True pour une nouvelle prod (dossier absent ou vide), que la fusion crée par clone. */
    public function isNew(): bool { return self::Absent === $this || self::Empty === $this; }
}
