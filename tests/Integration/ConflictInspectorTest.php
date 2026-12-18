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

use Clchevrin\ProdMergit\Model\ConflictReport;
use Clchevrin\ProdMergit\Model\ConflictSide;
use Clchevrin\ProdMergit\Model\DeletionConflict;
use Clchevrin\ProdMergit\Model\MarkerConflict;
use Clchevrin\ProdMergit\Model\RenameConflict;
use Clchevrin\ProdMergit\Service\ConflictInspector;
use Clchevrin\ProdMergit\Service\GitRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Classement des conflits d'une vraie fusion git : marqueurs, suppressions, binaires, résolus.
 *
 * Chaque test monte une prod (« main ») et une livraison (« livraison ») issues d'une base
 * commune, puis lance « merge --no-commit » comme le fera mergit:merge.
 */
#[CoversClass(ConflictInspector::class)]
#[CoversClass(ConflictReport::class)]
#[CoversClass(MarkerConflict::class)]
#[CoversClass(DeletionConflict::class)]
#[CoversClass(RenameConflict::class)]
final class ConflictInspectorTest extends GitWorkspaceTestCase
{
    public function testTheReportIsEmptyWhenNoMergeIsInProgress(): void
    {
        $dir = $this->workspace . '/prod';
        $this->initRepository($dir);
        $this->writeFile($dir, 'a.txt', "contenu\n");
        $this->commitAll($dir, 'Baseline');

        $report = $this->inspect($dir);

        self::assertTrue($report->isSettled());
        self::assertSame([], $report->markers);
        self::assertSame([], $report->deletions);
        self::assertSame([], $report->binaries);
        self::assertSame([], $report->resolved);
    }

    public function testItLocatesTheFirstMarkerAndCountsTheBlocks(): void
    {
        // Contrôleur modifié des deux côtés aux lignes 3 et 9 : deux blocs, le premier en ligne 3.
        $base = implode('', array_map(static fn (int $n): string => "ligne {$n}\n", range(1, 10)));
        $dir  = $this->mergeInConflict(
            ['src/FactureController.php' => $base],
            ['src/FactureController.php' => str_replace(["ligne 3\n", "ligne 9\n"], ["ligne 3 prod\n", "ligne 9 prod\n"], $base)],
            ['src/FactureController.php' => str_replace(["ligne 3\n", "ligne 9\n"], ["ligne 3 dév\n", "ligne 9 dév\n"], $base)],
        );

        $report = $this->inspect($dir);

        self::assertCount(1, $report->markers);
        self::assertSame('src/FactureController.php', $report->markers[0]->path);
        self::assertSame(3, $report->markers[0]->line);
        self::assertSame(2, $report->markers[0]->count);
        self::assertSame("{$dir}/src/FactureController.php:3", $report->markers[0]->location());
        self::assertSame(1, $report->pendingCount());
    }

    public function testAFileCleanedOfItsMarkersCountsAsResolved(): void
    {
        $dir = $this->mergeInConflict(['partage.txt' => "base\n"], ['partage.txt' => "prod\n"], ['partage.txt' => "dev\n"]);
        file_put_contents($dir . '/partage.txt', "version arbitrée\n");

        $report = $this->inspect($dir);

        self::assertSame([], $report->markers);
        self::assertSame(['partage.txt'], $report->resolved);
        self::assertTrue($report->isSettled());
    }

    /** @return iterable<string, array{string, int}> Fin du fichier après l'arbitrage, et ligne du marqueur resté. */
    public static function forgottenMarkers(): iterable
    {
        yield 'ouverture'                    => ["<<<<<<< HEAD\nligne 3 arbitrée\n", 3];
        yield 'séparation'                   => ["ligne 3 arbitrée\n=======\n", 4];
        yield 'fermeture, fins de ligne CRLF' => ["ligne 3 arbitrée\r\n>>>>>>> livraison\r\n", 4];
        yield 'version commune (diff3)'      => ["ligne 3 arbitrée\n||||||| 1a2b3c4\n", 4];
    }

