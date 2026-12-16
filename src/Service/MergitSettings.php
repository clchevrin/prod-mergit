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
use InvalidArgumentException;

/**
 * Réglages du projet, lus dans config/packages/prod_mergit.yaml (versionné, facultatif).
 */
final class MergitSettings
{
    /** Historique du projet : l'archive doit toujours le contenir (garde-fou Source-HEAD). */
    private const HISTORY_DIR = '.git';

    /**
     * @param int|null $maxSize Taille maximale du zip de mergit:pack, en octets ; null : pas de limite.
     * @param list<string> $exclude Chemins laissés hors du zip, relatifs à la racine du projet.
     * @param int|null $keep Versions gardées par dossier de dépendances dans .mergit/deps ; null : toutes.
     * @param list<string> $postDeploy Commandes du bin/console de la prod proposées après la fusion, chacune en [o/N].
     */
    public function __construct(
        public readonly ?int $maxSize = null,
        public readonly array $exclude = [],
        public readonly ?int $keep = null,
        public readonly array $postDeploy = [],
    ) {}

    /**
     * Lit une taille à la manière de php.ini : « 500M », « 2G », « 800K » ou un nombre d'octets.
     *
     * @return int|null Taille en octets ; null pour 0, qui veut dire « pas de limite ».
     *
     * @throws InvalidArgumentException Taille illisible.
     */
    public static function parseSize(int|string $value): ?int
    {
        if (\is_int($value)) {
            $bytes = $value;
        } elseif (1 === preg_match('/^\s*(\d+)\s*([KMG]?)\s*$/i', $value, $match)) {
            $bytes = (int) $match[1] * match (strtoupper($match[2])) {
                'K'     => 1024,
                'M'     => 1024 ** 2,
                'G'     => 1024 ** 3,
                default => 1,
            };
        } else {
            throw new InvalidArgumentException("Taille illisible : « {$value} ». Attendu : un nombre d'octets, ou suivi de K, M ou G (ex. 500M ; 0 pour aucune limite).");
        }

        if ($bytes < 0) {
            throw new InvalidArgumentException("Taille négative : « {$value} ».");
        }

        return 0 === $bytes ? null : $bytes;
    }

    /** @return string|null Taille écrite comme dans php.ini (« 500M », « 2G ») ; null sans limite. */
    public static function formatSize(?int $bytes): ?string
    {
        if (null === $bytes) {
            return null;
        }
        foreach (['G' => 1024 ** 3, 'M' => 1024 ** 2, 'K' => 1024] as $unit => $factor) {
            if (0 === $bytes % $factor) {
                return \intdiv($bytes, $factor) . $unit;
            }
        }

        return (string) $bytes;
    }

    /**
     * Lit le nombre de versions de dépendances à garder.
     *
     * @return int|null Au moins 1 ; null pour tout garder.
     *
     * @throws InvalidArgumentException Ni un entier positif, ni vide.
     */
    public static function parseKeep(mixed $value): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (\is_int($value) || (\is_string($value) && ctype_digit($value))) {
            $keep = (int) $value;
            if ($keep >= 1) {
                return $keep;
            }
        }

        throw new InvalidArgumentException('Nombre de versions à garder illisible : un entier, au moins 1 (absent : toutes sont gardées).');
    }

    /**
     * Vérifie et normalise un chemin à exclure de l'archive.
     *
     * @return string Chemin relatif à la racine du projet, séparateurs « / », sans « ./ » ni « / » aux extrémités.
     *
     * @throws InvalidArgumentException Chemin absolu, hors du projet, avec joker, ou recouvrant un chemin protégé.
     */
    public static function exclusion(string $path): string
    {
        $clean = str_replace('\\', '/', trim($path));
        // Comparé tel quel aux chemins du projet, « *.log » n'exclurait rien : mieux vaut le dire.
        if (false !== strpbrk($clean, '*?')) {
            throw new InvalidArgumentException("« {$path} » : les jokers * et ? ne sont pas gérés, indiquez un chemin exact (ex. var/log).");
        }
        if (str_starts_with($clean, '/') || 1 === preg_match('#^[A-Za-z]:#', $clean)) {
            throw new InvalidArgumentException("« {$path} » : chemin relatif à la racine du projet attendu (ex. var/cache).");
        }

        $clean    = trim((string) preg_replace(['#/+#', '#^(\./)+#'], ['/', ''], $clean), '/');
        $segments = explode('/', $clean);
        if ('' === $clean || \in_array('..', $segments, true) || \in_array('.', $segments, true)) {
            throw new InvalidArgumentException("« {$path} » ne désigne pas un chemin à l'intérieur du projet.");
        }

        $lower = strtolower($clean);
        foreach (self::protectedPaths() as $protected) {
            if ($lower === $protected || str_starts_with($lower, "{$protected}/") || str_starts_with($protected, "{$lower}/")) {
                throw new InvalidArgumentException(
                    "« {$path} » ne peut pas être exclu de l'archive : il recouvre {$protected}/, dont le serveur a besoin ("
                    . (self::HISTORY_DIR === $protected ? 'historique du projet, pour le garde-fou Source-HEAD' : 'dépendances à mettre en place en prod') . ').',
                );
            }
        }

        return $clean;
    }

    /**
     * Retire « php bin/console » d'une commande à proposer après la fusion : mergit l'ajoute lui-même.
     *
     * Cas concret : « php bin/console app:reindex » serait lancée en prod « php bin/console php bin/console app:reindex ».
     *
     * @return string Commande et ses arguments (ex. « app:reindex --force »).
     *
     * @throws InvalidArgumentException Rien après « php bin/console ».
     */
    public static function command(string $command): string
    {
        $clean = trim((string) preg_replace('#^(?:php\s+)?(?:\./)?bin[/\\\\]console(?=\s|$)#i', '', trim($command)));
        if ('' === $clean) {
            throw new InvalidArgumentException("« {$command} » : indiquez la commande à lancer (ex. doctrine:migrations:migrate).");
        }

        return $clean;
    }

    /** @return list<string> Chemins que l'archive doit toujours contenir : l'historique, et chaque dossier de {@see Dependency}. */
    public static function protectedPaths(): array
    {
        return [self::HISTORY_DIR, ...array_map(static fn (Dependency $dependency): string => $dependency->value, Dependency::cases())];
    }
}
