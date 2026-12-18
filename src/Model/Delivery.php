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
 * Commit de livraison construit dans B, prêt à partir sur le relais.
 *
 * Quand le dossier décompressé ne change rien par rapport à la dernière livraison, aucun
 * commit n'est créé : la livraison est alors le sommet du relais lui-même ({@see self::isNew()}).
 */
final class Delivery
{
    /**
     * @param string      $sha        Commit livré.
     * @param string|null $parent     Sommet du relais sur lequel il est ancré ; null pour la toute première livraison.
     * @param string|null $sourceHead HEAD de B consigné dans le trailer Source-HEAD ; null si B n'a pas d'historique.
     * @param list<string> $keptLines  Lignes du .gitignore que la prod garde : les fichiers qu'elles protègent ont été laissés hors de la livraison.
     */
    public function __construct(
        public readonly string $sha,
        public readonly ?string $parent,
        public readonly ?string $sourceHead,
        public readonly array $keptLines = [],
    ) {}

    /** @return bool False si le dossier décompressé est identique à la dernière livraison (aucun commit créé). */
    public function isNew(): bool { return $this->sha !== $this->parent; }

    /** @return string Identifiant abrégé, pour l'affichage. */
    public function shortSha(): string { return substr($this->sha, 0, 7); }
}
