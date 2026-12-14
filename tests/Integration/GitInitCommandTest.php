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

use Clchevrin\ProdMergit\Command\GitInitCommand;
use Clchevrin\ProdMergit\Service\ConfigWriter;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\MergitSettings;
use Clchevrin\ProdMergit\Service\ProdMerger;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * mergit:init : questions, valeurs proposées, réponses refusées, écriture après confirmation.
 */
#[CoversClass(GitInitCommand::class)]
final class GitInitCommandTest extends GitWorkspaceTestCase
{
    private string $project;
    private string $relay;
    private string $prod;

    protected function setUp(): void
    {
        parent::setUp();

        // Projet de dév sans dépôt git : code, cache ignoré.
        $this->project = $this->workspace . '/appli';
        $this->relay   = $this->workspace . '/relais.git';
        $this->prod    = $this->workspace . '/prod';
        $this->writeFile($this->project, '.gitignore', "/var/\n/vendor/\n");
        $this->writeFile($this->project, 'src/App.php', "<?php\n");
        $this->writeFile($this->project, 'var/cache/dev/container.php', "<?php\n");
    }

    public function testItWritesThePathsAndTheSettings(): void
    {
        $tester = $this->init([
            str_replace('/', '\\', $this->relay), $this->prod, 'o',
            '500M', 'var/cache', '3', 'doctrine:migrations:migrate', 'o',
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('absent ou vide : créé au premier « mergit:merge »', $tester->getDisplay());
        self::assertStringContainsString('nouvelle prod', $tester->getDisplay());
        self::assertSame("MERGIT_RELAY_DIR='{$this->relay}'\nMERGIT_TARGET_DIR='{$this->prod}'\n", file_get_contents($this->project . '/.env.local'));
        self::assertSame(
            ConfigWriter::renderSettings(new MergitSettings(500 * 1024 ** 2, ['var/cache'], 3, ['doctrine:migrations:migrate'])),
            file_get_contents($this->project . '/' . ConfigWriter::SETTINGS_FILE),
        );
    }

    public function testRefusedAnswersAreAskedAgain(): void
    {
        // Un dossier de l'appli donné comme relais, puis src/ (livré) donné comme exclusion.
        $notARelay = $this->workspace . '/autre-appli';
        $this->writeFile($notARelay, 'index.php', "<?php\n");

        $tester = $this->init([$notARelay, $this->relay, $this->project, $this->prod, 'n', '1 Go', '', 'src', 'var/cache', '0', '', '', 'n']);

        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString("n'est pas un relais (dépôt git bare)", $display);
        self::assertStringContainsString('La prod ne peut pas être ce dossier même', $display);
        self::assertStringContainsString('Taille illisible', $display);
        self::assertStringContainsString('Non ignoré par le .gitignore, donc livré : src/', $display);
        self::assertStringContainsString('Nombre de versions à garder illisible', $display);
        self::assertFileDoesNotExist($this->project . '/.env.local', 'Écriture refusée : rien n’est écrit.');
    }

    public function testCurrentSettingsAreProposedAndRewritingIsAnnounced(): void
    {
        $this->writeFile($this->project, ConfigWriter::SETTINGS_FILE, "# réglé à la main\nprod_mergit: ~\n");
        $current = new MergitSettings(1024 ** 3, ['var/cache'], 2, ['app:reindex']);

        // Aucun chemin : rien à écrire dans .env.local, aucune question ; puis Entrée partout, et « - » pour vider keep.
        $tester = $this->init(['', '', '', '', '-', '', 'o'], $current);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('il sera réécrit', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertFileDoesNotExist($this->project . '/.env.local');
        self::assertSame(
            ConfigWriter::renderSettings(new MergitSettings(1024 ** 3, ['var/cache'], null, ['app:reindex'])),
            file_get_contents($this->project . '/' . ConfigWriter::SETTINGS_FILE),
        );
    }

    public function testItRefusesToRunInAProdAndWithoutQuestions(): void
    {
        $this->initRepository($this->prod);
        $this->markAsProd($this->prod);

        $inProd = $this->init([], new MergitSettings(), $this->prod);
        self::assertSame(Command::FAILURE, $inProd->getStatusCode());
        self::assertStringContainsString('Ce dossier est une prod déployée par mergit', (string) preg_replace('/\s+/', ' ', $inProd->getDisplay()));

        $silent = new CommandTester($this->command(new MergitSettings(), $this->project));
        $silent->execute([], ['interactive' => false]);
        self::assertSame(Command::FAILURE, $silent->getStatusCode());
    }

    // -------------------------------------------------------------------------

    /** @param list<string> $inputs Réponses, dans l'ordre. */
    private function init(array $inputs, MergitSettings $settings = new MergitSettings(), ?string $dir = null): CommandTester
    {
        $tester = new CommandTester($this->command($settings, $dir ?? $this->project));
        $tester->setInputs($inputs);
        $tester->execute([], ['interactive' => true]);

        return $tester;
    }

    private function command(MergitSettings $settings, string $dir): GitInitCommand
    {
        $git = new GitRunner();

        return new GitInitCommand($git, new MergitContext($dir), new ProdMerger($git), new IgnoreChecker($git), new ConfigWriter(), $settings);
    }
}
