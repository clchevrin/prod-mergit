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
 * Dossier de dépendances transporté hors git, versionné d'après son fichier de lock.
 *
 * La valeur est le chemin du dossier, relatif à la racine du projet.
 *
 * C'est la seule liste des dépendances : archivage en prod, chemins que mergit:pack refuse d'exclure et
 * contrôle du .gitignore en découlent. Un cas ajouté ici est pris en compte partout.
 *
 * L'ordre des cas est celui des mises en place : vendor/ en dernier. Lancée depuis la prod, une commande
 * mergit tourne elle-même sur ce vendor/ ; le remplacer en dernier limite ce qu'elle doit encore charger
 * ensuite, le reste (assets, cache, post_deploy) tournant dans des processus séparés.
 */
enum Dependency: string
{
    /** Dépendances JavaScript (npm). */
    case NodeModules = 'node_modules';

    /** Paquets JavaScript téléchargés par AssetMapper (importmap). */
    case AssetsVendor = 'assets/vendor';

    /** Dépendances PHP (Composer). */
    case Vendor = 'vendor';

    /** @return string Fichier de lock dont dépend la version, relatif à la racine du projet. */
    public function lockFile(): string
    {
        return match ($this) {
            self::Vendor       => 'composer.lock',
            self::NodeModules  => 'package-lock.json',
            self::AssetsVendor => 'importmap.php',
        };
    }

    /** @return string Relevé de ce que l'outil a réellement installé, relatif à la racine du projet ({@see \Clchevrin\ProdMergit\Service\InstalledPackages}). */
    public function installedFile(): string
    {
        return match ($this) {
            self::Vendor       => 'vendor/composer/installed.json',
            self::NodeModules  => 'node_modules/.package-lock.json',
            self::AssetsVendor => 'assets/vendor/installed.php',
        };
    }

    /** @return string Commande qui remet le dossier en accord avec son fichier de lock, sur le poste de dév. */
    public function installCommand(): string
    {
        return match ($this) {
            self::Vendor       => 'composer install',
            self::NodeModules  => 'npm install',
            self::AssetsVendor => 'php bin/console importmap:install',
        };
    }

    /** @return string Nom de l'archive d'une version, ex. « assets-vendor-3f9a2c1d0b4e.zip ». */
    public function archiveName(string $version): string { return str_replace('/', '-', $this->value) . "-{$version}.zip"; }

    /** @return bool True si le projet utilise ce dossier : il existe, ou son fichier de lock existe. */
    public function isUsedBy(string $projectDir): bool { return is_dir("{$projectDir}/{$this->value}") || is_file("{$projectDir}/{$this->lockFile()}"); }

    /** @return string Tous les dossiers, pour les messages : « node_modules/, assets/vendor/, vendor/ ». */
    public static function folders(): string { return implode(', ', array_map(static fn (self $dependency): string => "{$dependency->value}/", self::cases())); }
}
