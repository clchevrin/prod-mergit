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

namespace Clchevrin\ProdMergit\Exception;

/**
 * Git est introuvable, trop ancien ou trop récent : la commande ne peut pas s'exécuter.
 *
 * Le message s'adresse à la personne qui lance la commande et s'affiche tel quel.
 */
final class GitUnavailableException extends \RuntimeException
{
    /** @return self Git ne répond pas : absent du PATH ou exécutable invalide. */
    public static function notFound(): self
    {
        return new self('Exécution impossible : git est introuvable. Vérifiez que git.exe est installé et présent dans le PATH.');
    }

    /**
     * @param string $version Version détectée.
     * @param string $minimum Version minimale requise.
     *
     * @return self Git présent mais trop ancien.
     */
    public static function tooOld(string $version, string $minimum): self
    {
        return new self("Exécution impossible : Git {$version} détecté, {$minimum} minimum requis. Vérifiez que git.exe est à jour.");
    }

    /**
     * @param string $version Version détectée.
     * @param string $covered Versions couvertes.
     *
     * @return self Git plus récent que ce que mergit couvre.
     */
    public static function notCovered(string $version, string $covered): self
    {
        return new self("Exécution impossible : Git {$version} détecté, cette version de mergit couvre git {$covered}. Mettez mergit à jour, ou installez un git 2.x.");
    }
}
