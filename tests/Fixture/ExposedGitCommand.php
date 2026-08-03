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

use Clchevrin\ProdMergit\Command\AbstractGitCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Sonde de test : rend publics les helpers protégés d'AbstractGitCommand.
 *
 * La classe mère est abstraite et ses utilitaires sont protégés, ce qui est le bon
 * choix de conception. Plutôt que de forcer l'accès par réflexion — fragile au
 * moindre renommage et illisible — on passe par une sous-classe dédiée aux tests,
 * qui se contente de déléguer.
 */
#[AsCommand(name: 'tests:exposed')]
final class ExposedGitCommand extends AbstractGitCommand
{
    public function callEnv(string $name): ?string
    {
        return $this->env($name);
    }

    /** @return list<string> */
    public function callLines(string $output): array
    {
        return $this->lines($output);
    }

    public function callResolveRemoteName(?string $argument): string
    {
        return $this->resolveRemoteName($argument);
    }

    public function callRelayPath(): ?string
    {
        return $this->relayPath();
    }

    public function callIsGitRepository(string $dir): bool
    {
        return $this->isGitRepository($dir);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return self::SUCCESS;
    }
}
