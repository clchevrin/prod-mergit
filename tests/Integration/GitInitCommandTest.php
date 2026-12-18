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

    public function testAFolderInsideAnotherIsAskedAgain(): void
    {
        // Relais dans le projet, puis prod qui contiendrait le relais.
        $tester = $this->init([$this->project . '/var/relais', $this->prod . '/relais', $this->prod, $this->workspace . '/site', 'o', '', '', '', '', 'n']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(2, substr_count($tester->getDisplay(), "Un dossier est dans l'autre"));
        self::assertSame("MERGIT_RELAY_DIR='{$this->prod}/relais'\nMERGIT_TARGET_DIR='{$this->workspace}/site'\n", file_get_contents($this->project . '/.env.local'));
    }

    public function testTheRelayOfAnotherAccountIsStillARelay(): void
    {
        $this->git(['init', '--bare', $this->relay], $this->workspace);
        $this->workFromAnotherAccount();

        // Refusé, le relais est redemandé, comme toute réponse que mergit ne peut pas retenir.
        $tester = $this->init([$this->relay, 'n', $this->relay, 'o', $this->prod, 'o', '', '', '', '', 'n']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(2, substr_count($tester->getDisplay(), 'Autoriser git'));
        self::assertStringContainsString('relais existant', $tester->getDisplay());
        self::assertStringContainsString($this->relay, (string) file_get_contents($this->project . '/.env.local'));
    }

    public function testAQuestionMarkShowsTheHelpThenAsksAgain(): void
    {
        // « ? » à chacune des six questions, puis Entrée ; les confirmations refusent l'écriture.
        $tester = $this->init(['?', '', '?', '', 'n', '?', '', '?', '', '?', '', '?', '', 'n'], new MergitSettings(exclude: ['var/cache', 'var/log']));

        $display = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertSame(12, substr_count($display, '(? : aide)'), 'Chaque question est reposée une fois.');
        foreach (['C:/git/relay', 'C:/var/www', '500M', 'var/cache | var/log', '3', 'doctrine:migrations:migrate | app:reindex'] as $example) {
            self::assertStringContainsString(" : {$example}", $display);
        }
        self::assertStringContainsString('pas de limite', $display, 'Sans valeur en place, l’aide dit ce que vaut Entrée.');
        self::assertStringContainsString('garder var/cache | var/log', $display, 'Avec une valeur en place, Entrée la garde.');
    }

    public function testListsAreSeparatedByPipes(): void
    {
        // Virgules refusées dans les chemins ; dans une commande, seulement suivies d'un espace.
        $tester = $this->init([
            '', '', 'n',
            '', 'var/cache,var/log', '*.log', 'var/cache | var/log', '',
            'app:a, app:b', 'php bin/console app:export --types=pdf,csv | app:reindex', 'o',
        ]);

        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(2, substr_count($display, 'Séparez les valeurs par « | »'));
        self::assertStringContainsString('les jokers * et ? ne sont pas gérés', $display);
        self::assertSame(
            ConfigWriter::renderSettings(new MergitSettings(null, ['var/cache', 'var/log'], null, ['app:export --types=pdf,csv', 'app:reindex'])),
            file_get_contents($this->project . '/' . ConfigWriter::SETTINGS_FILE),
        );
    }

    public function testCurrentSettingsAreProposedAndRewritingIsAnnounced(): void
    {
        $this->writeFile($this->project, ConfigWriter::SETTINGS_FILE, "# réglé à la main\nprod_mergit: ~\n");
        $current = new MergitSettings(1024 ** 3, ['var/cache'], 2, ['app:reindex']);

        // Entrée partout (confirmations comprises), et « - » pour vider keep.
        $tester = $this->init(['', '', '', '', '', '-', '', ''], $current);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('il sera réécrit', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame(
            ConfigWriter::renderSettings(new MergitSettings(1024 ** 3, ['var/cache'], null, ['app:reindex'])),
            file_get_contents($this->project . '/' . ConfigWriter::SETTINGS_FILE),
        );
    }

    public function testEnterEverywhereWritesBothFilesWithEmptyValues(): void
    {
        // Poste de dév, rien de connu : Entrée à chaque question, confirmations comprises ([O/n]).
        $tester = $this->init(['', '', '', '', '', '', '', '']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Créer .env.local avec ces lignes ? [O/n]', $tester->getDisplay());
        self::assertSame("MERGIT_RELAY_DIR=\nMERGIT_TARGET_DIR=\n", file_get_contents($this->project . '/.env.local'), 'Vides, les variables montrent ce qui reste à renseigner.');
        self::assertSame(ConfigWriter::renderSettings(new MergitSettings()), file_get_contents($this->project . '/' . ConfigWriter::SETTINGS_FILE));

        // Une fois connus (sur le serveur), les chemins remplacent les lignes vides, sur place.
        $this->init([$this->relay, $this->prod, '', '', '', '', '', '']);
        self::assertSame("MERGIT_RELAY_DIR='{$this->relay}'\nMERGIT_TARGET_DIR='{$this->prod}'\n", file_get_contents($this->project . '/.env.local'));
    }

    public function testADashEmptiesAPathAlreadyWritten(): void
    {
        file_put_contents($this->project . '/.env.local', "APP_ENV=dev\nMERGIT_RELAY_DIR='{$this->relay}'\n");
        $_ENV['MERGIT_RELAY_DIR'] = $this->relay;

        try {
            $tester = $this->init(['-', '', '', '', '', '', '', 'n']);
        } finally {
            unset($_ENV['MERGIT_RELAY_DIR']);
        }

        self::assertStringContainsString("[{$this->relay}]", $tester->getDisplay(), 'La valeur en place est proposée.');
        self::assertSame("APP_ENV=dev\nMERGIT_RELAY_DIR=\nMERGIT_TARGET_DIR=\n", file_get_contents($this->project . '/.env.local'));
    }

    public function testNothingIsWrittenWhenTheWritingIsRefused(): void
    {
        $this->init(['', '', 'n', '', '', '', '', 'n']);

        self::assertFileDoesNotExist($this->project . '/.env.local');
        self::assertFileDoesNotExist($this->project . '/' . ConfigWriter::SETTINGS_FILE);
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
