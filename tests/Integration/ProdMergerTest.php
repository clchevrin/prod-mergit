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

use Clchevrin\ProdMergit\Exception\DeploymentException;
use Clchevrin\ProdMergit\Model\ConflictSide;
use Clchevrin\ProdMergit\Model\Delivery;
use Clchevrin\ProdMergit\Model\Resolution;
use Clchevrin\ProdMergit\Service\DeliveryBuilder;
use Clchevrin\ProdMergit\Service\ConflictInspector;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\ProdMerger;
use Clchevrin\ProdMergit\Service\SnapshotWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Côté prod : installation, Baseline et Delta prod, fusion, suppressions refusées, arbitrages, commit et abandon.
 */
#[CoversClass(ProdMerger::class)]
final class ProdMergerTest extends GitWorkspaceTestCase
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
        $this->writeFile($this->source, 'src/App.php', "v1\n");
        $this->writeFile($this->source, 'src/FactureController.php', self::facture());
        $this->commitAll($this->source, 'v1 en dév');
    }

    public function testTheDeploymentMessageCarriesTheSubjectThenTheTrailers(): void
    {
        $message = ProdMerger::deploymentMessage('  correctif facture ', 'abc123', 'def456');

        self::assertMatchesRegularExpression("/^Déploiement \\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2} — correctif facture\n\nSource-HEAD: def456\nLivraison: abc123\n$/u", $message);
        self::assertStringNotContainsString('Source-HEAD', ProdMerger::deploymentMessage(null, 'abc123', null), 'Archive sans historique : pas de Source-HEAD.');
    }

    // -------------------------------------------------------------------------
    //  Préparation de la prod
    // -------------------------------------------------------------------------

    public function testInstallCreatesTheFolderThenClonesTheRelay(): void
    {
        $delivery = $this->deliver();
        $prod     = $this->workspace . '/inetpub/nouvelle-appli';

        $files = $this->merger()->install($prod, 'demo', $this->relay);

        self::assertSame(2, $files);
        self::assertSame($delivery->sha, $this->gitOutput(['rev-parse', 'HEAD'], $prod));
        self::assertSame('refs/heads/main', $this->gitOutput(['symbolic-ref', 'HEAD'], $prod));
        self::assertSame($this->relay, $this->gitOutput(['remote', 'get-url', 'demo'], $prod));
        self::assertTrue($this->merger()->isProd($prod), 'Une prod installée est marquée : les commandes la reconnaissent sans MERGIT_TARGET_DIR.');
        self::assertSame('', $this->gitOutput(['status', '--porcelain'], $prod), 'La marque vit dans la configuration locale, pas dans les fichiers.');
    }

    public function testOnlyAProdTouchedByMergitIsMarked(): void
    {
        // Dépôt de dév, puis prod en service photographiée par la Baseline.
        $dev = $this->workspace . '/dev';
        $this->initRepository($dev);
        $this->writeFile($this->prod, 'src/App.php', "v0 prod\n");

        self::assertFalse($this->merger()->isProd($dev));
        self::assertFalse($this->merger()->isProd($this->workspace . '/absent'));

        $this->merger()->recordBaseline($this->prod, 'demo', $this->relay);

        self::assertTrue($this->merger()->isProd($this->prod));
    }

    public function testAProdOfAnotherAccountIsNotTakenForAnyFolder(): void
    {
        $this->initRepository($this->prod);
        $this->markAsProd($this->prod);
        $this->workFromAnotherAccount();

        $this->expectException(DeploymentException::class);
        $this->expectExceptionMessage('appartient à un autre compte');
        $this->merger()->isProd($this->prod);
    }

    public function testInstallAlsoFillsAnEmptyFolder(): void
    {
        $this->deliver();
        $this->filesystem->mkdir($this->prod);

        self::assertSame(2, $this->merger()->install($this->prod, 'demo', $this->relay));
        self::assertFileExists($this->prod . '/src/App.php');
    }

    public function testRecordBaselinePhotographsTheProdWithoutTouchingIt(): void
    {
        // Prod en service sans dépôt : son .gitignore écarte déjà le cache, qui ne doit pas entrer dans la photo.
        $this->writeFile($this->prod, '.gitignore', "/var/\n");
        $this->writeFile($this->prod, 'src/App.php', "v0 prod\n");
        $this->writeFile($this->prod, 'var/cache/prod/container.php', 'cache');

        $sha = $this->merger()->recordBaseline($this->prod, 'demo', $this->relay);

        self::assertSame('Baseline prod', $this->gitOutput(['log', '-1', '--format=%s', $sha], $this->prod));
        self::assertSame(['.gitignore', 'src/App.php'], $this->files('HEAD', $this->prod));
        self::assertSame("v0 prod\n", file_get_contents($this->prod . '/src/App.php'));
        self::assertSame($this->relay, $this->gitOutput(['remote', 'get-url', 'demo'], $this->prod));
        self::assertSame('', $this->gitOutput(['status', '--porcelain'], $this->prod));
    }

    public function testRecordLocalChangesCommitsWhatWasChangedOnTheServer(): void
    {
        $this->deliver();
        $this->installProd();
        $merger = $this->merger();

        $clean = $merger->recordLocalChanges($this->prod);
        self::assertNull($clean, 'Prod propre : rien à commiter.');

        // Correctif fait à chaud, et un document déposé par un agent.
        $this->writeFile($this->prod, 'src/App.php', "corrigé à chaud\n");
        $this->writeFile($this->prod, 'public/documents/arrete-2026-118.pdf', 'pdf');

        $sha = $merger->recordLocalChanges($this->prod);

        self::assertNotNull($sha);
        self::assertStringStartsWith('Delta prod ', $this->gitOutput(['log', '-1', '--format=%s', $sha], $this->prod));
        self::assertSame("public/documents/arrete-2026-118.pdf\nsrc/App.php", $this->gitOutput(['diff-tree', '-r', '--name-only', '--no-commit-id', $sha], $this->prod));
        self::assertSame('', $this->gitOutput(['status', '--porcelain'], $this->prod));
    }

    public function testAFileWhoseLineEndingsAloneDifferIsNotAServerChange(): void
    {
        // Prod Windows (autocrlf) : git a extrait le fichier en « \r\n », cache:clear le réécrit en « \n ».
        $this->deliver();
        $this->installProd();
        $this->git(['config', 'core.autocrlf', 'true'], $this->prod);
        $this->filesystem->remove($this->prod . '/src/App.php');
        $this->git(['checkout', '--', 'src/App.php'], $this->prod);
        self::assertSame("v1\r\n", file_get_contents($this->prod . '/src/App.php'));
        $this->writeFile($this->prod, 'src/App.php', "v1\n");
        self::assertSame('M src/App.php', $this->gitOutput(['status', '--porcelain'], $this->prod), 'git status, lui, le croit modifié.');
        $merger = $this->merger();

        self::assertFalse($merger->hasLocalChanges($this->prod));
        self::assertNull($merger->recordLocalChanges($this->prod), 'Rien à commiter : pas de « Delta prod », et pas d’échec.');

        // La livraison suivante modifie ce même fichier : la fusion ne doit pas le croire modifié sur le serveur.
        $this->writeFile($this->source, 'src/App.php', "v2\n");
        $this->commitAll($this->source, 'v2 en dév');
        $merger->merge($this->prod, 'demo', $this->deliver()->sha, false, 'Déploiement');
        $merger->finalize($this->prod);
        self::assertSame("v2\n", self::text($this->prod . '/src/App.php'));
    }

    public function testLocalChangesCountUntrackedFilesOnlyWhenAsked(): void
    {
        $this->deliver();
        $this->installProd();
        $merger = $this->merger();
        $this->filesystem->mkdir($this->prod . '/public/vide');
        self::assertFalse($merger->hasLocalChanges($this->prod), 'Un dossier vide n’est rien pour git.');

        $this->writeFile($this->prod, 'public/documents/arrete.pdf', 'pdf');
        self::assertTrue($merger->hasLocalChanges($this->prod));
        self::assertFalse($merger->hasLocalChanges($this->prod, untracked: false));

        $this->writeFile($this->prod, 'src/App.php', "corrigé à chaud\n");
        self::assertTrue($merger->hasLocalChanges($this->prod, untracked: false));
    }

    // -------------------------------------------------------------------------
    //  Fusion
    // -------------------------------------------------------------------------

    public function testMergeLeavesTheDeploymentMessageForTheAudit(): void
    {
        // Ligne 3 corrigée en prod et modifiée en dév : la fusion s'arrête sur un conflit.
        $this->deliver();
        $this->installProd();
        $this->writeFile($this->prod, 'src/FactureController.php', str_replace("ligne 3\n", "ligne 3 prod\n", self::facture()));
        $this->commitAll($this->prod, 'Correctif prod');
        $this->writeFile($this->source, 'src/FactureController.php', str_replace("ligne 3\n", "ligne 3 dév\n", self::facture()));
        $this->commitAll($this->source, 'v2 en dév');
        $delivery = $this->deliver();
        $message  = ProdMerger::deploymentMessage('correctif facture', $delivery->sha, $delivery->sourceHead);
        $merger   = $this->merger();

        $merger->merge($this->prod, 'demo', $delivery->sha, false, $message);

        self::assertTrue($merger->mergeInProgress($this->prod));
        self::assertSame($message, file_get_contents($this->prod . '/.git/MERGE_MSG'));

        // Arbitrage à la main, puis commit : c'est ce message qui doit être repris.
        file_put_contents($this->prod . '/src/FactureController.php', str_replace("ligne 3\n", "ligne 3 arbitrée\n", self::facture()));
        $sha = $merger->finalize($this->prod, ['src/FactureController.php']);

        self::assertMatchesRegularExpression('/^Déploiement .+ — correctif facture$/u', $this->gitOutput(['log', '-1', '--format=%s', $sha], $this->prod));
        self::assertSame($delivery->sha, $this->gitOutput(['show', '--no-patch', '--format=%(trailers:key=Livraison,valueonly)', $sha], $this->prod));
        self::assertSame($delivery->sha, $this->gitOutput(['rev-parse', "{$sha}^2"], $this->prod));
    }

    public function testMergeExplainsWhyItCouldNotEvenStart(): void
    {
        // Prod dont le .git a été recréé : aucun ancêtre commun, et la fusion n'y a pas été autorisée.
        $delivery = $this->deliver();
        $this->initRepository($this->prod);
        $this->writeFile($this->prod, 'index.php', "prod\n");
        $this->commitAll($this->prod, 'Historique indépendant');
        $this->git(['remote', 'add', 'demo', $this->relay], $this->prod);

        $this->expectException(DeploymentException::class);
        $this->expectExceptionMessage('Fusion impossible dans la prod.');

        $this->merger()->merge($this->prod, 'demo', $delivery->sha, false, 'Déploiement');
    }

    public function testRefusedDeletionsAreRestoredWithTheirExactNamesButRenamesAreNot(): void
    {
        // Noms piégeux : crochets (un motif pour git sans --literal-pathspecs), accents et espaces.
        $this->writeFile($this->source, 'docs/rapport[1].pdf', 'pdf 1');
        $this->writeFile($this->source, 'docs/rapport1.pdf', 'autre pdf');
        $this->writeFile($this->source, 'templates/pdf/Récap été.html.twig', "gabarit\n");
        $this->writeFile($this->source, 'src/Ancien.php', str_repeat("contenu stable\n", 20));
        $this->commitAll($this->source, 'v1 complète');
        $this->deliver();
        $this->installProd();
        $this->filesystem->remove([$this->source . '/docs/rapport[1].pdf', $this->source . '/templates/pdf/Récap été.html.twig']);
        $this->filesystem->rename($this->source . '/src/Ancien.php', $this->source . '/src/Nouveau.php');
        $this->commitAll($this->source, 'v2 en dév');
        $delivery = $this->deliver();
        $merger   = $this->merger();
        $merger->merge($this->prod, 'demo', $delivery->sha, false, 'Déploiement');

        $kept = $merger->keepDeletedFiles($this->prod);
        $merger->finalize($this->prod);

        self::assertSame(['docs/rapport[1].pdf', 'templates/pdf/Récap été.html.twig'], $kept);
        self::assertSame(
            ['docs/rapport1.pdf', 'docs/rapport[1].pdf', 'src/App.php', 'src/FactureController.php', 'src/Nouveau.php', 'templates/pdf/Récap été.html.twig'],
            $this->files('HEAD', $this->prod),
        );
        self::assertFileDoesNotExist($this->prod . '/src/Ancien.php', "Un renommage n'est pas une suppression.");
    }

    // -------------------------------------------------------------------------
    //  Arbitrages, commit, abandon
    // -------------------------------------------------------------------------

    /** @return iterable<string, array{ConflictSide|null, Resolution, string|null}> Côté supprimé (null : binaire), choix, contenu attendu (null : absent). */
    public static function settlements(): iterable
    {
        yield 'supprimé en dév, garder la prod' => [ConflictSide::Dev, Resolution::KeepProd, "corrigé en prod\n"];
        yield 'supprimé en dév, suivre la dév' => [ConflictSide::Dev, Resolution::TakeDev, null];
        yield 'supprimé en prod, suivre la prod' => [ConflictSide::Prod, Resolution::KeepProd, null];
        yield 'supprimé en prod, reprendre la dév' => [ConflictSide::Prod, Resolution::TakeDev, "modifié en dév\n"];
        yield 'binaire, garder la prod' => [null, Resolution::KeepProd, "\x89PNG\x00prod"];
        yield 'binaire, prendre la dév' => [null, Resolution::TakeDev, "\x89PNG\x00dev"];
    }

    #[DataProvider('settlements')]
    public function testSettleAppliesTheChosenSide(?ConflictSide $deletedIn, Resolution $choice, ?string $expected): void
    {
        $file = null === $deletedIn ? 'public/logo.png' : 'src/Export.php';
        $base = null === $deletedIn ? "\x89PNG\x00base" : "base\n";
        $prod = match ($deletedIn) { ConflictSide::Dev => "corrigé en prod\n", ConflictSide::Prod => null, null => "\x89PNG\x00prod" };
        $dev  = match ($deletedIn) { ConflictSide::Dev => null, ConflictSide::Prod => "modifié en dév\n", null => "\x89PNG\x00dev" };
        $dir    = $this->conflictingMerge([$file => $base], [$file => $prod], [$file => $dev]);
        $merger = $this->merger();

        $merger->settle($dir, $file, $choice, $deletedIn);
        $merger->finalize($dir);

        if (null === $expected) {
            self::assertFileDoesNotExist("{$dir}/{$file}");
            self::assertNotContains($file, $this->files('HEAD', $dir));
        } else {
            self::assertSame($expected, self::text("{$dir}/{$file}"));
            self::assertSame($expected, $this->git(['show', "HEAD:{$file}"], $dir)->getOutput());
        }
    }

    public function testLaterChangesNothing(): void
    {
        $dir = $this->conflictingMerge(['src/Export.php' => "base\n"], ['src/Export.php' => "corrigé en prod\n"], ['src/Export.php' => null]);

        $this->merger()->settle($dir, 'src/Export.php', Resolution::Later, ConflictSide::Dev);

        self::assertStringContainsString('src/Export.php', $this->gitOutput(['diff', '--name-only', '--diff-filter=U'], $dir));
    }

    public function testFinalizeLeavesAFileDroppedDuringTheArbitrationOutOfTheCommit(): void
    {
        $dir = $this->conflictingMerge(['partage.txt' => "commun\n"], ['partage.txt' => "prod\n"], ['partage.txt' => "dév\n"]);
        file_put_contents("{$dir}/partage.txt", "arbitré\n");
        $this->writeFile($dir, 'public/documents/arrete-2026-118.pdf', 'pdf déposé pendant l’arbitrage');
        $merger = $this->merger();

        $merger->finalize($dir, ['partage.txt']);

        self::assertFalse($merger->mergeInProgress($dir));
        self::assertSame("arbitré\n", $this->git(['show', 'HEAD:partage.txt'], $dir)->getOutput());
        self::assertSame('?? public/', $this->gitOutput(['status', '--porcelain'], $dir), 'Le PDF partira au prochain Delta prod, pas avec ce déploiement.');
    }

    public function testAChosenNameCanStillBeAbandoned(): void
    {
        // Image renommée et remplacée des deux côtés : sous le nom choisi, il reste à choisir la version, ou à tout abandonner.
        $prod = $this->conflictingMerge(
            ['logo.png' => "\x89PNG\x00" . str_repeat('base', 50)],
            ['logo.png' => null, 'marque.png' => "\x89PNG\x00" . str_repeat('base', 50) . 'prod'],
            ['logo.png' => null, 'enseigne.png' => "\x89PNG\x00" . str_repeat('base', 50) . 'dév'],
        );
        $git      = new GitRunner();
        $merger   = new ProdMerger($git);
        $conflict = (new ConflictInspector($git))->inspect($prod)->renames[0];

        $merger->settleRename($prod, $conflict, Resolution::TakeDev);

        $report = (new ConflictInspector($git))->inspect($prod);
        self::assertSame(['enseigne.png'], $report->binaries);
        self::assertFileDoesNotExist($prod . '/marque.png');

        $merger->abort($prod);

        self::assertSame('marque.png', trim($this->git(['ls-files'], $prod)->getOutput()));
        self::assertStringEndsWith('prod', (string) file_get_contents($prod . '/marque.png'));
        self::assertFileDoesNotExist($prod . '/enseigne.png');
        self::assertSame('', trim($this->git(['status', '--porcelain'], $prod)->getOutput()));
    }

    public function testAbortBringsTheProdBackToItsStateBeforeTheMerge(): void
    {
        $merger = $this->merger();
        self::assertFalse($merger->mergeInProgress($this->prod), 'Prod absente : aucune fusion en cours.');

        $dir = $this->conflictingMerge(['partage.txt' => "commun\n"], ['partage.txt' => "prod\n"], ['partage.txt' => "dév\n"]);
        self::assertTrue($merger->mergeInProgress($dir));

        $merger->abort($dir);

        self::assertFalse($merger->mergeInProgress($dir));
        self::assertSame("prod\n", self::text("{$dir}/partage.txt"));
    }

    // -------------------------------------------------------------------------

    /** @return string Contrôleur de dix lignes, « ligne 1 » à « ligne 10 ». */
    private static function facture(): string { return implode('', array_map(static fn (int $n): string => "ligne {$n}\n", range(1, 10))); }

    /** Contenu d'un fichier, fins de ligne ramenées à « \n » (git peut les convertir à l'extraction sous Windows). */
    private static function text(string $path): string { return str_replace("\r\n", "\n", (string) file_get_contents($path)); }

    private function merger(): ProdMerger { return new ProdMerger(new GitRunner()); }

    /** Construit la livraison de B et la place sur main du relais, comme une fusion confirmée. */
    private function deliver(): Delivery
    {
        $git     = new GitRunner();
        $builder = new DeliveryBuilder($git, new SnapshotWriter($git));
        $builder->prepareRelay($this->relay);
        $delivery = $builder->build($this->source, $builder->fetchRelayTip($this->source, 'demo', $this->relay), null);
        $builder->promote($this->source, 'demo', $delivery);

        return $delivery;
    }

    /** Installe la prod par clone du relais, avec une identité locale pour les commits faits par les tests. */
    private function installProd(): void
    {
        $this->merger()->install($this->prod, 'demo', $this->relay);
        $this->git(['config', 'user.name', 'prod-mergit tests'], $this->prod);
        $this->git(['config', 'user.email', 'tests@example.invalid'], $this->prod);
    }

    /** @param list<string> $args */
    private function gitOutput(array $args, string $dir): string { return trim($this->git($args, $dir)->getOutput()); }

    /** @return list<string> Fichiers d'un commit, chemins bruts. */
    private function files(string $commit, string $dir): array
    {
        $output = $this->git(['ls-tree', '-r', '-z', '--name-only', $commit], $dir)->getOutput();

        return array_values(array_filter(explode("\0", $output), static fn (string $path): bool => '' !== $path));
    }
}
