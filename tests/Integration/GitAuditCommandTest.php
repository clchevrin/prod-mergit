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
use Clchevrin\ProdMergit\Service\ConflictInspector;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\ProdConsole;
use Clchevrin\ProdMergit\Service\ProdMerger;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Reprise après conflit : liste de ce qui reste, questions pour les conflits sans marqueur, commit de déploiement.
 *
 * Les conflits sont fabriqués directement avec git : l'audit ne dépend ainsi d'aucune autre commande.
 */
#[CoversClass(GitAuditCommand::class)]
final class GitAuditCommandTest extends GitWorkspaceTestCase
{
    public function testItFailsOutsideOfAGitRepository(): void
    {
        $dir = $this->workspace . '/pas-un-depot';
        $this->filesystem->mkdir($dir);

        self::assertSame(Command::FAILURE, $this->audit($dir)->getStatusCode());
    }

    public function testItReportsNothingToDoWhenNoMergeIsInProgress(): void
    {
        $dir = $this->workspace . '/prod';
        $this->initRepository($dir);
        $this->writeFile($dir, 'a.txt', 'contenu');
        $this->commitAll($dir, 'Baseline');
        $this->markAsProd($dir);

        $tester = $this->audit($dir);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Aucune fusion en cours', $tester->getDisplay());
    }

