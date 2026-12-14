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
 * Fichier supprimé d'un côté et modifié de l'autre : en conflit sans aucun marqueur.
 *
 * Cas concret : dév supprime src/Export.php pendant qu'un correctif y est fait en prod.
 * Garder ou supprimer est une décision humaine, que l'audit demandera.
 */
final class DeletionConflict
{
    /**
     * @param string $path Chemin relatif à la racine du dépôt, au format git (« / »).
     * @param ConflictSide $deletedIn Côté qui a supprimé le fichier (l'autre l'a modifié).
     */
    public function __construct(public readonly string $path, public readonly ConflictSide $deletedIn) {}
}
