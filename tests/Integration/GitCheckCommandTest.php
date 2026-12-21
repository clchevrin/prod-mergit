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

use Clchevrin\ProdMergit\Command\GitCheckCommand;
use Clchevrin\ProdMergit\Service\DeliveryBuilder;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\MergitSettings;
use Clchevrin\ProdMergit\Service\ProdConsole;
use Clchevrin\ProdMergit\Service\ProdMerger;
use Clchevrin\ProdMergit\Service\SnapshotWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * mergit:check : contrôles depuis le dossier décompressé ou depuis la prod, sans rien écrire.
 */
#[CoversClass(GitCheckCommand::class)]
final class GitCheckCommandTest extends GitWorkspaceTestCase
{
    private string $source;
    private string $relay;
    private string $prod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = $this->workspace . '/b';
        $this->relay  = $this->workspace . '/relais';
        $this->prod   = $this->workspace . '/prod';

        $this->initRepository($this->source);
        $this->commitChanges($this->source, ['.gitignore' => "/vendor/\n", 'src/App.php' => "v1\n", 'composer.lock' => "{\"v\": 1}\n"], 'v1 en dév');

        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', $this->relay);
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', $this->prod);
    }

    public function testBeforeAFirstDeliveryNothingBlocksAndNothingIsWritten(): void
    {
        $tester  = $this->check($this->source);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString(
            "Environnement:\n  ✓ lancé depuis {$this->source} (projet à livrer)\n  ✓ MERGIT_RELAY_DIR : {$this->relay}\n  ✓ MERGIT_TARGET_DIR : {$this->prod}\nProjet:\n",
            str_replace(\PHP_EOL, "\n", $display),
        );
        self::assertStringContainsString('il sera créé au premier « mergit:merge »', $display);
        self::assertStringContainsString("nouvelle prod : le dossier n'existe pas", $display);
        self::assertStringContainsString('première livraison', $display);
        self::assertDirectoryDoesNotExist($this->relay);
        self::assertDirectoryDoesNotExist($this->prod);
        self::assertSame('', trim($this->git(['remote'], $this->source)->getOutput()), 'Aucun remote ne doit être ajouté.');
    }

    public function testItBlocksDependenciesThatTheGitignoreLetsThrough(): void
    {
        // .gitignore vidé ; le projet utilise Composer (composer.lock) et npm (node_modules/).
        file_put_contents($this->source . '/.gitignore', '');
        $this->writeFile($this->source, 'node_modules/stimulus/index.js', "// js\n");

        $tester = $this->check($this->source);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("n'ignore pas node_modules/, vendor/", $tester->getDisplay());
        self::assertStringContainsString('/node_modules/', $tester->getDisplay());
    }

    public function testAProjectWithoutGitIsNormal(): void
    {
        $plain = $this->workspace . '/b-sans-git';
        $this->writeFile($plain, '.gitignore', "/vendor/\n");
        $this->writeFile($plain, 'src/App.php', "v1\n");

        $tester = $this->check($plain);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('projet sans historique git : « mergit:merge » créera le dépôt', $tester->getDisplay());
    }

    public function testItBlocksWithoutTheRelayDir(): void
    {
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', null);

        $tester = $this->check($this->source);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('MERGIT_RELAY_DIR est absente', $tester->getDisplay());
    }

    public function testItBlocksARelayPathThatIsNotARelay(): void
    {
        // MERGIT_RELAY_DIR recopié par erreur depuis MERGIT_TARGET_DIR : il désigne une copie de travail.
        $this->writeFile($this->relay, 'index.php', "prod\n");

        $tester = $this->check($this->source);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("n'est pas un relais", $tester->getDisplay());
    }

    public function testItBlocksARelayPlacedInsideTheProd(): void
    {
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', $this->prod . '/relais');

        $tester = $this->check($this->source);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("Un dossier est dans l'autre", $tester->getDisplay());
    }

    public function testAnArchiveWithoutTheLastDeliveryIsAPointOfAttention(): void
    {
        // « mergit:merge » posera la question : un historique réécrit (squash, amend) ne doit plus bloquer sans issue.
        $this->commitChanges($this->source, ['src/Export.php' => "export\n"], 'v2 en dév');
        $this->deliverAndPromote();
        $this->git(['checkout', '--quiet', '-b', 'autre-poste', 'HEAD~1'], $this->source);

        $tester = $this->check($this->source);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('! garde-fou Source-HEAD : cet historique git connaît la dernière livraison sans la contenir', $tester->getDisplay());
        self::assertStringContainsString('« mergit:merge » posera la question', $tester->getDisplay());
    }

    public function testItBlocksDependenciesThatDoNotMatchTheirLockFile(): void
    {
        $this->commitChanges($this->source, ['composer.lock' => json_encode(['packages' => [['name' => 'dompdf/dompdf', 'version' => 'v3.1.0']]], \JSON_THROW_ON_ERROR)], 'dompdf');
        $this->writeFile($this->source, 'vendor/composer/installed.json', json_encode(['dev' => true, 'packages' => []], \JSON_THROW_ON_ERROR));

        $tester = $this->check($this->source);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('vendor/ ne correspond pas à composer.lock :', $tester->getDisplay());
        self::assertStringContainsString(' - dompdf/dompdf : absent', $tester->getDisplay());
        self::assertStringContainsString('lancez « composer install », puis refaites l\'archive (mergit:pack)', $tester->getDisplay());

        // « composer install » fait.
        $this->writeFile($this->source, 'vendor/composer/installed.json', json_encode(['dev' => true, 'packages' => [['name' => 'dompdf/dompdf', 'version' => 'v3.1.0']]], \JSON_THROW_ON_ERROR));
        $fixed = $this->check($this->source);

        self::assertSame(Command::SUCCESS, $fixed->getStatusCode(), $fixed->getDisplay());
        self::assertStringContainsString('✓ dépendances : vendor/ : conforme à son fichier de lock', $fixed->getDisplay());
    }

    public function testItAnnouncesAFusionAwaitingItsArbitration(): void
    {
        $this->conflictingMerge(['a.txt' => "base\n"], ['a.txt' => "prod\n"], ['a.txt' => "dév\n"]);

        $tester = $this->check($this->source);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('mergit:audit', $tester->getDisplay());
    }

    public function testItAnnouncesTheDependencyCopyToCome(): void
    {
        // Prod installée, vendor/ jamais copié ; B a celui qu'attend le code.
        $this->deliverAndPromote();
        $this->git(['clone', '--quiet', $this->relay, $this->prod], $this->workspace);
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php\n");

        $tester  = $this->check($this->source);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString('prod en service, dernier commit', $display);
        self::assertStringContainsString("vendor/ : pas à la version qu'attend le code, la copie sera proposée", $display);
        self::assertStringContainsString('il sera réaligné au prochain « mergit:merge »', $display);
    }

    public function testFromTheProdItOnlyLooksAtTheProd(): void
    {
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', null);
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', null);
        $this->initRepository($this->prod);
        $this->commitChanges($this->prod, ['index.php' => "prod\n"], 'Baseline prod');
        $this->markAsProd($this->prod);

        $tester  = $this->check($this->prod);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString('(la prod elle-même)', $display);
        self::assertStringNotContainsString('MERGIT_', $display, 'Depuis la prod, les chemins du serveur ne sont pas attendus.');
    }

    public function testOnTheDevMachineTheServerPathsAreMissing(): void
    {
        // Projet de dév, package installé, rien de renseigné : ce n'est pas une prod, il manque les deux chemins.
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', null);
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', null);

        $tester  = $this->check($this->source);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('(projet à livrer)', $display);
        self::assertStringContainsString('.gitignore : les dépendances du projet sont ignorées', $display);
        self::assertStringContainsString('MERGIT_RELAY_DIR est absente', $display);
        self::assertStringContainsString('MERGIT_TARGET_DIR est absente', $display);
        self::assertStringContainsString('2 point(s) bloquant(s)', $display);
    }

    public function testPackExclusionsMustBeIgnored(): void
    {
        $tester = $this->check($this->source, new MergitSettings(exclude: ['src', 'var/log']));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Non ignoré par le .gitignore, donc livré : src/.', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    // -------------------------------------------------------------------------

    private function check(string $projectDir, MergitSettings $settings = new MergitSettings()): CommandTester
    {
        $git     = new GitRunner();
        $command = new GitCheckCommand(
            $git,
            new MergitContext($projectDir),
            new DeliveryBuilder($git, new SnapshotWriter($git)),
            new ProdMerger($git),
            new DependencyStore($git),
            new ProdConsole($git),
            new IgnoreChecker($git),
            $settings,
        );

        return $this->runCommand($command);
    }

    /** Livre B sur main du relais, comme une fusion confirmée. */
    private function deliverAndPromote(): void
    {
        $git     = new GitRunner();
        $builder = new DeliveryBuilder($git, new SnapshotWriter($git));
        $builder->prepareRelay($this->relay);
        $builder->promote($this->source, 'demo', $builder->build($this->source, $builder->fetchRelayTip($this->source, 'demo', $this->relay), null));
    }
}
