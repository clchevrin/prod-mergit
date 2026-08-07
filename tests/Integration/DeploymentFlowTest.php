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

use Clchevrin\ProdMergit\Command\GitMergeCommand;
use Clchevrin\ProdMergit\Command\GitPushCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Le cycle complet : dev pousse vers le relais, la prod fusionne.
 *
 * C'est la raison d'être du paquet, et le seul endroit où le comportement
 * « no-delete » — la garantie la plus délicate — peut réellement être vérifié.
 * Trois dépôts sont montés à chaque test : la source, le relais bare, la prod.
 */
#[CoversClass(GitPushCommand::class)]
#[CoversClass(GitMergeCommand::class)]
final class DeploymentFlowTest extends GitWorkspaceTestCase
{
    private string $dev;
    private string $prod;
    private string $relay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dev   = $this->workspace . '/dev';
        $this->prod  = $this->workspace . '/prod';
        $this->relay = $this->workspace . '/relais';

        $this->initRepository($this->dev);
        $this->initRepository($this->prod);

        // La prod part d'une base committée, comme le prévoit la procédure de
        // premier déploiement affichée par mergit:push.
        $this->writeFile($this->prod, 'config-prod.txt', 'réglages propres à la prod');
        $this->commitAll($this->prod, 'Baseline prod');

        $this->setEnvironmentVariable('HOST_REMOTE_DIR', $this->relay);
        $this->setEnvironmentVariable('HOST_TARGET_DIR', $this->prod);
    }

    public function testCodeWrittenInDevReachesProd(): void
    {
        $this->writeFile($this->dev, 'src/App.php', "<?php\nreturn 'v1';\n");
        $this->assertPushSucceeds();

        $tester = $this->merge();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileExists($this->prod . '/src/App.php');
        self::assertStringContainsString('v1', (string) file_get_contents($this->prod . '/src/App.php'));
    }

    public function testFilesThatExistOnlyInProdAreNeverTouched(): void
    {
        $this->writeFile($this->dev, 'src/App.php', "<?php\n");
        $this->assertPushSucceeds();

        $this->merge();

        // Un fichier propre à la prod (uploads, réglages locaux…) doit survivre.
        self::assertFileExists($this->prod . '/config-prod.txt');
    }

    public function testUncommittedProdChangesAreCommittedBeforeMerging(): void
    {
        $this->writeFile($this->dev, 'src/App.php', "<?php\n");
        $this->assertPushSucceeds();

        // Quelqu'un a édité un fichier directement sur le serveur sans committer.
        $this->writeFile($this->prod, 'config-prod.txt', 'modifié à chaud en prod');

        $tester = $this->merge();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(
            'modifié à chaud en prod',
            (string) file_get_contents($this->prod . '/config-prod.txt'),
        );
        // Le delta prod doit avoir été capturé dans l'historique.
        self::assertStringContainsString(
            'Delta prod',
            $this->git(['log', '--pretty=%s'], $this->prod)->getOutput(),
        );
    }

    public function testDeletionsMadeInDevAreBlockedByDefault(): void
    {
        $this->writeFile($this->dev, 'src/App.php', "<?php\n");
        $this->writeFile($this->dev, 'src/Obsolete.php', "<?php\n");
        $this->assertPushSucceeds();
        $this->merge();
        self::assertFileExists($this->prod . '/src/Obsolete.php');

        // Dev supprime le fichier et pousse la suppression.
        unlink($this->dev . '/src/Obsolete.php');
        $this->assertPushSucceeds();

        $tester = $this->merge();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileExists(
            $this->prod . '/src/Obsolete.php',
            'Sans --delete, une suppression venant de dev ne doit pas atteindre la prod.',
        );
    }

    public function testDeleteOptionLetsDeletionsPropagate(): void
    {
        $this->writeFile($this->dev, 'src/App.php', "<?php\n");
        $this->writeFile($this->dev, 'src/Obsolete.php', "<?php\n");
        $this->assertPushSucceeds();
        $this->merge();

        unlink($this->dev . '/src/Obsolete.php');
        $this->assertPushSucceeds();

        $tester = $this->merge(allowDelete: true);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileDoesNotExist($this->prod . '/src/Obsolete.php');
    }

    public function testMergingTwiceReportsThatProdIsUpToDate(): void
    {
        $this->writeFile($this->dev, 'src/App.php', "<?php\n");
        $this->assertPushSucceeds();
        $this->merge();

        $tester = $this->merge();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('à jour', $tester->getDisplay());
    }

    public function testMergeFailsWhenTheRelayPathHoldsNoRepository(): void
    {
        // Cas décrit dans la documentation de la commande : HOST_REMOTE_DIR de la
        // prod ne correspond pas à celui de dev, le chemin ne mène nulle part.
        $this->setEnvironmentVariable('HOST_REMOTE_DIR', $this->workspace . '/chemin-inexistant');

        $tester = $this->merge();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('divergence', $tester->getDisplay());
    }

    private function assertPushSucceeds(): void
    {
        $tester = $this->runCommand(new GitPushCommand($this->dev), ['name' => 'demo']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    private function merge(bool $allowDelete = false): CommandTester
    {
        $input = ['name' => 'demo'];
        if ($allowDelete) {
            $input['--delete'] = true;
        }

        return $this->runCommand(new GitMergeCommand($this->prod), $input);
    }
}
