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

use Clchevrin\ProdMergit\Command\AbstractGitCommand;
use Clchevrin\ProdMergit\Command\GitCheckCommand;
use Clchevrin\ProdMergit\Console\MergitStyle;
use Clchevrin\ProdMergit\ProdMergitBundle;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\Journal;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Journal des commandes : contenu, code, secrets masqués, nettoyage, et branchement par le conteneur.
 */
#[CoversClass(Journal::class)]
#[CoversClass(AbstractGitCommand::class)]
final class JournalTest extends GitWorkspaceTestCase
{
    public function testACommandFromTheContainerKeepsItsJournalAndAnnouncesIt(): void
    {
        // Projet de dév sans MERGIT_… : check échoue, et l'état du dépôt est noté en plus.
        $this->initRepository($this->workspace);
        $this->commitChanges($this->workspace, ['.gitignore' => "/vendor/\n", 'src/App.php' => "v1\n"], 'v1 en dév');
        $command = $this->containerCommand();
        $tester  = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute([]));

        $files = glob($this->workspace . '/var/log/mergit/*.log') ?: [];
        self::assertCount(1, $files);
        self::assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2}_\d{6}_check_([2-9A-Z]{6})\.log$/', $files[0]);
        $code = substr($files[0], -10, 6);
        self::assertStringContainsString("Journal {$code} : ", $tester->getDisplay());

        $journal = (string) file_get_contents($files[0]);
        self::assertStringContainsString("mergit:check — journal {$code}", $journal);
        self::assertStringContainsString('MERGIT_TARGET_DIR : (absente)', $journal);
        self::assertMatchesRegularExpression('/git +\[code 0, \d+ ms\] git --version/', $journal);
        self::assertMatchesRegularExpression('/état +\[code 0, \d+ ms\] git --no-optional-locks status --short --branch/', $journal);
        self::assertStringContainsString('✗ MERGIT_RELAY_DIR est absente', $journal, 'Ce qui s’affiche est noté, sans balises.');
        self::assertStringContainsString('fin      code retour 1', $journal);

        // var/ n'est pas ignoré par ce projet : le journal ne doit pas être livré pour autant.
        self::assertSame('', trim($this->git(['status', '--porcelain'], $this->workspace)->getOutput()));
    }

    public function testAnswersAndErrorsAreRecorded(): void
    {
        $journal = $this->journal();
        $journal->start('mergit:merge', []);
        $input = new ArrayInput([]);
        $input->setStream($this->stream("o\n3\n"));
        $input->setInteractive(true);
        $io = new MergitStyle($input, new BufferedOutput(), $journal);

        $io->confirm('Lancer la fusion ?');
        $io->ask('Combien ?');
        try {
            $io->step('Calcul:', static fn (): int => throw new \RuntimeException('raison précise'), static fn (): string => 'jamais');
        } catch (\RuntimeException) {
        }
        $journal->finish(1);

        $text = $this->read($journal);
        self::assertMatchesRegularExpression('/affiche +.*Lancer la fusion \? \[o\/N\]/', $text);
        self::assertMatchesRegularExpression('/réponse +oui/', $text);
        self::assertMatchesRegularExpression('/réponse +3/', $text);
        self::assertStringContainsString('RuntimeException (', $text);
        self::assertStringContainsString('raison précise', $text);
        self::assertStringContainsString('#0 ', $text, 'La trace est gardée.');
    }

    public function testSecretsAreMaskedAndLongOutputsKeepTheirBothEnds(): void
    {
        $journal = $this->journal();
        $journal->start('mergit:merge', ['url' => 'mysql://root:motdepasse@localhost/appli']);
        $journal->log('info', 'APP_SECRET=abc123 et DB_PASSWORD = xyz789');
        $journal->log('info', 'liste', implode("\n", array_map(static fn (int $n): string => "ligne {$n}.", range(1, 1000))));
        $journal->finish(0);

        $text = $this->read($journal);
        foreach (['motdepasse', 'abc123', 'xyz789'] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
        self::assertStringContainsString('mysql://***@localhost/appli', $text);
        self::assertStringContainsString('ligne 1.', $text);
        self::assertStringContainsString('ligne 1000.', $text);
        self::assertStringNotContainsString('ligne 500.', $text);
        self::assertStringContainsString('800 ligne(s) omise(s)', $text);
    }

    public function testWarningsHiddenByTheCodeAreRecorded(): void
    {
        $journal = $this->journal();
        $journal->start('mergit:merge', []);
        @rename($this->workspace . '/absent', $this->workspace . '/ailleurs');
        $journal->finish(0);
        $closed = $this->read($journal);
        @rename($this->workspace . '/absent', $this->workspace . '/ailleurs');

        self::assertMatchesRegularExpression('/php +rename\(/', $closed);
        self::assertSame($closed, $this->read($journal), 'Une fois clos, le journal n’écoute plus PHP.');
    }

    public function testOnlyTheLatestJournalsAreKept(): void
    {
        $dir = $this->workspace . '/var/log/mergit';
        for ($i = 0; $i < Journal::KEEP + 5; ++$i) {
            $this->writeFile($dir, sprintf('2026-01-01_%06d_merge_ABCDEF.log', $i), '');
        }
        $this->writeFile($dir, 'note.txt', 'pas un journal');

        $journal = $this->journal();
        $journal->start('mergit:check', []);
        $journal->finish(0);

        self::assertCount(Journal::KEEP, glob("{$dir}/*.log") ?: []);
        self::assertFileDoesNotExist("{$dir}/2026-01-01_000000_merge_ABCDEF.log");
        self::assertFileExists("{$dir}/note.txt");
    }

    public function testAJournalThatCannotBeWrittenBlocksNothing(): void
    {
        // Un fichier à la place du dossier des logs : impossible d'y créer quoi que ce soit.
        $this->writeFile($this->workspace, 'var', 'un fichier');
        $journal = $this->journal();

        $journal->start('mergit:merge', []);
        $journal->log('info', 'perdu');
        $journal->finish(0);

        self::assertNull($journal->path());
        self::assertTrue((new GitRunner('git', $journal))->run(['--version'], $this->workspace)->isSuccessful());
    }

    // -------------------------------------------------------------------------

    private function journal(): Journal { return new Journal($this->workspace . '/var/log'); }

    private function read(Journal $journal): string { return (string) file_get_contents((string) $journal->path()); }

    /** @return resource */
    private function stream(string $answers)
    {
        $stream = fopen('php://memory', 'w+') ?: throw new \RuntimeException('php://memory indisponible.');
        fwrite($stream, $answers);
        rewind($stream);

        return $stream;
    }

    /** Commande construite par le conteneur, avec les services du bundle : c'est lui qui branche le journal. */
    private function containerCommand(): Command
    {
        $extension = (new ProdMergitBundle())->getContainerExtension();
        self::assertNotNull($extension);
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', $this->workspace);
        $container->setParameter('kernel.project_dir', $this->workspace);
        $container->setParameter('kernel.logs_dir', $this->workspace . '/var/log');
        $extension->load([], $container);
        $container->getDefinition(GitCheckCommand::class)->setPublic(true);
        $container->compile();

        $command = $container->get(GitCheckCommand::class);
        self::assertInstanceOf(Command::class, $command);

        return $command;
    }
}
