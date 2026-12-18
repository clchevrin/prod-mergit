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
 * État des conflits d'une fusion en cours, classés selon ce qu'ils demandent.
 *
 * Marqueurs, suppressions, binaires et renommages attendent une décision humaine ; les fichiers
 * « résolus » n'ont plus qu'à être indexés au moment du commit de fusion.
 */
final class ConflictReport
{
    /**
     * @param list<MarkerConflict> $markers Fichiers texte contenant encore des marqueurs.
     * @param list<DeletionConflict> $deletions Fichiers supprimés d'un côté et modifiés de l'autre.
     * @param list<string> $binaries Binaires modifiés des deux côtés (chemins relatifs).
     * @param list<string> $resolved Fichiers où il ne reste rien à arbitrer, pas encore indexés.
     * @param list<RenameConflict> $renames Fichiers renommés des deux côtés, sous deux noms.
     */
    public function __construct(
        public readonly array $markers = [],
        public readonly array $deletions = [],
        public readonly array $binaries = [],
        public readonly array $resolved = [],
        public readonly array $renames = [],
    ) {}

    /** @return bool True s'il ne reste rien à arbitrer : le commit de fusion peut être créé. */
    public function isSettled(): bool { return 0 === $this->pendingCount(); }

    /** @return int Nombre de fichiers qui attendent encore une décision. */
    public function pendingCount(): int { return \count($this->markers) + \count($this->deletions) + \count($this->binaries) + \count($this->renames); }
}
