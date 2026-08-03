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

use Clchevrin\ProdMergit\Command\GitDepsCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;

/**
 * Copie miroir des dépendances, qui ne passent volontairement pas par git.
 */
#[CoversClass(GitDepsCommand::class)]
final class GitDepsCommandTest extends GitWorkspaceTestCase
{
    private string $project;
    private string $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = $this->workspace . '/projet';
        $this->target  = $this->workspace . '/prod';
        $this->filesystem->mkdir([$this->project, $this->target]);
    }

    public function testItFailsWhenHostTargetDirIsMissing(): void
    {
        $tester = $this->runCommand(new GitDepsCommand($this->project));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('HOST_TARGET_DIR', $tester->getDisplay());
    }

    public function testItFailsWhenTheDestinationDoesNotExist(): void
    {
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $this->workspace . '/inexistant');

        $tester = $this->runCommand(new GitDepsCommand($this->project));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("n'existe pas", $tester->getDisplay());
    }

    public function testItCopiesTheDefaultDependencyDirectories(): void
    {
        $this->writeFile($this->project, 'vendor/autoload.php', "<?php\n");
        $this->writeFile($this->project, 'node_modules/paquet/index.js', 'module.exports = 1;');
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $this->target);

        $tester = $this->runCommand(new GitDepsCommand($this->project));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileExists($this->target . '/vendor/autoload.php');
        self::assertFileExists($this->target . '/node_modules/paquet/index.js');
    }

    public function testItMirrorsInsteadOfMerging(): void
    {
        // Un vendor ne se fusionne pas, il se remplace : ce qui a disparu de la
        // source doit disparaître de la destination, sinon la prod conserverait
        // d'anciennes bibliothèques désinstallées.
        $this->writeFile($this->project, 'vendor/garde.php', "<?php\n");
        $this->writeFile($this->target, 'vendor/relique.php', "<?php\n");
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $this->target);

        $this->runCommand(new GitDepsCommand($this->project));

        self::assertFileExists($this->target . '/vendor/garde.php');
        self::assertFileDoesNotExist($this->target . '/vendor/relique.php');
    }

    public function testItAcceptsCustomDirectories(): void
    {
        $this->writeFile($this->project, 'assets-compiles/app.css', 'body{}');
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $this->target);

        $tester = $this->runCommand(
            new GitDepsCommand($this->project),
            ['dirs' => ['assets-compiles']],
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileExists($this->target . '/assets-compiles/app.css');
    }

    public function testItSkipsDirectoriesAbsentFromTheProject(): void
    {
        // Un projet sans node_modules ne doit pas faire échouer le déploiement.
        $this->writeFile($this->project, 'vendor/autoload.php', "<?php\n");
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $this->target);

        $tester = $this->runCommand(new GitDepsCommand($this->project));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('ignoré', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->target . '/node_modules');
    }
}