    #[DataProvider('forgottenMarkers')]
    public function testASingleForgottenMarkerIsEnough(string $end, int $line): void
    {
        // Les marqueurs s'effacent à la main : un seul oublié, n'importe lequel, casserait le fichier en prod.
        $dir = $this->mergeInConflict(['a.php' => "ligne 1\nligne 2\nligne 3\n"], ['a.php' => "ligne 1\nligne 2\nprod\n"], ['a.php' => "ligne 1\nligne 2\ndév\n"]);
        file_put_contents($dir . '/a.php', "ligne 1\nligne 2\n{$end}");

        $report = $this->inspect($dir);

        self::assertCount(1, $report->markers);
        self::assertSame([$line, 1], [$report->markers[0]->line, $report->markers[0]->count]);
    }

    /** @return iterable<string, array{string|null, string, string}> Début du fichier en version commune, en prod et en dév. */
    public static function quotedMarkers(): iterable
    {
        $sample = "<<<<<<< HEAD\nma version\n=======\nla sienne\n>>>>>>> autre-branche\n";
        yield 'cité depuis toujours'                  => [$sample, $sample, $sample];
        yield 'ajouté en dév'                         => ['', '', $sample];
        yield 'même ajout des deux côtés'             => ['', $sample, $sample];
        yield 'fichier créé des deux côtés'           => [null, $sample, $sample];
    }

    #[DataProvider('quotedMarkers')]
    public function testMarkersQuotedByTheFileItselfAreNotMistakenForAConflict(?string $base, string $prod, string $dev): void
    {
        // Page d'aide qui montre à quoi ressemble un conflit, en début de ligne ; le vrai conflit est à la fin.
        $filler  = "milieu 1\nmilieu 2\nmilieu 3\nmilieu 4\n";
        $changes = [['aide.html' => $prod . $filler . "fin prod\n"], ['aide.html' => $dev . $filler . "fin dév\n"]];
        [$dir, $output] = $this->simulateMerge(null === $base ? ['autre.txt' => "x\n"] : ['aide.html' => $base . $filler . "fin\n"], ...$changes);
        self::assertSame(1, $this->predict($dir, $output)->markers[0]->count ?? 0);
        $this->git(['merge', '--no-commit', '--no-ff', 'livraison'], $dir);
        self::assertSame(1, $this->inspect($dir)->markers[0]->count ?? 0);

        // Git garde des fins de ligne « \n » ; sous Windows, le disque peut avoir les siennes.
        foreach (["\r\n", "\n"] as $eol) {
            file_put_contents($dir . '/aide.html', str_replace("\n", $eol, $dev . $filler . "fin arbitrée\n"));
            $report = $this->inspect($dir);
            self::assertSame(['aide.html'], $report->resolved);
            self::assertTrue($report->isSettled(), 'Sinon l’audit ne pourrait jamais se terminer.');
        }

        // Un vrai marqueur oublié reste vu, même identique à une ligne citée.
        file_put_contents($dir . '/aide.html', $dev . $filler . "=======\nfin arbitrée\n");
        self::assertCount('' === $base && '' !== $prod ? 0 : 1, $this->inspect($dir)->markers);
    }

    public function testAFileRenamedDifferentlyOnBothSidesIsASingleConflict(): void
    {
        $base = implode('', array_map(static fn (int $n): string => "ligne {$n}\n", range(1, 10)));
        $both = [['src/Aide.php' => $base], ['src/Aide.php' => null, 'src/Assistance.php' => $base], ['src/Aide.php' => null, 'src/Guide.php' => $base]];
        [$dir, $output] = $this->simulateMerge(...$both);
        $predicted = $this->predict($dir, $output);
        $this->git(['merge', '--no-commit', '--no-ff', 'livraison'], $dir);
        $report = $this->inspect($dir);

        foreach ([$predicted, $report] as $found) {
            self::assertEquals([new RenameConflict('src/Aide.php', 'src/Assistance.php', 'src/Guide.php')], $found->renames);
            self::assertSame([], [...$found->deletions, ...$found->markers, ...$found->binaries, ...$found->resolved], 'Ni « supprimé en dév », ni « supprimé en prod ».');
            self::assertSame(1, $found->pendingCount());
        }
    }

    public function testAFileDeletedInDevButModifiedInProdIsReportedWithoutAnyMarker(): void
    {
        // Cas concret : dév supprime Export.php pendant qu'un correctif y est fait en prod. Aucun
        // marqueur : l'ancien audit comptait 0 conflit et « add -A » gardait le fichier sans rien dire.
        $dir = $this->mergeInConflict(
            ['src/Export.php' => "export v1\n"],
            ['src/Export.php' => "export v1 + correctif prod\n"],
            ['src/Export.php' => null],
        );

        $report = $this->inspect($dir);

        self::assertSame([], $report->markers);
        self::assertCount(1, $report->deletions);
        self::assertSame('src/Export.php', $report->deletions[0]->path);
        self::assertSame(ConflictSide::Dev, $report->deletions[0]->deletedIn);
        self::assertFalse($report->isSettled());
    }

