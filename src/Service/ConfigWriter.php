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

/**
 * Écriture de la configuration par mergit:init : chemins dans .env.local, réglages dans le YAML du projet.
 */
final class ConfigWriter
{
    /** Fichier des réglages, relatif à la racine du projet. */
    public const SETTINGS_FILE = 'config/packages/prod_mergit.yaml';

    /** Fichier des chemins du serveur, relatif à la racine du projet. */
    public const ENV_FILE = '.env.local';

    /**
     * Pose des variables dans .env.local, ligne à ligne : une ligne existante est remplacée sur place, une absente
     * est ajoutée à la fin, le fichier est créé s'il manque. Le reste du fichier (autres variables, commentaires,
     * ordre, fins de ligne) n'est pas touché.
     *
     * @param array<string, string> $values Valeur par nom de variable.
     *
     * @throws DeploymentException
     */
    public function writeEnv(string $projectDir, array $values): void
    {
        $file    = "{$projectDir}/" . self::ENV_FILE;
        $content = is_file($file) ? (string) file_get_contents($file) : '';
        $eol     = str_contains($content, "\r\n") ? "\r\n" : "\n";

        foreach ($values as $name => $value) {
            $line    = self::envLine($name, $value);
            $pattern = '/^[ \t]*(?:export[ \t]+)?' . preg_quote($name, '/') . '[ \t]*=[^\r\n]*/m';
            if (1 === preg_match($pattern, $content)) {
                $content = (string) preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $content);
            } else {
                $content = ('' === $content || str_ends_with($content, "\n") ? $content : $content . $eol) . $line . $eol;
            }
        }

        if (false === file_put_contents($file, $content)) {
            throw new DeploymentException("Écriture impossible :\n  {$file}");
        }
    }

    /** @return string Ligne de .env.local telle qu'écrite : « NOM='valeur' », ou « NOM= » pour une valeur vide. */
    public static function envLine(string $name, string $value): string { return "{$name}=" . ('' === $value ? '' : self::quote($value)); }

    /**
     * Réécrit le fichier des réglages en entier (les commentaires ajoutés à la main sont perdus).
     *
     * @throws DeploymentException
     */
    public function writeSettings(string $projectDir, MergitSettings $settings): void
    {
        $file = "{$projectDir}/" . self::SETTINGS_FILE;
        if (!is_dir(\dirname($file)) && !@mkdir(\dirname($file), 0o777, true) && !is_dir(\dirname($file))) {
            throw new DeploymentException("Création du dossier impossible :\n  " . \dirname($file));
        }
        if (false === file_put_contents($file, self::renderSettings($settings))) {
            throw new DeploymentException("Écriture impossible :\n  {$file}");
        }
    }

    /** @return string Contenu du YAML des réglages, avec un commentaire par clé. */
    public static function renderSettings(MergitSettings $settings): string
    {
        $size = MergitSettings::formatSize($settings->maxSize);

        return "# Réglages de prod-mergit, écrits par « mergit:init » (relancez-la pour les modifier).\n"
            . "prod_mergit:\n"
            . "    pack:\n"
            . "        # Taille maximale du zip (800K, 500M, 2G) ; ~ : pas de limite.\n"
            . '        max_size: ' . (null === $size ? '~' : self::yamlString($size)) . "\n"
            . "        # Chemins laissés hors du zip ; ils doivent être ignorés par le .gitignore.\n"
            . '        exclude:' . self::yamlList($settings->exclude, '            ') . "\n"
            . "    dependencies:\n"
            . "        # Versions gardées par dossier dans .mergit/deps ; ~ : toutes.\n"
            . '        keep: ' . ($settings->keep ?? '~') . "\n"
            . "    # Commandes du bin/console de la prod proposées après la fusion, chacune en [o/N].\n"
            . '    post_deploy:' . self::yamlList($settings->postDeploy, '        ') . "\n";
    }

    /**
     * Valeur pour .env.local : séparateurs « / » et apostrophes, qui n'interprètent rien. Entre guillemets doubles,
     * « C:\new-appli » deviendrait « C: » + retour à la ligne + « ew-appli ».
     */
    private static function quote(string $value): string { return "'" . str_replace(['\\', "'"], ['/', "'\\''"], $value) . "'"; }

    private static function yamlString(string $value): string { return "'" . str_replace("'", "''", $value) . "'"; }

    /** @param list<string> $items */
    private static function yamlList(array $items, string $indent): string
    {
        return [] === $items ? ' []' : implode('', array_map(static fn (string $item): string => "\n{$indent}- " . self::yamlString($item), $items));
    }
}
