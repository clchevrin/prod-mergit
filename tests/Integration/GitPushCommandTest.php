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

use Clchevrin\ProdMergit\Command\GitPushCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;

/**
 * Côté source : commit du projet et poussée vers le dépôt relais.
 */
#[CoversClass(GitPushCommand::class)]
final class GitPushCommandTest extends GitWorkspaceTestCase
{
    public function testItFailsWhenHostRemoteDirIsMissing(): void
    {
        $project = $this->workspace . '/projet';
        $this->initRepository($project);
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $this->workspace . '/prod');

        $tester = $this->runCommand(new GitPushCommand($project));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('HOST_REMOTE_DIR', $tester->getDisplay());
    }

    public function testItFailsWhenHostTargetDirIsMissing(): void
    {
        $project = $this->workspace . '/projet';
        $this->initRepository($project);
        $this->setEnvironmentVariable('HOST_REMOTE_DIR', $this->workspace . '/relais');

        $tester = $this->runCommand(new GitPushCommand($project));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('HOST_TARGET_DIR', $tester->getDisplay());
    }

    public function testItCreatesTheBareRelayAndPushesTheCode(): void
    {
        $project = $this->workspace . '/projet';
        $relay   = $this->workspace . '/relais';

        $this->initRepository($project);
        $this->writeFile($project, 'src/App.php', "<?php\nreturn 'v1';\n");

        $this->setEnvironmentVariable('HOST_REMOTE_DIR', $relay);
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $this->workspace . '/prod');

        $tester = $this->runCommand(new GitPushCommand($project), ['name' => 'demo']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        // Le relais doit exister et être un dépôt git.
        self::assertDirectoryExists($relay);
        self::assertTrue(
            $this->git(['rev-parse', '--git-dir'], $relay)->isSuccessful(),
            'Le relais créé n’est pas un dépôt git valide.',
        );

        // Et la branche « main » doit y être arrivée avec notre fichier.
        $listing = $this->git(['ls-tree', '-r', '--name-only', 'main'], $relay);
        self::assertTrue($listing->isSuccessful(), $listing->getErrorOutput());
        self::assertStringContainsString('src/App.php', $listing->getOutput());
    }

    public function testItRespectsTheGitignoreOfTheProject(): void
    {
        $project = $this->workspace . '/projet';
        $relay   = $this->workspace . '/relais';

        $this->initRepository($project);
        $this->writeFile($project, '.gitignore', "vendor/\n");
        $this->writeFile($project, 'src/App.php', "<?php\n");
        $this->writeFile($project, 'vendor/enorme.txt', 'ne doit pas partir par git');

        $this->setEnvironmentVariable('HOST_REMOTE_DIR', $relay);
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $this->workspace . '/prod');

        $tester = $this->runCommand(new GitPushCommand($project), ['name' => 'demo']);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        // C'est la promesse centrale du paquet : le code part par git, les grosses
        // dépendances sont transférées à part par mergit:deps.
        $listing = $this->git(['ls-tree', '-r', '--name-only', 'main'], $relay)->getOutput();
        self::assertStringContainsString('src/App.php', $listing);
        self::assertStringNotContainsString('vendor/enorme.txt', $listing);
    }

    public function testItUsesTheCustomCommitMessage(): void
    {
        $project = $this->workspace . '/projet';
        $relay   = $this->workspace . '/relais';

        $this->initRepository($project);
        $this->writeFile($project, 'src/App.php', "<?php\n");

        $this->setEnvironmentVariable('HOST_REMOTE_DIR', $relay);
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $this->workspace . '/prod');

        $this->runCommand(
            new GitPushCommand($project),
            ['name' => 'demo', '--message' => 'Mise en production du correctif'],
        );

        $subject = trim($this->git(['log', '-1', '--pretty=%s'], $project)->getOutput());
        self::assertSame('Mise en production du correctif', $subject);
    }
}
