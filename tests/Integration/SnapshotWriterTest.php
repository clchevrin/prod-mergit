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

use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\SnapshotWriter;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Photographie d'un dossier dans un commit, sans déplacer HEAD ni toucher à l'index.
 */
#[CoversClass(SnapshotWriter::class)]
final class SnapshotWriterTest extends GitWorkspaceTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = $this->workspace . '/b';
        $this->initRepository($this->dir);
        $this->writeFile($this->dir, '.gitignore', "vendor/\n");
        $this->writeFile($this->dir, 'src/App.php', "v1\n");
        $this->commitAll($this->dir, 'v1 en dév');
    }

    public function testTheTreeHoldsTheFolderAsItIsWithTheGitignoreRespected(): void
    {
        // Cas concret : archive où un fichier a été ajouté après le dernier commit de dév, vendor/ présent.
        $this->writeFile($this->dir, 'src/Ajout.php', "ajouté après le commit\n");
        $this->writeFile($this->dir, 'vendor/lib.php', "dépendance\n");

        $tree = $this->writer()->tree($this->dir);

        self::assertSame(['.gitignore', 'src/Ajout.php', 'src/App.php'], $this->filesOf($tree));
    }

    public function testAFileTrackedDespiteTheGitignoreStaysInTheTree(): void
    {
        // Cas concret : public/uploads/ est ignoré, mais son web.config (qui y interdit l'exécution de scripts
        // sous IIS) a été ajouté de force en dév. Une livraison qui l'oublierait le retirerait de la prod.
        $this->writeFile($this->dir, '.gitignore', "vendor/\n/public/uploads/\n");
        $this->writeFile($this->dir, 'public/uploads/web.config', "<configuration/>\n");
        $this->git(['add', '-f', 'public/uploads/web.config'], $this->dir);
        $this->commitAll($this->dir, 'web.config des uploads');
        $this->writeFile($this->dir, 'public/uploads/photo.jpg', 'jpg');

        $files = $this->filesOf($this->writer()->tree($this->dir));

        self::assertContains('public/uploads/web.config', $files);
        self::assertNotContains('public/uploads/photo.jpg', $files);
    }

    public function testNeitherHeadNorTheIndexMove(): void
    {
        // Un dry-run puis un merge doivent voir la même archive : ni HEAD ni l'index de B ne bougent.
        $this->writeFile($this->dir, 'src/Ajout.php', "non commité\n");
        $head   = $this->head();
        $index  = md5_file($this->dir . '/.git/index');
        $writer = $this->writer();

        $writer->commit($this->dir, $writer->tree($this->dir), $head, 'Livraison');

        self::assertSame($head, $this->head());
        self::assertSame($index, md5_file($this->dir . '/.git/index'));
        self::assertStringContainsString('?? src/Ajout.php', $this->git(['status', '--porcelain'], $this->dir)->getOutput());
    }

    public function testTheCommitCarriesItsParentSubjectAndTrailers(): void
    {
        $parent = $this->head();
        $writer = $this->writer();

        $sha = $writer->commit($this->dir, $writer->tree($this->dir), $parent, 'Livraison 2026-11-30 16:20 — correctif', ['Source-HEAD' => $parent]);

        self::assertSame($parent, $this->gitOutput(['rev-parse', "{$sha}^"]));
        self::assertSame('Livraison 2026-11-30 16:20 — correctif', $this->gitOutput(['log', '-1', '--format=%s', $sha]));
        self::assertSame($parent, $this->gitOutput(['show', '--no-patch', '--format=%(trailers:key=Source-HEAD,valueonly)', $sha]));
    }

    public function testItAlsoWorksInARepositoryWithoutAnyCommit(): void
    {
        // Cas concret : prod dont le .git vient d'être créé par un dry-run, sans aucun commit.
        $dir = $this->workspace . '/prod';
        (new GitRunner())->initRepository($dir);
        $this->writeFile($dir, 'index.php', "prod\n");
        $writer = $this->writer();

        $sha = $writer->commit($dir, $writer->tree($dir), null, 'Simulation');

        self::assertSame(['index.php'], $this->filesOf($sha, $dir));
        self::assertSame($sha, trim($this->git(['rev-list', '--parents', '-1', $sha], $dir)->getOutput()), 'Commit racine : aucun parent.');
        self::assertFalse($this->git(['rev-parse', '--verify', '--quiet', 'HEAD'], $dir)->isSuccessful(), 'HEAD doit rester sans commit.');
    }

    // -------------------------------------------------------------------------

    private function writer(): SnapshotWriter { return new SnapshotWriter(new GitRunner()); }

    private function head(): string { return $this->gitOutput(['rev-parse', 'HEAD']); }

    /** @param list<string> $args */
    private function gitOutput(array $args): string { return trim($this->git($args, $this->dir)->getOutput()); }

    /** @return list<string> Fichiers d'un arbre ou d'un commit, chemins bruts. */
    private function filesOf(string $treeish, ?string $dir = null): array
    {
        $output = $this->git(['ls-tree', '-r', '-z', '--name-only', $treeish], $dir ?? $this->dir)->getOutput();

        return array_values(array_filter(explode("\0", $output), static fn (string $path): bool => '' !== $path));
    }
}
