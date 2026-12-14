<?php

/*
 * Ce fichier fait partie du paquet prod-mergit.
 *
 * Copyright (c) 2026 Communauté d'agglomération du Saint-Quentinois
 *
 * Licensed under the EUPL
 *
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Clchevrin\ProdMergit\Tests\Fixture;

/**
 * Pose et restaure des variables d'environnement le temps d'un test.
 *
 * MergitContext et ProdConsole consultent successivement $_ENV, $_SERVER puis
 * getenv(). Les trois sources sont donc écrites ensemble, sans quoi une valeur
 * héritée du poste pourrait masquer celle du test — et la suite deviendrait dépendante
 * de la machine qui l'exécute.
 */
trait ManagesEnvironment
{
    /** @var array<string, array{0: mixed, 1: mixed, 2: string|false}> Valeurs d'origine, restituées telles quelles. */
    private array $environmentBackup = [];

    /**
     * Définit une variable dans les trois sources, ou la supprime si $value est null.
     */
    protected function setEnvironmentVariable(string $name, ?string $value): void
    {
        if (!\array_key_exists($name, $this->environmentBackup)) {
            $this->environmentBackup[$name] = [
                $_ENV[$name] ?? null,
                $_SERVER[$name] ?? null,
                getenv($name),
            ];
        }

        if (null === $value) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);

            return;
        }

        $_ENV[$name]    = $value;
        $_SERVER[$name] = $value;
        putenv("{$name}={$value}");
    }

    /**
     * Remet toutes les variables touchées dans leur état d'origine.
     */
    protected function restoreEnvironmentVariables(): void
    {
        foreach ($this->environmentBackup as $name => [$env, $server, $raw]) {
            if (null === $env) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $env;
            }

            if (null === $server) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }

            if (false === $raw) {
                putenv($name);
            } else {
                putenv("{$name}={$raw}");
            }
        }

        $this->environmentBackup = [];
    }
}