    public function testWithoutTargetItOnlyRunsInAProdDeployedByMergit(): void
    {
        // Poste de dév, ou dossier décompressé dont le .env.local n'a pas été renseigné.
        $dir = $this->workspace . '/appli';
        $this->initRepository($dir);
        $this->commitChanges($dir, ['a.txt' => "contenu\n"], 'Dév');

        $tester = $this->audit($dir);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("n'est pas une prod déployée par mergit", (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function testItLocatesTheMarkersThenFinalisesWithThePreparedMessage(): void
    {
        $prod = $this->conflictingMerge(['partage.txt' => "version commune\n"], ['partage.txt' => "version prod\n"], ['partage.txt' => "version dev\n"]);
        file_put_contents("{$prod}/.git/MERGE_MSG", "Déploiement 2026-12-08 09:10 — correctif\n\nLivraison: abc123\n");

        $first = $this->audit($prod);

        self::assertSame(Command::SUCCESS, $first->getStatusCode(), $first->getDisplay());
        self::assertStringContainsString("{$prod}/partage.txt:1 — 1 bloc(s) à arbitrer", $first->getDisplay());
        self::assertTrue($this->inProgress($prod), 'Il reste un marqueur : rien ne doit être commité.');

        // Arbitrage à la main ; pendant ce temps, un agent dépose un document en prod.
        file_put_contents("{$prod}/partage.txt", "version arbitrée\n");
        $this->writeFile($prod, 'public/documents/arrete-2026-118.pdf', 'pdf');

        $final = $this->audit($prod);

        self::assertSame(Command::SUCCESS, $final->getStatusCode(), $final->getDisplay());
        self::assertStringContainsString('Fusion bouclée', $final->getDisplay());
        self::assertFalse($this->inProgress($prod));
        self::assertSame('Déploiement 2026-12-08 09:10 — correctif', $this->gitOutput(['log', '-1', '--format=%s'], $prod));
        self::assertSame('abc123', $this->gitOutput(['show', '--no-patch', '--format=%(trailers:key=Livraison,valueonly)', 'HEAD'], $prod));
        self::assertSame('?? public/', $this->gitOutput(['status', '--porcelain'], $prod), 'Le document partira au prochain Delta prod.');
    }

    public function testConflictsWithoutMarkersAreSettledByQuestions(): void
    {
        // Export.php supprimé en dév mais corrigé en prod ; Rapport.php supprimé en prod mais modifié en dév ;
        // logo.png modifié des deux côtés.
        $prod = $this->conflictingMerge(
            ['src/Export.php' => "export\n", 'src/Rapport.php' => "rapport\n", 'public/logo.png' => "\x89PNG\x00base"],
            ['src/Export.php' => "export corrigé en prod\n", 'src/Rapport.php' => null, 'public/logo.png' => "\x89PNG\x00prod"],
            ['src/Export.php' => null, 'src/Rapport.php' => "rapport v2\n", 'public/logo.png' => "\x89PNG\x00dev"],
        );

        // Supprimer Export.php comme en dév, reprendre Rapport.php de la dév, garder le logo de la prod.
        $tester = $this->audit($prod, ['1', '1', '0']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Fusion bouclée', $tester->getDisplay());
        self::assertSame("public/logo.png\nsrc/Rapport.php", $this->gitOutput(['ls-tree', '-r', '--name-only', 'HEAD'], $prod));
        self::assertSame("\x89PNG\x00prod", $this->git(['show', 'HEAD:public/logo.png'], $prod)->getOutput());
        self::assertSame("rapport v2\n", $this->git(['show', 'HEAD:src/Rapport.php'], $prod)->getOutput());
    }

    public function testAForgottenClosingMarkerKeepsTheMergeOpen(): void
    {
        $prod = $this->conflictingMerge(['a.php' => "commun\n"], ['a.php' => "prod\n"], ['a.php' => "dév\n"]);
        file_put_contents("{$prod}/a.php", "arbitré\n>>>>>>> livraison\n");

        $tester = $this->audit($prod);

        self::assertStringContainsString("{$prod}/a.php:2 — 1 bloc(s) à arbitrer", $tester->getDisplay());
        self::assertTrue($this->inProgress($prod));
    }

    public function testAFileRenamedDifferentlyOnBothSidesKeepsTheChosenName(): void
    {
        // Même fichier renommé en prod et en dév, avec un changement de chaque côté : git dépose le contenu fusionné sous les deux noms.
        $prod = $this->conflictingMerge(
            ['src/Aide.php' => self::lines([])],
            ['src/Aide.php' => null, 'src/Assistance.php' => self::lines([11 => 'ligne 11 prod'])],
            ['src/Aide.php' => null, 'src/Guide.php' => self::lines([2 => 'ligne 2 dév'])],
        );

        $later = $this->audit($prod, ['']);
        self::assertStringContainsString('src/Aide.php — renommé des deux côtés, src/Assistance.php en prod et src/Guide.php en dév : un nom à choisir', $later->getDisplay());
        self::assertTrue($this->inProgress($prod));

        $tester = $this->audit($prod, ['0']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Fusion bouclée', $tester->getDisplay());
        self::assertSame('src/Assistance.php', $this->gitOutput(['ls-tree', '-r', '--name-only', 'HEAD'], $prod));
        self::assertSame(self::lines([2 => 'ligne 2 dév', 11 => 'ligne 11 prod']), str_replace("\r", '', $this->git(['show', 'HEAD:src/Assistance.php'], $prod)->getOutput()));
        self::assertFileDoesNotExist("{$prod}/src/Guide.php");
    }

    public function testANameAlreadyChosenIsNotAskedAgain(): void
    {
        // Deux fichiers renommés des deux côtés : un nom choisi, l'autre laissé pour plus tard.
        $other = str_replace('ligne', 'rang', self::lines([]));
        $prod  = $this->conflictingMerge(
            ['src/Aide.php' => self::lines([]), 'src/Menu.php' => $other],
            ['src/Aide.php' => null, 'src/Assistance.php' => self::lines([]), 'src/Menu.php' => null, 'src/Barre.php' => $other],
            ['src/Aide.php' => null, 'src/Guide.php' => self::lines([]), 'src/Menu.php' => null, 'src/Volet.php' => $other],
        );
        $this->audit($prod, ['1', '']);

        $tester = $this->audit($prod, ['0']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Fusion bouclée', $tester->getDisplay());
        self::assertSame("src/Barre.php\nsrc/Guide.php", $this->gitOutput(['ls-tree', '-r', '--name-only', 'HEAD'], $prod));
    }

    public function testAChosenNameDoesNotHideTheMarkersOfItsContent(): void
    {
        // Renommé des deux côtés, et la même ligne changée des deux côtés : le nom choisi, il reste un bloc à arbitrer.
        $content = static fn (string $line): string => "un\ndeux\ntrois\n{$line}\ncinq\nsix\nsept\nhuit\n";
        $prod    = $this->conflictingMerge(
            ['src/Aide.php' => $content('quatre')],
            ['src/Aide.php' => null, 'src/Assistance.php' => $content('quatre prod')],
            ['src/Aide.php' => null, 'src/Guide.php' => $content('quatre dév')],
        );

        $named = $this->audit($prod, ['1']);

        self::assertStringContainsString("{$prod}/src/Guide.php:4 — 1 bloc(s) à arbitrer", $named->getDisplay());
        self::assertTrue($this->inProgress($prod), 'Commité tel quel, le fichier partirait en prod avec ses marqueurs.');

        file_put_contents("{$prod}/src/Guide.php", $content('quatre arbitré'));
        $tester = $this->audit($prod);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Fusion bouclée', $tester->getDisplay());
        self::assertSame('src/Guide.php', $this->gitOutput(['ls-tree', '-r', '--name-only', 'HEAD'], $prod));
        self::assertStringContainsString('quatre arbitré', $this->git(['show', 'HEAD:src/Guide.php'], $prod)->getOutput());
    }

    public function testLaterIsTheDefaultAndTheNonInteractiveAnswer(): void
    {
        $prod = $this->conflictingMerge(['src/Export.php' => "export\n"], ['src/Export.php' => "export corrigé en prod\n"], ['src/Export.php' => null]);

        $silent = $this->audit($prod, [], interactive: false);
        $enter  = $this->audit($prod, ['']);

        foreach ([$silent, $enter] as $tester) {
            self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString('1 fichier(s) attendent encore un arbitrage', $tester->getDisplay());
        }
        self::assertTrue($this->inProgress($prod));
        self::assertFileExists("{$prod}/src/Export.php");
    }

    public function testItRunsFromTheUnzippedFolderThroughTargetDir(): void
    {
        $prod = $this->conflictingMerge(['partage.txt' => "commun\n"], ['partage.txt' => "prod\n"], ['partage.txt' => "dév\n"]);
        file_put_contents("{$prod}/partage.txt", "arbitré\n");
        $source = $this->workspace . '/b';
        $this->filesystem->mkdir($source);
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', $prod);

        $tester = $this->audit($source);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFalse($this->inProgress($prod));
    }

    public function testOnceTheMergeIsSettledItOffersTheDependenciesOfTheUnzippedFolder(): void
    {
        // La fusion s'était arrêtée sur un conflit ; la livraison change composer.lock, et B a le vendor/ qui va avec.
        $lock = "{\"packages\": [\"v2\"]}\n";
        $prod = $this->conflictingMerge(
            ['partage.txt' => "commun\n", 'composer.lock' => "{\"packages\": [\"v1\"]}\n"],
            ['partage.txt' => "prod\n"],
            ['partage.txt' => "dév\n", 'composer.lock' => $lock],
        );
        file_put_contents("{$prod}/partage.txt", "arbitré\n");
        $source = $this->workspace . '/b';
        $this->initRepository($source);
        $this->writeFile($source, 'composer.lock', $lock);
        $this->writeFile($source, 'vendor/autoload.php', "<?php // v2\n");
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', $prod);

        $tester = $this->audit($source, ['o']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('vendor/ — absent de la prod → copie indispensable', $tester->getDisplay());
        self::assertSame("<?php // v2\n", file_get_contents("{$prod}/vendor/autoload.php"));
        self::assertStringContainsString('"vendor"', (string) file_get_contents("{$prod}/.mergit/deps/installed.json"));
    }

    // -------------------------------------------------------------------------

    /**
     * Lance mergit:audit depuis le dossier donné.
     *
     * @param list<string> $inputs Réponses aux questions, dans l'ordre.
     */
    private function audit(string $projectDir, array $inputs = [], bool $interactive = true): CommandTester
    {
        $git     = new GitRunner();
        $command = new GitAuditCommand(
            $git,
            new MergitContext($projectDir),
            new ConflictInspector($git),
            new ProdMerger($git),
            new DependencyStore($git),
            new ProdConsole($git),
        );

        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $tester->execute([], ['interactive' => $interactive]);

        return $tester;
    }

    private function inProgress(string $dir): bool { return $this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'], $dir)->isSuccessful(); }

    /** @param array<int, string> $changes Lignes remplacées, parmi douze. */
    private static function lines(array $changes): string { return implode('', array_map(static fn (int $n): string => ($changes[$n] ?? "ligne {$n}") . "\n", range(1, 12))); }

    /** @param list<string> $args */
    private function gitOutput(array $args, string $dir): string { return trim($this->git($args, $dir)->getOutput()); }
}
