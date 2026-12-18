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
use Clchevrin\ProdMergit\Command\GitCheckCommand;
use Clchevrin\ProdMergit\Command\GitInitCommand;
use Clchevrin\ProdMergit\Command\GitLogCommand;
use Clchevrin\ProdMergit\Command\GitMergeCommand;
use Clchevrin\ProdMergit\Command\GitPackCommand;
use Clchevrin\ProdMergit\Command\GitRollbackCommand;
use Clchevrin\ProdMergit\Service\ConfigWriter;
use Clchevrin\ProdMergit\Service\ConflictInspector;
use Clchevrin\ProdMergit\Service\DeliveryBuilder;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use Clchevrin\ProdMergit\Service\Journal;
use Clchevrin\ProdMergit\Service\MergeSimulator;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\ProdConsole;
use Clchevrin\ProdMergit\Service\ProdIgnore;
use Clchevrin\ProdMergit\Service\ProdMerger;
use Clchevrin\ProdMergit\Service\ProdRollback;
use Clchevrin\ProdMergit\Service\SnapshotWriter;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * Déclaration des services du bundle.
 *
 * Services et commandes sont listés explicitement plutôt que découverts par balayage
 * de répertoire : un paquet distribué doit maîtriser exactement ce qu'il injecte
 * dans le conteneur de l'application qui l'installe.
 *
 * AbstractGitCommand n'est volontairement pas déclarée : elle est abstraite et
 * ne sert que de socle aux commandes.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->private();

    // Services partagés par les commandes. MergitSettings est déclaré par ProdMergitBundle::loadExtension(),
    // avec les réglages lus dans config/packages/prod_mergit.yaml.
    $services->set(Journal::class);
    $services->set(GitRunner::class);
    $services->set(MergitContext::class);
    $services->set(ConflictInspector::class);
    $services->set(SnapshotWriter::class);
    $services->set(DeliveryBuilder::class);
    $services->set(MergeSimulator::class);
    $services->set(ProdMerger::class);
    $services->set(DependencyStore::class);
    $services->set(IgnoreChecker::class);
    $services->set(ProdIgnore::class);
    $services->set(ConfigWriter::class);
    $services->set(ProdConsole::class);
    $services->set(ProdRollback::class);

    // Configuration (poste de dév ou dossier décompressé) et transport (poste de dév).
    $services->set(GitInitCommand::class);
    $services->set(GitPackCommand::class);

    // Déploiement : depuis le dossier décompressé (ou la prod pour audit, rollback et log).
    $services->set(GitCheckCommand::class);
    $services->set(GitMergeCommand::class);
    $services->set(GitAuditCommand::class);
    $services->set(GitRollbackCommand::class);
    $services->set(GitLogCommand::class);
};
