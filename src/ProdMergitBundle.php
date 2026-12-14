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

use Clchevrin\ProdMergit\Service\MergitSettings;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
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
 * Une fois le bundle activé, « php bin/console » expose sept commandes : mergit:init (configuration, hors
 * de la prod), mergit:pack (archive de
 * transfert, sur le poste de dév), mergit:check, mergit:merge et mergit:audit (contrôle, livraison
 * et fusion, depuis le dossier décompressé), mergit:rollback et mergit:log (retour arrière et
 * historique, depuis le dossier décompressé ou la prod).
 *
 * Activation dans l'application hôte : le paquet n'a pas de recipe Flex, la ligne est à écrire à
 * la main :
 *
 *     // config/bundles.php
 *     return [
 *         // ...
 *         Clchevrin\ProdMergit\ProdMergitBundle::class => ['all' => true],
 *     ];
 *
 * Réglages du projet, facultatifs : config/packages/prod_mergit.yaml ({@see MergitSettings}).
 */
final class ProdMergitBundle extends AbstractBundle
{
    /**
     * Arbre de configuration « prod_mergit » : pack, dependencies, post_deploy.
     *
     * Les nœuds sont créés pas à pas plutôt qu'en une chaîne de « ->end() » : leurs types de retour
     * ne se suivent pas d'un appel à l'autre, et l'analyse statique ne pourrait pas les vérifier.
     */
    public function configure(DefinitionConfigurator $definition): void
    {
        $nodes = $definition->rootNode()->children();

        $pack = $nodes->arrayNode('pack')->info('mergit:pack, sur le poste de dév.')->addDefaultsIfNotSet()->children();
        $pack->scalarNode('max_size')
            ->info("Taille maximale du zip (500M, 2G…) : au-delà, l'archive est supprimée et la commande échoue. Absente ou 0 : pas de limite.")
            ->defaultNull()
            ->validate()->always(static fn (mixed $value): ?int => \is_int($value) || \is_string($value) ? MergitSettings::parseSize($value) : null);
        $pack->arrayNode('exclude')
            ->info('Chemins laissés hors du zip, relatifs à la racine du projet (ex. var/cache, .env.local).')
            ->scalarPrototype()
            ->validate()->always(static fn (mixed $value): string => MergitSettings::exclusion(\is_scalar($value) ? (string) $value : ''));

        $dependencies = $nodes->arrayNode('dependencies')->info('Dossiers de dépendances archivés dans la prod.')->addDefaultsIfNotSet()->children();
        $dependencies->scalarNode('keep')
            ->info('Versions gardées par dossier dans .mergit/deps (les plus récentes), au moins 1. Absente ou ~ : toutes.')
            ->defaultNull()
            ->validate()->always(static fn (mixed $value): ?int => MergitSettings::parseKeep($value));

        $nodes->arrayNode('post_deploy')
            ->info('Commandes du bin/console de la prod proposées après la fusion, chacune en [o/N].')
            ->scalarPrototype()
            ->cannotBeEmpty();
    }

    /**
     * Charge les déclarations de services du bundle, puis les réglages du projet.
     *
     * @param array<string, mixed> $config Configuration résolue par {@see self::configure()}.
     * @param ContainerConfigurator $container Configurateur du conteneur.
     * @param ContainerBuilder $builder Conteneur en cours de construction.
     */
    public function loadExtension(
        array $config,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        $container->import('../config/services.php');

        /** @var array{pack: array{max_size: int|null, exclude: list<string>}, dependencies: array{keep: int|null}, post_deploy: list<string>} $config */
        $container->services()->set(MergitSettings::class)->args([
            $config['pack']['max_size'],
            $config['pack']['exclude'],
            $config['dependencies']['keep'],
            $config['post_deploy'],
        ]);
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
