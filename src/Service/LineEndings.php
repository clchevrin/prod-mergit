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
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Règle de fin de ligne du dépôt (.gitattributes) : conseillée, proposée par mergit:pack.
 *
 * Cas concret : Bob réinstalle Git en « Checkout as-is, commit as-is » (core.autocrlf=false). Il change une ligne de
 * HomeController.php, que son éditeur écrit en CRLF : git voit les 19 lignes modifiées, et la fusion en prod, où ce fichier
 * avait reçu un correctif, met tout le fichier en conflit. Commise dans le dépôt, la règle s'applique à tous les postes,
 * quel que soit leur réglage.
 */
final class LineEndings
{
    /** Fichier de la règle, à la racine du projet. */
    public const FILE = '.gitattributes';

    /** Lignes proposées : celles du .gitattributes de prod-mergit, sans sa partie propre à un paquet Composer. */
    public const RULES = [
        '# =========================================================================',
        '#  Fins de ligne (règle proposée par mergit:pack)',
        '# =========================================================================',
        '# Git compare les fichiers octet par octet. Sous Windows, selon le réglage',
        "# core.autocrlf de chaque poste, un même fichier s'enregistre en CRLF ou en",
        '# LF : retouché sur un poste réglé autrement, il apparaît modifié en entier,',
        "# et mergit:merge y verrait un conflit sur des lignes que personne n'a",
        '# touchées.',
        '#',
        '# text=auto : git repère les fichiers texte et les enregistre en LF.',
        '# eol=lf    : il les écrit aussi en LF sur le disque, y compris sous Windows.',
        "# La règle vit dans le dépôt : elle s'applique à tous, sans réglage du poste.",
        '* text=auto eol=lf',
        '',
        "# Exceptions : ces scripts Windows ont besoin de CRLF pour s'exécuter.",
        '*.bat text eol=crlf',
        '*.cmd text eol=crlf',
        '*.ps1 text eol=crlf',
        '',
        "# Fichiers binaires : git n'y touche jamais.",
        '*.png   binary',
        '*.jpg   binary',
        '*.jpeg  binary',
        '*.gif   binary',
        '*.ico   binary',
        '*.webp  binary',
        '*.pdf   binary',
        '*.zip   binary',
        '*.gz    binary',
        '*.phar  binary',
        '*.woff  binary',
        '*.woff2 binary',
        '*.ttf   binary',
        '*.docx  binary',
        '*.xlsx  binary',
        '*.odt   binary',
    ];

    /**
     * Le .gitattributes du projet règle-t-il les fins de ligne de tous ses fichiers ?
     *
     * Une ligne « * » qui touche à text, eol ou binary suffit, dans un sens ou dans l'autre : « * -text » est un choix du projet.
     */
    public static function hasRule(string $projectDir): bool
    {
        $file = "{$projectDir}/" . self::FILE;
        foreach ((is_file($file) ? file($file, \FILE_IGNORE_NEW_LINES) : false) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
            if ('*' !== ($fields[0] ?? null)) {
                continue;
            }
            foreach (\array_slice($fields, 1) as $attribute) {
                if (1 === preg_match('/^[-!]?(text|eol|binary)(=|$)/', $attribute)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Écrit la règle : crée le fichier, ou la place en tête de celui du projet.
     *
     * En tête, parce que dans un .gitattributes la dernière ligne qui s'applique l'emporte : les règles du projet gardent le dernier mot.
     *
     * @return bool True si le fichier vient d'être créé, false s'il existait.
     *
     * @throws DeploymentException
     */
    public static function write(string $projectDir): bool
    {
        $file    = "{$projectDir}/" . self::FILE;
        $current = is_file($file) ? (string) file_get_contents($file) : null;

        try {
            (new Filesystem())->dumpFile($file, implode("\n", self::RULES) . "\n" . (null === $current ? '' : "\n{$current}"));
        } catch (IOExceptionInterface $e) {
            throw new DeploymentException("Écriture de " . self::FILE . " impossible :\n" . $e->getMessage());
        }

        return null === $current;
    }
}
