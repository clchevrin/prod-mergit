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

use Clchevrin\ProdMergit\Model\Dependency;

/**
 * Accord entre chaque dossier de dépendances et son fichier de lock : ce qu'attend le code est-il ce qui est installé ?
 *
 * Cas concret : Alice ajoute dompdf (« composer require ») et pousse composer.lock. Bob le récupère, oublie « composer install »
 * et livre le premier : son vendor/, sans dompdf, part en prod sous la version du nouveau composer.lock, et les livraisons
 * suivantes, celle d'Alice comprise, le croient à jour. Chaque outil note ce qu'il installe ({@see Dependency::installedFile()}) :
 * c'est ce relevé qui est comparé au fichier de lock, paquet par paquet.
 *
 * Sans dossier, sans fichier de lock ou sans relevé lisible, rien n'est affirmé : le dossier est « non vérifiable ».
 */
final class InstalledPackages
{
    /** Nombre maximum d'écarts nommés par dossier dans un message ; au-delà, leur nombre. */
    private const MAX_NAMED = 10;

    /**
     * Point sur chaque dossier de dépendances présent dans le projet.
     *
     * @return array<string, list<string>|null> Dossier (valeur de {@see Dependency}) => écarts : vide s'ils sont d'accord, null s'il
     *                                          n'est pas vérifiable.
     */
    public static function review(string $projectDir): array
    {
        $review = [];
        foreach (Dependency::cases() as $dependency) {
            if (is_dir("{$projectDir}/{$dependency->value}")) {
                $review[$dependency->value] = self::gaps($projectDir, $dependency);
            }
        }

        return $review;
    }

    /**
     * @param array<string, list<string>|null> $review Point fait par {@see self::review()}.
     *
     * @return array<string, list<string>> Les seuls dossiers en écart.
     */
    public static function faulty(array $review): array
    {
        $faulty = [];
        foreach ($review as $dir => $gaps) {
            if (null !== $gaps && [] !== $gaps) {
                $faulty[$dir] = $gaps;
            }
        }

        return $faulty;
    }

    /**
     * @param array<string, list<string>|null> $review Point fait par {@see self::review()}.
     *
     * @return string « vendor/, assets/vendor/ : conformes à leur fichier de lock ; node_modules/ : non vérifiable », en une ligne.
     */
    public static function summary(array $review): string
    {
        $dirs = ['faulty' => [], 'consistent' => [], 'unknown' => []];
        foreach ($review as $dir => $gaps) {
            $dirs[null === $gaps ? 'unknown' : ([] === $gaps ? 'consistent' : 'faulty')][] = "{$dir}/";
        }

        // Libellé au singulier, puis au pluriel.
        $labels = [
            'faulty'     => ['en écart avec son fichier de lock', 'en écart avec leur fichier de lock'],
            'consistent' => ['conforme à son fichier de lock', 'conformes à leur fichier de lock'],
            'unknown'    => ['non vérifiable', 'non vérifiables'],
        ];
        $parts = [];
        foreach ($labels as $group => [$one, $many]) {
            if ([] !== $dirs[$group]) {
                $parts[] = implode(', ', $dirs[$group]) . ' : ' . (1 === \count($dirs[$group]) ? $one : $many);
            }
        }

        return [] === $parts ? 'aucun dossier de dépendances' : implode(' ; ', $parts);
    }

    /**
     * @param array<string, list<string>|null> $review Point fait par {@see self::review()}.
     *
     * @return bool True si au moins un dossier a pu être vérifié.
     */
    public static function anyVerified(array $review): bool { return [] !== array_filter($review, static fn (?array $gaps): bool => null !== $gaps); }

    /**
     * @param array<string, list<string>> $faulty Dossiers en écart ({@see self::faulty()}).
     *
     * @return string Écarts dossier par dossier, et pourquoi ils empêchent de livrer.
     */
    public static function explain(array $faulty): string
    {
        $lines = [];
        foreach ($faulty as $dir => $gaps) {
            $lines[] = "{$dir}/ ne correspond pas à " . Dependency::from($dir)->lockFile() . ' :';
            foreach (\array_slice($gaps, 0, self::MAX_NAMED) as $gap) {
                $lines[] = " - {$gap}";
            }
            if (\count($gaps) > self::MAX_NAMED) {
                $lines[] = ' - … et ' . (\count($gaps) - self::MAX_NAMED) . ' autre(s)';
            }
        }
        $lines[] = "Livré tel quel, le dossier serait archivé en prod sous la version de son fichier de lock, et les livraisons\n"
            . 'suivantes le croiraient à jour.';

        return implode("\n", $lines);
    }

