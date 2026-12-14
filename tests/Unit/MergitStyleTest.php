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

namespace Clchevrin\ProdMergit\Tests\Unit;

use Clchevrin\ProdMergit\Console\MergitStyle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * Erreurs des commandes mergit : affichées en -q, tues en --silent.
 */
#[CoversClass(MergitStyle::class)]
final class MergitStyleTest extends TestCase
{
    public function testAnErrorIsShownAsUsualInNormalMode(): void
    {
        $output = new BufferedOutput();
        (new MergitStyle(new ArrayInput([]), $output))->error('Archive trop grosse.');

        self::assertStringContainsString('[ERROR] Archive trop grosse.', $output->fetch());
    }

    public function testQuietKeepsTheErrorsAndOnlyThem(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);
        $io     = new MergitStyle(new ArrayInput([]), $output);

        $io->title('Archive de transfert du projet');
        $io->success('Archive prête.');
        $io->error("Archive trop grosse.\nElle a été supprimée.");

        $display = $output->fetch();
        self::assertStringContainsString('[ERROR] Archive trop grosse.', $display);
        self::assertStringContainsString('Elle a été supprimée.', $display);
        self::assertStringNotContainsString('Archive prête', $display);
        self::assertStringNotContainsString('Archive de transfert', $display);
    }

    public function testInQuietModeTheErrorGoesToTheErrorOutput(): void
    {
        $stderr  = new StreamOutput(fopen('php://memory', 'w+') ?: throw new \RuntimeException('php://memory indisponible.'));
        $console = new ConsoleOutput();
        $console->setErrorOutput($stderr);
        $console->setVerbosity(OutputInterface::VERBOSITY_QUIET);

        (new MergitStyle(new ArrayInput([]), $console))->error('Taille illisible : « 12X ».');

        rewind($stderr->getStream());
        self::assertStringContainsString('[ERROR] Taille illisible : « 12X ».', (string) stream_get_contents($stderr->getStream()));
    }

    public function testSilentSilencesEvenTheErrors(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_SILENT);
        (new MergitStyle(new ArrayInput([]), $output))->error('Archive trop grosse.');

        self::assertSame('', $output->fetch());
    }

    public function testFormattingTagsInTheMessageAreNotInterpreted(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);
        (new MergitStyle(new ArrayInput([]), $output))->error('Chemin <info>refusé</info>');

        self::assertStringContainsString('Chemin <info>refusé</info>', $output->fetch());
    }
}
