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

namespace Clchevrin\ProdMergit\Service;

use Symfony\Component\Process\Process;

/**
 * Lance les commandes Symfony de la prod (asset-map:compile, cache:clear) avec son propre bin/console.
 *
 * Le processus démarre dans la prod, avec le PHP qui exécute mergit, et sans les variables que Symfony
 * a chargées depuis les .env du dossier d'où mergit est lancé. Symfony ne remplace pas une variable
 * déjà définie : sans ce nettoyage, la prod lirait celles du dossier décompressé. Cas concret :
 * APP_ENV=dev dans le .env.local de B, et cache:clear viderait le cache de dev de la prod au lieu du sien.
 */
final class ProdConsole
{
    /**
     * @param GitRunner $git Exécution de git.
     * @param Journal|null $journal Journal où noter chaque commande et sa sortie complète ; null = aucun.
     */
    public function __construct(private readonly GitRunner $git, private readonly ?Journal $journal = null) {}

    /** @return bool True si la prod peut exécuter son bin/console : le fichier existe et vendor/ est en place. */
    public function isAvailable(string $prodDir): bool { return is_file("{$prodDir}/bin/console") && is_file("{$prodDir}/vendor/autoload.php"); }

    /** @return bool True si la prod utilise AssetMapper (importmap.php à sa racine). */
    public function usesAssetMapper(string $prodDir): bool { return is_file("{$prodDir}/importmap.php"); }

    /**
     * @param string|null $before Code d'avant ; null pour une nouvelle prod, où rien n'a encore été compilé.
     *
     * @return bool True si importmap.php ou assets/ ont changé entre $before et HEAD : recompiler est alors recommandé.
     */
    public function assetsChanged(string $prodDir, ?string $before): bool
    {
        return null === $before || 1 === $this->git->run(['diff', '--quiet', $before, 'HEAD', '--', 'importmap.php', 'assets/'], $prodDir)->getExitCode();
    }

    /**
     * Exécute une commande du bin/console de la prod, sans délai maximal.
     *
     * @param list<string> $args Commande et options, ex. ['cache:clear'] ; « --no-interaction » est ajouté.
     *
     * @return Process Processus terminé : interroger isSuccessful(), getOutput()…
     */
    public function run(string $prodDir, array $args): Process
    {
        $process = new Process([\PHP_BINARY, 'bin/console', ...$args, '--no-interaction'], $prodDir, self::environment());
        $process->setTimeout(null);
        $startedAt = microtime(true);
        $process->run();
        $this->journal?->process('console', ['php', 'bin/console', ...$args], $prodDir, $process, $startedAt);

        return $process;
    }

    /** @return array<string, false> Variables à ne pas transmettre : celles des .env de la commande en cours, et l'environnement Symfony. */
    private static function environment(): array
    {
        $loaded = $_SERVER['SYMFONY_DOTENV_VARS'] ?? $_ENV['SYMFONY_DOTENV_VARS'] ?? getenv('SYMFONY_DOTENV_VARS');
        $names  = \is_string($loaded) && '' !== $loaded ? explode(',', $loaded) : [];

        return array_fill_keys([...$names, 'SYMFONY_DOTENV_VARS', 'APP_ENV', 'APP_DEBUG'], false);
    }
}
