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

use Clchevrin\ProdMergit\Command\GitAuditCommand;
use Clchevrin\ProdMergit\Command\GitDepsCommand;
use Clchevrin\ProdMergit\Command\GitMergeCommand;
use Clchevrin\ProdMergit\Command\GitPushCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * Déclaration des services du bundle.
 *
 * Les quatre commandes sont listées explicitement plutôt que découvertes par
 * balayage de répertoire : un paquet distribué doit maîtriser exactement ce
 * qu'il injecte dans le conteneur de l'application qui l'installe.
 *
 * AbstractGitCommand n'est volontairement pas déclarée : elle est abstraite et
 * ne sert que de socle aux quatre autres.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->private();

    $services->set(GitPushCommand::class);
    $services->set(GitMergeCommand::class);
    $services->set(GitAuditCommand::class);
    $services->set(GitDepsCommand::class);
};
