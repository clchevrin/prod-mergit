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

namespace Clchevrin\ProdMergit\Tests\Integration;

use Clchevrin\ProdMergit\Command\GitAuditCommand;
use Clchevrin\ProdMergit\Command\GitMergeCommand;
use Clchevrin\ProdMergit\Command\GitPushCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;

/**
 * Reprise après conflit : comptage des marqueurs et finalisation du merge.
 */
#[CoversClass(GitAuditCommand::class)]
final class GitAuditCommandTest extends GitWorkspaceTestCase
{
    public function testItFailsOutsideOfAGitRepository(): void
    {
        $dir = $this->workspace . '/pas-un-depot';
        $this->filesystem->mkdir($dir);

        $tester = $this->runCommand(new GitAuditCommand($dir));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    public function testItReportsNothingToDoWhenNoMergeIsInProgress(): void
    {
        $dir = $this->workspace . '/prod';
        $this->initRepository($dir);
        $this->writeFile($dir, 'a.txt', 'contenu');
        $this->commitAll($dir, 'Baseline');

        $tester = $this->runCommand(new GitAuditCommand($dir));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Aucun merge en cours', $tester->getDisplay());
    }

    public function testItListsRemainingConflictsThenFinalisesOnceResolved(): void
    {
        [$dev, $prod, $relay] = $this->buildConflictingRepositories();

        $this->setEnvironmentVariable('HOST_REMOTE_DIR', $relay);
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $prod);

        $this->runCommand(new GitPushCommand($dev), ['name' => 'demo']);
        $this->runCommand(new GitMergeCommand($prod), ['name' => 'demo']);

        // Le merge doit avoir laissé un conflit ouvert sur le fichier partagé.
        $audit = $this->runCommand(new GitAuditCommand($prod));
        self::assertSame(Command::SUCCESS, $audit->getStatusCode());
        self::assertStringContainsString('partage.txt', $audit->getDisplay());
        self::assertStringContainsString('conflit', $audit->getDisplay());

        // On résout à la main, comme le ferait la personne en production.
        file_put_contents($prod . '/partage.txt', "version arbitrée\n");

        $final = $this->runCommand(new GitAuditCommand($prod));
        self::assertSame(Command::SUCCESS, $final->getStatusCode(), $final->getDisplay());
        self::assertStringContainsString('finalisé', $final->getDisplay());

        // Plus aucun merge en cours : MERGE_HEAD a disparu.
        self::assertFalse(
            $this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'], $prod)->isSuccessful(),
            'Le merge aurait dû être finalisé.',
        );
    }

    /**
     * Monte une source et une prod qui modifient toutes deux la même ligne.
     *
     * @return array{0: string, 1: string, 2: string} dev, prod, relais
     */
    private function buildConflictingRepositories(): array
    {
        $dev   = $this->workspace . '/dev';
        $prod  = $this->workspace . '/prod';
        $relay = $this->workspace . '/relais';

        $this->initRepository($dev);
        $this->writeFile($dev, 'partage.txt', "version dev\n");

        $this->initRepository($prod);
        $this->writeFile($prod, 'partage.txt', "version prod\n");
        $this->commitAll($prod, 'Baseline prod');

        return [$dev, $prod, $relay];
    }
}
