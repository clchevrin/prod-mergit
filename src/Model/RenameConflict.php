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
 * Fichier renommé des deux côtés, sous deux noms différents : un seul est à garder.
 *
 * Cas concret : src/Aide.php devient src/AideEnLigne.php en dév, et src/Assistance.php en prod. Garder les deux déclarerait deux fois la même classe.
 */
final class RenameConflict
{
    /**
     * @param string $from Nom d'avant, relatif à la racine du dépôt, au format git (« / »).
     * @param string $inProd Nom donné en prod.
     * @param string $inDev Nom donné en dév.
     */
    public function __construct(public readonly string $from, public readonly string $inProd, public readonly string $inDev) {}
}