    /**
     * @param array<string, list<string>> $faulty Dossiers en écart ({@see self::faulty()}).
     *
     * @return string Commandes qui les remettent d'accord : « « composer install » et « npm install » ».
     */
    public static function commands(array $faulty): string
    {
        $commands = array_map(static fn (string $dir): string => '« ' . Dependency::from($dir)->installCommand() . ' »', array_keys($faulty));
        $last     = array_pop($commands);

        return [] === $commands ? (string) $last : implode(', ', $commands) . " et {$last}";
    }

    /**
     * Écarts d'un dossier de dépendances avec son fichier de lock.
     *
     * @return list<string>|null « dompdf/dompdf : absent », « symfony/mailer : v7.4.20 au lieu de v7.4.26 »… ; vide s'ils sont
     *                           d'accord ; null si rien ne permet de le dire.
     */
    public static function gaps(string $projectDir, Dependency $dependency): ?array
    {
        if (!is_dir("{$projectDir}/{$dependency->value}")) {
            return null;
        }
        $lock      = "{$projectDir}/{$dependency->lockFile()}";
        $installed = "{$projectDir}/{$dependency->installedFile()}";

        return match ($dependency) {
            Dependency::Vendor       => self::composerGaps($lock, $installed),
            Dependency::NodeModules  => self::npmGaps($lock, $installed),
            Dependency::AssetsVendor => self::importmapGaps($lock, $installed),
        };
    }

    /**
     * composer.lock face à vendor/composer/installed.json (Composer 2).
     *
     * Les paquets de dév ne sont attendus que si l'installation les a pris (« dev » du relevé, faux après « --no-dev »).
     *
     * @return list<string>|null
     */
    private static function composerGaps(string $lockFile, string $installedFile): ?array
    {
        $lock      = self::json($lockFile);
        $installed = self::json($installedFile);
        $packages  = $installed['packages'] ?? null;
        if (null === $lock || null === $installed || !\is_array($packages)) {
            return null;
        }

        $withDev = false !== ($installed['dev'] ?? true);
        $wanted  = [...self::composerPackages($lock['packages'] ?? []), ...($withDev ? self::composerPackages($lock['packages-dev'] ?? []) : [])];

        return self::compare($wanted, self::composerPackages($packages), 'installé, mais plus dans composer.lock');
    }

    /**
     * package-lock.json face à node_modules/.package-lock.json, le relevé que npm 7 et plus tient à jour.
     *
     * Un paquet facultatif ou de dév peut manquer sans écart : selon la plateforme et les options d'installation, npm ne les pose pas tous.
     *
     * @return list<string>|null Null aussi pour un package-lock.json d'avant npm 7 (sans « packages »).
     */
    private static function npmGaps(string $lockFile, string $installedFile): ?array
    {
        $wanted  = self::json($lockFile)['packages'] ?? null;
        $present = self::json($installedFile)['packages'] ?? null;
        if (!\is_array($wanted) || !\is_array($present)) {
            return null;
        }

        return self::compare(self::npmPackages($wanted), self::npmPackages($present));
    }

    /**
     * importmap.php face à assets/vendor/installed.php, que « importmap:install » réécrit.
     *
     * Seules comptent les entrées téléchargées (avec une version) ; une entrée en trop dans le relevé n'est pas un écart :
     * AssetMapper ne le réécrit que s'il a quelque chose à télécharger.
     *
     * @return list<string>|null
     */
    private static function importmapGaps(string $lockFile, string $installedFile): ?array
    {
        $map       = self::php($lockFile);
        $installed = self::php($installedFile);
        if (null === $map || null === $installed) {
            return null;
        }

        return self::compare(self::importmapPackages($map), self::importmapPackages($installed));
    }

