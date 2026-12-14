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

/** Décision prise dans mergit:audit pour un conflit sans marqueur : fichier supprimé d'un côté, ou binaire. */
enum Resolution: string
{
    /** Garder ce qu'a la prod : sa version du fichier, ou son absence s'il y a été supprimé. */
    case KeepProd = 'prod';

    /** Prendre ce qu'apporte la livraison : sa version du fichier, ou son absence s'il a été supprimé en dév. */
    case TakeDev = 'dev';

    /** Ne rien trancher pour l'instant : le fichier reste en conflit et la fusion n'est pas bouclée. */
    case Later = 'later';
}
