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

use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Lance les commandes Symfony de la prod (cache:clear, asset-map:compile) avec son propre bin/console.
 *
 * Le processus démarre dans la prod, avec le PHP qui exécute mergit, et sans les variables que Symfony
 * a chargées depuis les .env du dossier d'où mergit est lancé. Symfony ne remplace pas une variable
 * déjà définie : sans ce nettoyage, la prod lirait celles du dossier décompressé. Cas concret :
 * APP_ENV=dev dans le .env.local de B, et cache:clear viderait le cache de dev de la prod au lieu du sien.
 */
final class ProdConsole
{
    /** Longueur maximale de la cause d'un échec : une ou deux lignes d'écran. */
    private const CAUSE_LENGTH = 240;

    /** Où trouver la cause d'un échec dans la sortie d'une commande, du plus précis au plus vague. */
    private const CAUSES = [
        // Symfony : « In ErrorChunk.php line 73: » (absent pour une commande inconnue), puis le message entre deux lignes d'espaces.
        '/^(?:In (?<file>\S+) line (?<line>\d+):\n)? +\n  (?<cause>\S.*?)\s*\n +\n/ms',
        // PHP : « PHP Fatal error:  Uncaught Error: … in C:\prod\src\Kernel.php:12 » ou « … on line 12 ».
        '/^(?:PHP )?(?:Fatal|Parse) error:\s+(?<cause>.+?) in (?<file>.+?)(?::| on line )(?<line>\d+)$/m',
        // Symfony arrêté avant d'avoir démarré : « 2026-12-16T15:18:39+00:00 [critical] Uncaught Error: … ».
        '/^\S+ \[critical\] (?<cause>.+)$/m',
        // Commande du projet qui annonce elle-même son erreur : « [ERROR] … ».
        '/^ \[ERROR\] (?<cause>.+?)\s*\n\s*\n/ms',
    ];

    /**
     * @param GitRunner $git Exécution de git.
     * @param Journal|null $journal Journal où noter chaque commande et sa sortie complète ; null = aucun.
     */
    public function __construct(private readonly GitRunner $git, private readonly ?Journal $journal = null) {}

    /** @return bool True si la prod peut exécuter son bin/console : le fichier existe et vendor/ est en place. */
    public function isAvailable(string $prodDir): bool { return is_file("{$prodDir}/bin/console") && is_file("{$prodDir}/vendor/autoload.php"); }

    /** @return bool True si l'application a besoin de vendor/ et qu'il est absent ou vide : le site ne peut pas démarrer. */
    public function lacksVendor(string $prodDir): bool
    {
        return !is_file("{$prodDir}/vendor/autoload.php") && (is_file("{$prodDir}/composer.lock") || is_file("{$prodDir}/bin/console"));
    }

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
     * Exécute une commande du bin/console de la prod, sans délai maximal ; pour cache:clear, supprime d'abord le cache ({@see self::dropCache()}).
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
        if ('cache:clear' === ($args[0] ?? null)) {
            self::dropCache($prodDir);
        }
        $process->run();
        $this->journal?->process('console', ['php', 'bin/console', ...$args], $prodDir, $process, $startedAt);

