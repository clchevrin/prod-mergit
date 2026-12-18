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

/** Écart entre le .gitignore de la prod et celui de la livraison, et ce qu'il entraîne pour les fichiers du serveur. */
final class IgnoreGap
{
    /**
     * @param list<string> $missing Lignes du .gitignore de la prod que la livraison n'a plus.
     * @param list<array{path: string, line: string}> $endangered Fichiers de la prod que la livraison remplacerait, et la ligne qui les en protège.
     * @param list<string> $kept Fichiers que la prod garde depuis un « non » précédent.
     */
    public function __construct(
        public readonly array $missing = [],
        public readonly array $endangered = [],
        public readonly array $kept = [],
    ) {}

    /** @return list<string> Fichiers en danger. */
    public function files(): array { return array_column($this->endangered, 'path'); }

    /** @return list<string> Lignes qui les protègent, chacune une fois. */
    public function lines(): array { return array_values(array_unique(array_column($this->endangered, 'line'))); }

    /** @return string Bilan en une ligne. */
    public function summary(): string
    {
        return match (true) {
            [] !== $this->endangered => \count($this->endangered) . ' fichier(s) de la prod que la livraison remplacerait',
            [] !== $this->kept       => \count($this->kept) . ' fichier(s) que la prod garde, laissé(s) hors de la livraison',
            [] !== $this->missing    => \count($this->missing) . " ligne(s) absente(s) de la livraison, aucun fichier de la prod n'est menacé",
            default                  => "aucun fichier de la prod n'est menacé",
        };
    }
}
