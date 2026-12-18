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

use Clchevrin\ProdMergit\Model\IgnoreGap;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\ProdIgnore;
use Clchevrin\ProdMergit\Service\SnapshotWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Fichiers que le .gitignore de la prod protège, face à une livraison qui les apporterait.
 */
#[CoversClass(ProdIgnore::class)]
#[CoversClass(IgnoreGap::class)]
final class ProdIgnoreTest extends GitWorkspaceTestCase
{
    private string $source;
    private string $prod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = $this->workspace . '/b';
        $this->prod   = $this->workspace . '/prod';
        $this->initRepository($this->source);
        $this->filesystem->mkdir($this->prod);
    }

    /** @return iterable<string, array{string|null, string, list<string>, list<string>, list<string>}> .gitignore de la prod et de la dév, fichiers de la dév aussi en prod, lignes absentes et fichiers en danger attendus. */
    public static function gaps(): iterable
    {
        yield 'ligne retirée, fichier des deux côtés'     => ["/var/\n/.env.local\n", "/var/\n", ['.env.local', 'src/App.php'], ['/.env.local'], ['.env.local']];
        yield 'dossier entier, noms accentués'            => ["/config/local/\n", '', ['config/local/Clé été [1].yaml', 'config/local/b.yaml'], ['/config/local/'], ['config/local/Clé été [1].yaml', 'config/local/b.yaml']];
        yield 'exception ajoutée, aucune ligne retirée'   => ["/files/*\n", "/files/*\n!/files/plan.pdf\n", ['files/plan.pdf', 'files/autre.pdf'], [], ['files/plan.pdf']];
        yield 'mêmes lignes, fichier ajouté de force'     => ["/files/\n", "/files/\n", ['files/plan.pdf'], [], []];
        yield 'ordre, commentaires et fins de ligne'      => ["# caches\r\n/var/\r\n/.env.local\r\n", "/.env.local\n\n/var/\n", ['.env.local'], [], []];
        yield 'ligne retirée, rien en danger'             => ["/files/\n/var/\n", "/var/\n", ['src/App.php'], ['/files/'], []];
        yield 'prod sans .gitignore'                      => [null, '', ['.env.local'], [], []];
    }

    /**
     * @param list<string> $files
     * @param list<string> $missing
     * @param list<string> $endangered
     */
    #[DataProvider('gaps')]
    public function testTheGitignoreOfTheProdDecides(?string $prod, string $dev, array $files, array $missing, array $endangered): void
    {
        if (null !== $prod) {
            $this->writeFile($this->prod, '.gitignore', $prod);
        }
        $this->writeFile($this->source, '.gitignore', $dev);
        $this->writeFile($this->source, 'config/local/seulement-en-dev.yaml', "dév\n");
        foreach ($files as $file) {
            $this->writeFile($this->prod, $file, "prod\n");
            $this->writeFile($this->source, $file, "dév\n");
        }
        // Ajoutés de force : un fichier que la dév ignore entre quand même dans la livraison.
        $this->git(['add', '--force', '--', ...$files], $this->source);

        $gap = $this->review();

        self::assertSame($missing, $gap->missing);
        self::assertEqualsCanonicalizing($endangered, $gap->files());
        self::assertSame([], $gap->kept);
        self::assertFileDoesNotExist($this->prod . '/.git', 'Rien n’est écrit en prod.');
    }

    public function testTheLinesKeptProtectTheirFilesUntilTheyAreRemoved(): void
    {
        // Prod déjà versionnée ; la livraison apporte deux fichiers qu'elle ignorait, et une exception contraire.
        $this->initRepository($this->prod);
        $this->commitChanges($this->prod, ['.gitignore' => "/.env.local\n/config/local/\n"], 'Baseline prod');
        foreach ([$this->prod, $this->source] as $dir) {
            $this->writeFile($dir, '.env.local', "{$dir}\n");
            $this->writeFile($dir, 'config/local/ldap.yaml', "{$dir}\n");
        }
        $this->writeFile($this->source, '.gitignore', "!/config/local/ldap.yaml\n");
        $gap = $this->review();
        self::assertSame(['/.env.local', '/config/local/'], $gap->lines());

        // Notées en deux fois, comme après deux livraisons.
        $delivery = $this->deliver();
        array_map(fn (string $line) => $this->ignore()->keep($this->prod, $delivery, [$line]), $gap->lines());
        $this->writeFile($this->prod, '.gitignore', "!/config/local/ldap.yaml\n");

        $next = $this->review();
        self::assertSame([], $next->files());
        self::assertEqualsCanonicalizing(['.env.local', 'config/local/ldap.yaml'], $next->kept, 'Retenues, elles l’emportent même sur une exception de la livraison.');
        self::assertFalse($this->git(['check-ignore', '--quiet', 'src/App.php'], $this->prod)->isSuccessful());
        self::assertTrue($this->git(['check-ignore', '--quiet', '.env.local'], $this->prod)->isSuccessful(), 'Un « Delta prod » ne le commitera pas.');

        // Fichier effacé du serveur : il n'y a plus rien à garder, la livraison l'apporte.
        $this->filesystem->remove($this->prod . '/.env.local');
        self::assertSame(['config/local/ldap.yaml'], $this->review()->kept);
    }

    public function testAFileAlreadyDeliveredIsLeftToTheMerge(): void
    {
        // Versionné des deux côtés depuis la première livraison, même si la prod s'est mise depuis à l'ignorer.
        $this->initRepository($this->prod);
        $this->writeFile($this->source, 'config/app.yaml', "v1\n");
        $delivery = $this->deliver();
        $this->git(['merge', '--quiet', '--allow-unrelated-histories', '-m', "Déploiement\n\nLivraison: {$delivery}", $delivery], $this->prod);
        $this->git(['commit', '--quiet', '--allow-empty', '-m', "Déploiement\n\nLivraison: {$delivery}"], $this->prod);
        $this->writeFile($this->prod, '.gitignore', "/config/\n");
        $this->writeFile($this->prod, 'config/ldap.yaml', "prod\n");
        $this->writeFile($this->source, 'config/app.yaml', "v2\n");
        $this->writeFile($this->source, 'config/ldap.yaml', "dév\n");

        self::assertSame(['config/ldap.yaml'], $this->review()->files());

        // Relais refait : ce que la prod a déjà reçu n'est plus connu, tout fichier protégé est signalé.
        $this->git(['commit', '--quiet', '--allow-empty', '-m', "Déploiement\n\nLivraison: " . str_repeat('a', 40)], $this->prod);
        self::assertSame(['config/app.yaml', 'config/ldap.yaml'], $this->review()->files());
    }

    public function testAGitignoreErasedOnTheServerStillProtects(): void
    {
        $this->initRepository($this->prod);
        $this->writeFile($this->source, '.gitignore', "/.env.local\n");
        $this->writeFile($this->prod, '.env.local', "prod\n");
        $this->ignore()->adopt($this->prod, $this->deliver());
        $this->writeFile($this->source, '.gitignore', "/var/\n");
        $this->writeFile($this->source, '.env.local', "dév\n");

        self::assertSame(['.env.local'], $this->review()->files());

        // Présent, il l'emporte, comme pour git.
        $this->writeFile($this->prod, '.gitignore', "!/.env.local\n");
        self::assertSame([], $this->review()->files());
    }

    // -------------------------------------------------------------------------

    private function ignore(): ProdIgnore { return new ProdIgnore(new GitRunner()); }

    private function review(): IgnoreGap { return $this->ignore()->review($this->prod, $this->source, (new SnapshotWriter(new GitRunner()))->tree($this->source)); }

    /** @return string Contenu de B commité, et connu de la prod, comme après l'envoi sur le relais. */
    private function deliver(): string
    {
        $this->git(['add', '--all'], $this->source);
        $this->git(['commit', '--quiet', '-m', 'Livraison'], $this->source);
        $this->git(['fetch', '--quiet', $this->source, 'HEAD'], $this->prod);

        return trim($this->git(['rev-parse', 'HEAD'], $this->source)->getOutput());
    }
}