        return $process;
    }

    /** @return string Cause d'un échec et fichier en cause, en une ou deux lignes. La sortie complète est dans le journal. */
    public static function cause(Process $process): string
    {
        $errors = self::plain($process->getErrorOutput());
        $output = self::plain($process->getOutput());
        $found  = [];
        foreach (self::CAUSES as $pattern) {
            if (1 === preg_match($pattern, "{$errors}\n{$output}\n", $found)) {
                break;
            }
        }

        // Aucune forme connue : le premier paragraphe de la sortie d'erreur, à défaut le dernier de la sortie.
        $paragraphs = preg_split('/\n\s*\n/', trim($errors) ?: trim($output)) ?: [''];
        $cause      = $found['cause'] ?? ('' !== trim($errors) ? $paragraphs[0] : $paragraphs[\count($paragraphs) - 1]);
        $cause      = trim((string) preg_replace(['/^Uncaught [\w\\\\]+: /', '/\s+/'], ['', ' '], $cause)) ?: "aucun message, code retour {$process->getExitCode()}";
        if (mb_strlen($cause) > self::CAUSE_LENGTH) {
            $cause = mb_substr($cause, 0, self::CAUSE_LENGTH) . '…';
        }

        // Symfony arrêté au démarrage : le fichier est dans le détail de l'erreur (#file: "./src/Kernel.php", puis #line: 1).
        if ('' === ($found['file'] ?? '')) {
            preg_match('/#file: "(?<file>[^"]+)"\s+#line: (?<line>\d+)/', $output, $found);
        }

        return $cause . (isset($found['file'], $found['line']) ? " ({$found['file']}, ligne {$found['line']})" : '');
    }

    /**
     * Supprime les dossiers de var/cache, sans passer par Symfony.
     *
     * Cas concret : en APP_ENV=prod, un rollback retire Monolog, mais le conteneur compilé de la version annulée le cherche encore.
     * cache:clear est elle-même une commande Symfony : elle démarre sur ce conteneur, et échoue avant d'avoir rien vidé.
     *
     * Chaque dossier est d'abord renommé : le site ne peut pas démarrer sur un cache à moitié supprimé. Si un fichier ouvert empêche
     * de le renommer, il reste entier, et cache:clear s'en charge comme d'habitude.
     */
    private static function dropCache(string $prodDir): void
    {
        $filesystem = new Filesystem();
        $root       = "{$prodDir}/var/cache";
        foreach (is_dir($root) ? array_diff(scandir($root) ?: [], ['.', '..']) : [] as $name) {
            $dir        = "{$root}/{$name}";
            $old        = "{$root}/mergit-" . bin2hex(random_bytes(2));
            $containers = self::containersInUse($dir);
            if (!is_dir($dir) || !@rename($dir, $old)) {
                continue;
            }

            try {
                foreach ($containers as $container) {
                    $filesystem->mkdir($dir);
                    $filesystem->rename("{$old}/{$container}", "{$dir}/{$container}");
                }
                $filesystem->remove($old);
            } catch (IOExceptionInterface) {
                // Ce qui résiste ne sert plus au site, et sera supprimé la prochaine fois.
            }
        }
    }

    /**
     * Conteneurs compilés de ce dossier de cache dont se sert la commande en cours.
     *
     * Lancée depuis la prod, une commande mergit tourne sur le cache qu'elle supprime, et Symfony y lit encore des services à la
     * toute fin. Son conteneur lui est donc laissé ; plus rien ne le désignant, aucun autre processus ne s'en servira.
     *
     * @return list<string> Noms de dossiers (« ContainerPi81cei »).
     */
    private static function containersInUse(string $cacheDir): array
    {
        $names = [];
        foreach (get_included_files() as $file) {
            $container = \dirname($file);
            if (str_starts_with(basename($container), 'Container') && 0 === strcasecmp(\dirname($container), (string) realpath($cacheDir))) {
                $names[] = basename($container);
            }
        }

        return array_values(array_unique($names));
    }

    /** @return string Sortie sans couleurs, fins de ligne ramenées à « \n ». */
    private static function plain(string $output): string { return (string) preg_replace(['/\e\[[\d;]*[A-Za-z]/', '/\r\n?/'], ['', "\n"], $output); }

    /**
     * Variables du processus lancé dans la prod ; false : à ne pas transmettre.
     *
     * Ne passent pas celles des .env de la commande en cours, ni l'environnement Symfony. COLUMNS est imposée : sans elle, Symfony
     * coupe ses messages d'erreur tous les 80 caractères, au milieu des mots.
     *
     * @return array<string, string|false>
     */
    private static function environment(): array
    {
        $loaded = $_SERVER['SYMFONY_DOTENV_VARS'] ?? $_ENV['SYMFONY_DOTENV_VARS'] ?? getenv('SYMFONY_DOTENV_VARS');
        $names  = \is_string($loaded) && '' !== $loaded ? explode(',', $loaded) : [];

        return ['COLUMNS' => '1000', ...array_fill_keys([...$names, 'SYMFONY_DOTENV_VARS', 'APP_ENV', 'APP_DEBUG'], false)];
    }
}