    /**
     * @param array<string, array{version: string, reference: string|null, optional: bool}> $wanted Ce qu'attend le fichier de lock.
     * @param array<string, array{version: string, reference: string|null, optional: bool}> $present Ce qui est installé.
     * @param string|null $extra Libellé d'un paquet installé que le fichier de lock n'attend plus ; null : pas signalé.
     *
     * @return list<string>
     */
    private static function compare(array $wanted, array $present, ?string $extra = null): array
    {
        $gaps = [];
        foreach ($wanted as $name => $package) {
            $installed = $present[$name] ?? null;
            if (null === $installed) {
                if (!$package['optional']) {
                    $gaps[] = "{$name} : absent";
                }
            } elseif ($installed['version'] !== $package['version']) {
                $gaps[] = "{$name} : {$installed['version']} au lieu de {$package['version']}";
            } elseif (null !== $package['reference'] && null !== $installed['reference'] && $package['reference'] !== $installed['reference']) {
                $gaps[] = "{$name} : {$package['version']}, commit " . substr($installed['reference'], 0, 7) . ' au lieu de ' . substr($package['reference'], 0, 7);
            }
        }
        if (null !== $extra) {
            foreach (array_keys(array_diff_key($present, $wanted)) as $name) {
                $gaps[] = "{$name} : {$extra}";
            }
        }

        return $gaps;
    }

    /**
     * Paquets d'une liste Composer, par nom.
     *
     * La référence (commit) départage deux installations d'une même branche (« dev-main ») ; elle est laissée de côté pour un paquet
     * « path », que {@see PathPackages} suit à part.
     *
     * @return array<string, array{version: string, reference: string|null, optional: bool}>
     */
    private static function composerPackages(mixed $packages): array
    {
        $found = [];
        foreach (\is_array($packages) ? $packages : [] as $package) {
            $name    = \is_array($package) ? $package['name'] ?? null : null;
            $version = \is_array($package) ? $package['version'] ?? null : null;
            if (!\is_array($package) || !\is_string($name) || !\is_string($version)) {
                continue;
            }
            $dist      = $package['dist'] ?? [];
            $dist      = \is_array($dist) ? $dist : [];
            $source    = $package['source'] ?? [];
            $source    = \is_array($source) ? $source : [];
            $reference = 'path' === ($dist['type'] ?? null) ? null : $dist['reference'] ?? $source['reference'] ?? null;

            $found[$name] = ['version' => $version, 'reference' => \is_string($reference) && '' !== $reference ? $reference : null, 'optional' => false];
        }

        return $found;
    }

    /**
     * Paquets d'un relevé npm (« packages »), par chemin sous node_modules/ ; la racine du projet et les liens (sans version) n'en sont pas.
     *
     * @param array<mixed> $packages
     *
     * @return array<string, array{version: string, reference: string|null, optional: bool}>
     */
    private static function npmPackages(array $packages): array
    {
        $found = [];
        foreach ($packages as $path => $package) {
            $version = \is_array($package) ? $package['version'] ?? null : null;
            if (!\is_array($package) || !\is_string($path) || !str_starts_with($path, 'node_modules/') || !\is_string($version)) {
                continue;
            }
            $optional = true === ($package['optional'] ?? null) || true === ($package['devOptional'] ?? null) || true === ($package['dev'] ?? null);

            $found[substr($path, \strlen('node_modules/'))] = ['version' => $version, 'reference' => null, 'optional' => $optional];
        }

        return $found;
    }

    /**
     * Paquets téléchargés d'une importmap, par nom d'import : les entrées avec une version ; les fichiers du projet (« path ») n'en sont pas.
     *
     * @param array<mixed> $entries
     *
     * @return array<string, array{version: string, reference: string|null, optional: bool}>
     */
    private static function importmapPackages(array $entries): array
    {
        $found = [];
        foreach ($entries as $name => $entry) {
            $version = \is_array($entry) ? $entry['version'] ?? null : null;
            if (\is_string($name) && \is_string($version)) {
                $found[$name] = ['version' => $version, 'reference' => null, 'optional' => false];
            }
        }

        return $found;
    }

    /** @return array<mixed>|null Contenu d'un fichier JSON ; null s'il manque ou ne se lit pas comme un objet. */
    private static function json(string $file): ?array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return \is_array($data) ? $data : null;
    }

    /** @return array<mixed>|null Tableau que renvoie un fichier PHP de configuration (« return [...] ») ; null s'il manque ou ne se charge pas. */
    private static function php(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        try {
            $data = (static fn (string $path): mixed => include $path)($file);
        } catch (\Throwable) {
            return null;
        }

        return \is_array($data) ? $data : null;
    }
}
