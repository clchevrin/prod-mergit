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

use Clchevrin\ProdMergit\Command\GitLogCommand;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\ProdMerger;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * mergit:log : ligne principale de la prod classée par type, puis rollbacks.
 */
#[CoversClass(GitLogCommand::class)]
final class GitLogCommandTest extends GitWorkspaceTestCase
{
    private string $prod;

    protected function setUp(): void
    {
        parent::setUp();

        // Historique type : Baseline, Delta prod, Déploiement (avec Source-HEAD), puis un rollback.
        $this->prod = $this->workspace . '/prod';
        $this->initRepository($this->prod);
        $this->commitChanges($this->prod, ['src/App.php' => "v1\n"], 'Baseline prod');
        $this->commitChanges($this->prod, ['src/App.php' => "v1 corrigé\n"], 'Delta prod 2026-12-08 08:00 — modifications faites sur le serveur');
        $this->git(['checkout', '--quiet', '-b', 'livraison'], $this->prod);
        $this->commitChanges($this->prod, ['src/Export.php' => "export\n"], 'Livraison 2026-12-08 08:55 — v2');
        $this->git(['checkout', '--quiet', 'main'], $this->prod);
        $this->git(['merge', '--no-ff', '-m', "Déploiement 2026-12-08 09:00 — v2\n\nSource-HEAD: abcdef1234567890\nLivraison: 0123456789", 'livraison'], $this->prod);
        $this->git(['tag', 'avant-rollback-20261208-091500', 'HEAD'], $this->prod);
        $this->markAsProd($this->prod);
    }

    public function testItClassifiesTheMainLineThenListsTheRollbacks(): void
    {
        $tester  = $this->log();
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertMatchesRegularExpression('/Déploiement .+ Déploiement 2026-12-08 09:00 — v2 .+ abcdef1/u', $display);
        self::assertMatchesRegularExpression('/Delta prod .+ Delta prod 2026-12-08 08:00/u', $display);
        self::assertMatchesRegularExpression('/Baseline .+ Baseline prod/u', $display);
        self::assertStringNotContainsString('Livraison 2026-12-08 08:55', $display, 'Seule la ligne principale de la prod est listée.');
        self::assertMatchesRegularExpression('/08\/12\/2026 09:15 .+ Rollback .+ avant-rollback-20261208-091500/u', $display);
    }

    public function testTheLimitIsRespectedAndValidated(): void
    {
        self::assertStringContainsString('1 entrée(s) sur 3', $this->log('1')->getDisplay());
        self::assertSame(Command::FAILURE, $this->log('zéro')->getStatusCode());
    }

    public function testItFailsOutsideOfAGitRepository(): void
    {
        $dir = $this->workspace . '/pas-un-depot';
        $this->filesystem->mkdir($dir);

        self::assertSame(Command::FAILURE, $this->log('10', $dir)->getStatusCode());
    }

    // -------------------------------------------------------------------------

    private function log(string $limit = '10', ?string $prod = null): CommandTester
    {
        $git = new GitRunner();

        return $this->runCommand(new GitLogCommand($git, new MergitContext($prod ?? $this->prod), new ProdMerger($git)), ['limit' => $limit]);
    }
}
