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
 * Ce que la fusion de la livraison changerait en prod, calculé sans toucher à ses fichiers.
 *
 * Les fichiers en conflit figurent dans {@see self::$conflicts} seulement, pas dans les listes
 * de changements : chaque chemin n'est compté qu'une fois.
 */
final class Simulation
{
    /**
     * @param ProdState $prodState État de la prod avant la fusion.
     * @param list<string> $added Fichiers qui apparaîtraient en prod.
     * @param list<string> $modified Fichiers dont le contenu changerait sans conflit.
     * @param list<string> $deleted Fichiers que la livraison supprime (soumis à confirmation lors de la fusion).
     * @param list<array{from: string, to: string}> $renamed Fichiers renommés.
     * @param ConflictReport $conflicts Conflits prévus.
     * @param bool $unrelated True si la prod et la livraison n'ont aucun ancêtre commun.
     * @param bool $localChanges True si des modifications de prod non commitées ont été prises en compte.
     * @param bool $repositoryCreated True si la simulation a dû créer le .git de la prod (aucun commit, aucun fichier touché).
     * @param int $prodFiles Fichiers de la prod pris en compte (suivis, ou non ignorés pour une prod sans historique) ; 0 pour une nouvelle prod.
     * @param string|null $prodHead Dernier commit de la prod, null si elle n'en a aucun.
     * @param list<string> $missing Fichiers de la livraison effacés sur le serveur, que la fusion ne remettrait pas : pour git, la
     *                              prod a choisi de les supprimer. Cas concret : src/Contact.php effacé par erreur en prod.
     * @param list<string> $kept Fichiers modifiés sur le serveur, qui resteraient différents de la livraison.
     * @param string|null $startingPoint Livraison retrouvée, d'où repart l'historique d'une prod dont le .git a disparu.
     */
    public function __construct(
        public readonly ProdState $prodState,
        public readonly array $added = [],
        public readonly array $modified = [],
        public readonly array $deleted = [],
        public readonly array $renamed = [],
        public readonly ConflictReport $conflicts = new ConflictReport(),
        public readonly bool $unrelated = false,
        public readonly bool $localChanges = false,
        public readonly bool $repositoryCreated = false,
        public readonly int $prodFiles = 0,
        public readonly ?string $prodHead = null,
        public readonly array $missing = [],
        public readonly array $kept = [],
        public readonly ?string $startingPoint = null,
    ) {}

    /** @return int Nombre de fichiers changés sans conflit. */
    public function changeCount(): int { return \count($this->added) + \count($this->modified) + \count($this->deleted) + \count($this->renamed); }

    /** @return bool True si la fusion n'aurait aucun effet sur la prod. */
    public function isNoop(): bool { return 0 === $this->changeCount() && 0 === $this->conflicts->pendingCount(); }
}
