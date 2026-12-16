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
 * Issue du garde-fou Source-HEAD quand il laisse passer l'archive.
 *
 * Le cas bloquant (archive qui ne contient pas la dernière livraison) n'en fait pas partie :
 * il lève une exception, sans échappatoire.
 */
enum SourceCheck: string
{
    /** L'historique de B contient le HEAD de dév de la dernière livraison. */
    case Verified = 'verified';

    /** Relais vide : il n'y a encore aucune livraison à retrouver. */
    case FirstDelivery = 'first-delivery';

    /** Dernière livraison sans trailer Source-HEAD (projet livré sans historique git) : rien à comparer. */
    case NoTrailer = 'no-trailer';

    /** B n'a aucun commit (archive sans .git) : vérification impossible. */
    case NoHistory = 'no-history';

    /** B a un historique, mais ne connaît pas du tout ce commit (.git recréé, ou poste en retard) : à confirmer par la personne. */
    case Unknown = 'unknown';
}
