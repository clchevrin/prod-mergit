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

use Clchevrin\ProdMergit\Command\GitAbortCommand;
use Clchevrin\ProdMergit\Command\GitAuditCommand;
use Clchevrin\ProdMergit\Command\GitBaselineCommand;
use Clchevrin\ProdMergit\Command\GitCheckCommand;
use Clchevrin\ProdMergit\Command\GitDepsCommand;
use Clchevrin\ProdMergit\Command\GitDiffCommand;
use Clchevrin\ProdMergit\Command\GitLogCommand;
use Clchevrin\ProdMergit\Command\GitMergeCommand;
use Clchevrin\ProdMergit\Command\GitPackCommand;
use Clchevrin\ProdMergit\Command\GitPreviewCommand;
use Clchevrin\ProdMergit\Command\GitPushCommand;
use Clchevrin\ProdMergit\Command\GitRemoteCommand;
use Clchevrin\ProdMergit\Command\GitRollbackCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * Déclaration des services du bundle.
 *
 * Les commandes sont listées explicitement plutôt que découvertes par balayage
 * de répertoire : un paquet distribué doit maîtriser exactement ce qu'il injecte
 * dans le conteneur de l'application qui l'installe.
 *
 * AbstractGitCommand n'est volontairement pas déclarée : elle est abstraite et
 * ne sert que de socle aux autres.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->private();

    // Flux de déploiement.
    $services->set(GitPackCommand::class);
    $services->set(GitRemoteCommand::class);
    $services->set(GitPreviewCommand::class);
    $services->set(GitPushCommand::class);
    $services->set(GitBaselineCommand::class);
    $services->set(GitDepsCommand::class);
    $services->set(GitMergeCommand::class);
    $services->set(GitAuditCommand::class);

    // Contrôle, relecture et retour arrière.
    $services->set(GitCheckCommand::class);
    $services->set(GitDiffCommand::class);
    $services->set(GitAbortCommand::class);
    $services->set(GitRollbackCommand::class);
    $services->set(GitLogCommand::class);
};
