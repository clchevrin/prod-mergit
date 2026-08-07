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

namespace Clchevrin\ProdMergit;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Point d'entrée du bundle : c'est lui qui rend les commandes visibles.
 *
 * Symfony ne parcourt jamais « vendor/ » à la recherche de commandes. Il lit la
 * liste « config/bundles.php » de l'application, instancie chaque classe qui y
 * figure, puis demande à chacune de déclarer ses services. Cette classe est donc
 * le seul lien entre le paquet installé et le conteneur de l'application.
 *
 * Une fois le bundle activé, « php bin/console » expose mergit:pack, mergit:push, mergit:baseline,
 * mergit:deps, mergit:merge et mergit:audit pour le flux de déploiement, ainsi que
 * mergit:check, mergit:diff, mergit:abort, mergit:rollback et mergit:log pour le contrôle, la
 * relecture et le retour arrière.
 *
 * Activation dans l'application hôte (Symfony Flex l'ajoute automatiquement à
 * l'installation ; sinon la ligne est à écrire à la main) :
 *
 *     // config/bundles.php
 *     return [
 *         // ...
 *         Clchevrin\ProdMergit\ProdMergitBundle::class => ['all' => true],
 *     ];
 */
final class ProdMergitBundle extends AbstractBundle
{
    /**
     * Charge les déclarations de services du bundle.
     *
     * @param array<string, mixed> $config  Configuration résolue (inutilisée : le
     *                                      bundle n'expose aucune option).
     * @param ContainerConfigurator $container Configurateur du conteneur.
     * @param ContainerBuilder $builder Conteneur en cours de construction.
     */
    public function loadExtension(
        array $config,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        $container->import('../config/services.php');
    }

    /**
     * Racine du bundle.
     *
     * Par défaut, Symfony considère que la racine est le dossier contenant cette
     * classe, soit « src/ ». Or on suit ici la structure recommandée depuis
     * Symfony 5 (le code dans « src/ », la configuration dans « config/ » à la
     * racine du paquet). Il faut donc remonter d'un cran, sinon l'import ci-dessus
     * chercherait « src/../config » depuis le mauvais point de départ.
     */
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