    public function testAFileDeletedInProdButModifiedInDevIsReported(): void
    {
        $dir = $this->mergeInConflict(
            ['templates/pdf/facture.html.twig' => "gabarit v1\n"],
            ['templates/pdf/facture.html.twig' => null],
            ['templates/pdf/facture.html.twig' => "gabarit v2\n"],
        );

        $report = $this->inspect($dir);

        self::assertCount(1, $report->deletions);
        self::assertSame(ConflictSide::Prod, $report->deletions[0]->deletedIn);
    }

    public function testABinaryModifiedOnBothSidesIsReportedApart(): void
    {
        // Logo remplacé des deux côtés : git ne fusionne rien, laisse la version prod et n'écrit
        // aucun marqueur. Il ne doit surtout pas passer pour un fichier texte déjà résolu.
        $dir = $this->mergeInConflict(
            ['public/logo.png' => "\x89PNG\x00base"],
            ['public/logo.png' => "\x89PNG\x00prod"],
            ['public/logo.png' => "\x89PNG\x00dev"],
        );

        $report = $this->inspect($dir);

        self::assertSame(['public/logo.png'], $report->binaries);
        self::assertSame([], $report->markers);
        self::assertSame([], $report->resolved);
        self::assertFalse($report->isSettled());
    }

    public function testAccentedPathsWithSpacesAreKeptIntact(): void
    {
        // Sans -z, git renverrait « "templates/pdf/R\303\251capitulatif \303\251t\303\251.html.twig" ».
        $path = 'templates/pdf/Récapitulatif été.html.twig';
        $dir  = $this->mergeInConflict([$path => "base\n"], [$path => "prod\n"], [$path => "dev\n"]);

        $report = $this->inspect($dir);

        self::assertCount(1, $report->markers);
        self::assertSame($path, $report->markers[0]->path);
    }

    // -------------------------------------------------------------------------
    //  Simulation (merge-tree) : mêmes conflits, rien d'écrit sur le disque
    // -------------------------------------------------------------------------

    public function testPredictLocatesTheMarkersInTheMergedResult(): void
    {
        $base = implode('', array_map(static fn (int $n): string => "ligne {$n}\n", range(1, 10)));
        [$dir, $output] = $this->simulateMerge(
            ['src/FactureController.php' => $base],
            ['src/FactureController.php' => str_replace(["ligne 3\n", "ligne 9\n"], ["ligne 3 prod\n", "ligne 9 prod\n"], $base)],
            ['src/FactureController.php' => str_replace(["ligne 3\n", "ligne 9\n"], ["ligne 3 dév\n", "ligne 9 dév\n"], $base)],
        );

        $report = $this->predict($dir, $output);

        self::assertCount(1, $report->markers);
        self::assertSame(3, $report->markers[0]->line);
        self::assertSame(2, $report->markers[0]->count);
        self::assertSame("{$dir}/src/FactureController.php:3", $report->markers[0]->location());
        self::assertStringNotContainsString('<<<<<<<', (string) file_get_contents($dir . '/src/FactureController.php'), 'Rien ne doit être écrit sur le disque.');
    }

    public function testPredictReportsDeletionsOnEitherSide(): void
    {
        [$dir, $output] = $this->simulateMerge(
            ['src/Export.php' => "export v1\n", 'templates/pdf/facture.html.twig' => "gabarit v1\n"],
            ['src/Export.php' => "export v1 + correctif prod\n", 'templates/pdf/facture.html.twig' => null],
            ['src/Export.php' => null, 'templates/pdf/facture.html.twig' => "gabarit v2\n"],
        );

        $report = $this->predict($dir, $output);

        self::assertSame([], $report->markers);
        self::assertCount(2, $report->deletions);
        self::assertSame('src/Export.php', $report->deletions[0]->path);
        self::assertSame(ConflictSide::Dev, $report->deletions[0]->deletedIn);
        self::assertSame('templates/pdf/facture.html.twig', $report->deletions[1]->path);
        self::assertSame(ConflictSide::Prod, $report->deletions[1]->deletedIn);
    }

