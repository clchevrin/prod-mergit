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

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Emplacements du déploiement, lus dans la configuration du projet courant.
 *
 * Toute la configuration vit dans le .env.local de B (le dossier décompressé) :
 *   - MERGIT_RELAY_DIR : relais bare (C) ;
 *   - MERGIT_TARGET_DIR : prod (D). Absente, c'est le projet courant qui est ciblé : audit, log
 *     et rollback fonctionnent ainsi aussi bien depuis B que depuis la prod elle-même.
 *
 * Les variables sont relues à chaque appel : rien n'est figé à la construction du service.
 */
final class MergitContext
{
    /** Nom de remote de repli, quand tous les candidats sont vides une fois normalisés. */
    private const FALLBACK_REMOTE_NAME = 'projet';

    /** @param string $projectDir Racine du projet depuis lequel la commande est lancée. */
    public function __construct(#[Autowire('%kernel.project_dir%')] private readonly string $projectDir) {}

    /** @return string Racine du projet depuis lequel la commande est lancée (B, ou la prod). */
    public function projectDir(): string { return $this->projectDir; }

    /** @return string|null Chemin du relais bare (MERGIT_RELAY_DIR sans séparateur final), null si la variable est absente. */
    public function relayDir(): ?string
    {
        $dir = $this->env('MERGIT_RELAY_DIR');

        return null === $dir ? null : rtrim($dir, '/\\');
    }

    /** @return string Prod ciblée : MERGIT_TARGET_DIR sans séparateur final, ou le projet courant si la variable est absente. */
    public function targetDir(): string
    {
        $dir = $this->env('MERGIT_TARGET_DIR');

        return null === $dir ? $this->projectDir : rtrim($dir, '/\\');
    }

    /** @return bool True si la prod ciblée est le projet courant (variable absente, ou désignant le même dossier). */
    public function targetIsProject(): bool { return self::comparable($this->targetDir()) === self::comparable($this->projectDir); }

    /**
     * Cherche deux dossiers placés l'un dans l'autre.
     *
     * Cas concret : le relais est dans la prod. Chaque « Delta prod » commiterait le relais, qui contient déjà les livraisons précédentes : le
     * dépôt grossirait à chaque livraison, et le site servirait peut-être son contenu.
     *
     * @param array<string, string|null> $dirs Rôle (« relais », « prod »…) => chemin ; null s'il n'est pas renseigné.
     *
     * @return string|null Explication à afficher ; null s'ils sont séparés.
     */
    public static function overlap(array $dirs): ?string
    {
        foreach ($dirs as $role => $dir) {
            foreach ($dirs as $around => $other) {
                if ($role !== $around && null !== $dir && null !== $other && str_starts_with(self::comparable($dir), self::comparable($other) . '/')) {
                    return "Un dossier est dans l'autre :\n - {$role} : {$dir}\n - {$around} : {$other}\n"
                        . "Le relais, la prod et le dossier décompressé doivent être séparés : mergit prendrait les fichiers de l'un pour ceux de l'autre.";
                }
            }
        }

        return null;
    }

    /**
     * Nom du remote qui, dans B comme dans la prod, pointe vers le relais.
     *
     * Premier candidat non vide une fois réduit à [a-z0-9] : dernier segment de MERGIT_RELAY_DIR,
     * nom du paquet dans composer.json (partie après « / »), nom du dossier du projet.
     * C'est la règle des anciennes commandes, sans leur argument « name » : les remotes déjà
     * créés en prod sont retrouvés.
     *
     * @return string Nom normalisé, jamais vide.
     */
    public function remoteName(): string
    {
        foreach ([$this->relayDir(), $this->composerPackageName(), $this->projectDir] as $candidate) {
            $name = preg_replace('/[^a-z0-9]+/', '', strtolower(basename(str_replace('\\', '/', (string) $candidate)))) ?? '';
            if ('' !== $name) {
                return $name;
            }
        }

        return self::FALLBACK_REMOTE_NAME;
    }

    /** Valeur non vide d'une variable chargée par Symfony depuis les .env, null sinon. */
    private function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return \is_string($value) && '' !== $value ? $value : null;
    }

    /** Champ « name » du composer.json du projet, null si le fichier est absent ou illisible. */
    private function composerPackageName(): ?string
    {
        $file = $this->projectDir . '/composer.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $name = \is_array($data) ? ($data['name'] ?? null) : null;

        return \is_string($name) ? $name : null;
    }

    /** Forme comparable d'un chemin : résolu, par son plus proche parent s'il n'existe pas encore, « / » partout, sans casse sous Windows. */
    private static function comparable(string $path): string
    {
        $path    = str_replace('\\', '/', $path);
        $missing = '';
        while (false === realpath($path) && \dirname($path) !== $path) {
            $missing = '/' . basename($path) . $missing;
            $path    = \dirname($path);
        }
        $path = rtrim(str_replace('\\', '/', realpath($path) ?: $path), '/') . $missing;

        return '\\' === \DIRECTORY_SEPARATOR ? strtolower($path) : $path;
    }
}
