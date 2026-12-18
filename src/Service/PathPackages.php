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

use Clchevrin\ProdMergit\Exception\DeploymentException;
use Symfony\Component\Filesystem\Path;

/**
 * Paquets Composer installés depuis un dossier du poste (dépôt « path »), et non téléchargés.
 *
 * Composer les pose dans vendor/ par un lien vers ce dossier, ou par une copie avec « "symlink": false ». Sur le serveur, un lien ne
 * mènerait nulle part : ce sont les fichiers du paquet qui partent.
 */
final class PathPackages
{
    /** Ce qui ne part pas avec un paquet : son historique, et ses propres dépendances, déjà dans le vendor/ du projet. */
    private const LEFT_OUT = ['.git', 'node_modules', 'vendor'];

    /** @return bool True pour un lien symbolique ou une jonction Windows, que PHP ne reconnaît que comme « ni dossier, ni fichier ». */
    public static function isLink(string $path): bool { return !\in_array(@filetype($path), ['dir', 'file'], true); }

    /** @return bool True si un élément de vendor/ est un lien vers le dossier d'un paquet. */
    public static function isLinkedPackage(string $path): bool { return self::isLink($path) && is_file("{$path}/composer.json"); }

    /**
     * Contenu d'un paquet, ses propres liens laissés de côté.
     *
     * @return array{dirs: list<string>, files: list<string>} Chemins relatifs à sa racine, séparateurs « / ».
     */
    public static function content(string $package): array
    {
        $items = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($package, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            static fn (\SplFileInfo $item): bool => !self::isLink($item->getPathname())
                && (\strlen($item->getPath()) > \strlen($package) || !\in_array($item->getFilename(), self::LEFT_OUT, true)),
        );
        $dirs = $files = [];
        foreach (new \RecursiveIteratorIterator($items, \RecursiveIteratorIterator::SELF_FIRST) as $item) {
            \assert($item instanceof \SplFileInfo);
            $path = substr(str_replace('\\', '/', $item->getPathname()), \strlen($package) + 1);
            $item->isDir() ? $dirs[] = $path : $files[] = $path;
        }

        return ['dirs' => $dirs, 'files' => $files];
    }

    /**
     * Paquets installés depuis un dossier, et s'ils ont changé depuis.
     *
     * Cas concret : un paquet est corrigé, mais « composer update » oublié. composer.lock n'a pas changé, la prod croit son vendor/ à jour et
     * garde l'ancienne version. Composer note le dernier commit du paquet à son installation : c'est lui qui est comparé.
     *
     * @return array<string, bool|null> Nom => true s'il a changé, false sinon, null si rien ne permet de le savoir (paquet sans git) ; un paquet
     *                                  dont le dossier n'est pas sur ce poste n'y figure pas.
     *
     * @throws DeploymentException
     */
    public static function changes(GitRunner $git, string $projectDir): array
    {
        $file     = "{$projectDir}/vendor/composer/installed.json";
        $data     = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $packages = \is_array($data) && \is_array($data['packages'] ?? null) ? $data['packages'] : [];
        $changes  = [];

        foreach ($packages as $package) {
            $name = \is_array($package) ? $package['name'] ?? null : null;
            $dist = \is_array($package) ? $package['dist'] ?? null : null;
            if (!\is_string($name) || !\is_array($dist) || 'path' !== ($dist['type'] ?? null) || !\is_string($dist['url'] ?? null)) {
                continue;
            }
            $dir = Path::makeAbsolute($dist['url'], $projectDir);
            if (!is_dir($dir)) {
                continue;
            }
            if (!file_exists("{$dir}/.git")) {
                $changes[$name] = null;

                continue;
            }
            $head           = trim($git->run(['rev-parse', '--verify', '--quiet', 'HEAD'], $dir)->getOutput());
            $changes[$name] = $head !== ($dist['reference'] ?? null) || '' !== trim($git->run(['status', '--porcelain'], $dir)->getOutput());
        }

        return $changes;
    }
}
