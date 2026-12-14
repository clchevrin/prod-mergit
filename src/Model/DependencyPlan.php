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
 * Point sur un dossier de dépendances : ce que le code de la prod attend, ce qui est en place, et d'où le tirer.
 *
 * Une version est le début de l'empreinte git du fichier de lock : la même sur le poste de dév et sur
 * le serveur, quelles que soient les fins de ligne du fichier sur le disque.
 */
final class DependencyPlan
{
    /**
     * @param Dependency $dependency Dossier concerné.
     * @param string|null $wanted Version attendue par le code ; null si le fichier de lock n'y est pas versionné.
     * @param string|null $installed Version en place d'après le registre ; null si elle est inconnue.
     * @param bool $presentInProd True si le dossier existe en prod.
     * @param string|null $source Dossier à archiver pour obtenir la version attendue (dans B) ; null s'il n'y en a pas.
     * @param bool $archived True si l'archive de la version attendue est déjà dans .mergit/deps.
     * @param string|null $previous Version d'avant le déploiement : un dossier inconnu du registre est archivé sous elle
     *                              avant d'être remplacé, pour qu'un rollback le retrouve.
     */
    public function __construct(
        public readonly Dependency $dependency,
        public readonly ?string $wanted,
        public readonly ?string $installed,
        public readonly bool $presentInProd,
        public readonly ?string $source = null,
        public readonly bool $archived = false,
        public readonly ?string $previous = null,
    ) {}

    /** @return bool True si la prod a déjà la version attendue. */
    public function isUpToDate(): bool { return $this->presentInProd && null !== $this->wanted && $this->wanted === $this->installed; }

    /** @return bool True si la version attendue peut être mise en place, depuis son archive ou depuis B. */
    public function isAvailable(): bool { return null !== $this->wanted && ($this->archived || null !== $this->source); }
}
