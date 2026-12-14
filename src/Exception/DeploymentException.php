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

use Symfony\Component\Process\Process;

/**
 * Une étape du déploiement ne peut pas aboutir.
 *
 * Le message s'adresse à la personne qui lance la commande et s'affiche tel quel. Pour un échec
 * de git, la sortie d'erreur de git y est ajoutée : le diagnostic ne demande pas de relancer en -vv.
 */
final class DeploymentException extends \RuntimeException
{
    /**
     * @param string $what Ce qui n'a pas pu être fait, en clair.
     * @param Process $process Processus git en échec.
     *
     * @return self Exception portant le message et la sortie d'erreur de git.
     */
    public static function gitFailed(string $what, Process $process): self
    {
        $detail = trim($process->getErrorOutput()) ?: trim($process->getOutput());

        return new self('' === $detail ? $what : "{$what}\n{$detail}");
    }
}