    public function testPredictSetsBinariesApart(): void
    {
        [$dir, $output] = $this->simulateMerge(
            ['public/logo.png' => "\x89PNG\x00base"],
            ['public/logo.png' => "\x89PNG\x00prod"],
            ['public/logo.png' => "\x89PNG\x00dev"],
        );

        $report = $this->predict($dir, $output);

        self::assertSame(['public/logo.png'], $report->binaries);
        self::assertSame([], $report->markers);
    }

    public function testPredictKeepsAccentedPathsWithSpacesIntact(): void
    {
        $path = 'templates/pdf/Récapitulatif été.html.twig';
        [$dir, $output] = $this->simulateMerge([$path => "base\n"], [$path => "prod\n"], [$path => "dev\n"]);

        $report = $this->predict($dir, $output);

        self::assertCount(1, $report->markers);
        self::assertSame($path, $report->markers[0]->path);
    }

    public function testPredictIsEmptyForACleanMerge(): void
    {
        [$dir, $output] = $this->simulateMerge(['a.txt' => "a\n", 'b.txt' => "b\n"], ['a.txt' => "a prod\n"], ['b.txt' => "b dév\n"]);

        $report = $this->predict($dir, $output);

        self::assertTrue($report->isSettled());
        self::assertSame([], $report->markers);
        self::assertSame([], $report->deletions);
        self::assertSame([], $report->binaries);
    }

    // -------------------------------------------------------------------------

    private function inspect(string $dir): ConflictReport { return (new ConflictInspector(new GitRunner()))->inspect($dir); }

    private function predict(string $dir, string $output): ConflictReport { return (new ConflictInspector(new GitRunner()))->predict($dir, $output); }

    /**
     * Monte une prod et une livraison issues d'une base commune, puis lance la fusion sans commit.
     *
     * @param array<string, string>      $base Fichiers de la base commune.
     * @param array<string, string|null> $prod Changements côté prod (null = suppression).
     * @param array<string, string|null> $dev  Changements côté livraison (null = suppression).
     *
     * @return string Dossier de la prod, fusion en cours.
     */
    private function mergeInConflict(array $base, array $prod, array $dev): string
    {
        $dir = $this->branches($base, $prod, $dev);
        $this->git(['merge', '--no-commit', '--no-ff', 'livraison'], $dir);

        return $dir;
    }

    /**
     * Monte la même prod et la même livraison, mais simule la fusion avec merge-tree, comme le dry-run.
     *
     * @param array<string, string>      $base Fichiers de la base commune.
     * @param array<string, string|null> $prod Changements côté prod (null = suppression).
     * @param array<string, string|null> $dev  Changements côté livraison (null = suppression).
     *
     * @return array{string, string} Dossier de la prod (rien n'y est fusionné) et sortie brute de merge-tree.
     */
    private function simulateMerge(array $base, array $prod, array $dev): array
    {
        $dir = $this->branches($base, $prod, $dev);

        return [$dir, $this->git(['merge-tree', '--write-tree', '-z', 'main', 'livraison'], $dir)->getOutput()];
    }

    /**
     * Crée la prod (« main ») et la livraison (« livraison ») depuis une base commune ; « main » reste extraite.
     *
     * @param array<string, string>      $base Fichiers de la base commune.
     * @param array<string, string|null> $prod Changements côté prod (null = suppression).
     * @param array<string, string|null> $dev  Changements côté livraison (null = suppression).
     *
     * @return string Dossier de la prod.
     */
    private function branches(array $base, array $prod, array $dev): string
    {
        $dir = $this->workspace . '/prod';
        $this->initRepository($dir);
        $this->applyChanges($dir, $base, 'Base commune');
        $this->git(['checkout', '-b', 'livraison'], $dir);
        $this->applyChanges($dir, $dev, 'Livraison');
        $this->git(['checkout', 'main'], $dir);
        $this->applyChanges($dir, $prod, 'Correctif prod');

        return $dir;
    }

    /**
     * Écrit ou supprime des fichiers puis commite le tout.
     *
     * @param array<string, string|null> $changes Contenu par chemin relatif (null = suppression).
     */
    private function applyChanges(string $dir, array $changes, string $message): void
    {
        foreach ($changes as $path => $contents) {
            if (null === $contents) {
                $this->filesystem->remove("{$dir}/{$path}");
            } else {
                $this->writeFile($dir, $path, $contents);
            }
        }

        $this->commitAll($dir, $message);
    }
}
