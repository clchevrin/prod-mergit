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

use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Tests\Fixture\ManagesEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Emplacements du déploiement : une erreur ici enverrait la fusion vers le mauvais dossier.
 */
#[CoversClass(MergitContext::class)]
final class MergitContextTest extends TestCase
{
    use ManagesEnvironment;

    private string $workspace;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->workspace  = str_replace('\\', '/', sys_get_temp_dir()) . '/prod-mergit-unit-' . bin2hex(random_bytes(6));
        $this->filesystem->mkdir($this->projectDir());

        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', null);
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', null);
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironmentVariables();
        $this->filesystem->remove($this->workspace);
    }

    // -------------------------------------------------------------------------
    //  relayDir()
    // -------------------------------------------------------------------------

    public function testRelayDirIsNullWithoutHostRemoteDir(): void
    {
        self::assertNull($this->context()->relayDir());
    }

    public function testRelayDirTreatsAnEmptyValueAsMissing(): void
    {
        // Cas réel : une ligne « MERGIT_RELAY_DIR= » laissée vide dans le .env.local. Prise pour
        // un chemin vide, elle ferait créer le relais à la racine du disque.
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', '');

        self::assertNull($this->context()->relayDir());
    }

    public function testRelayDirStripsTrailingSeparators(): void
    {
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', 'C:\\git\\relais\\');

        self::assertSame('C:\\git\\relais', $this->context()->relayDir());
    }

    // -------------------------------------------------------------------------
    //  targetDir() / targetIsProject()
    // -------------------------------------------------------------------------

    public function testTargetDirFallsBackToTheProjectWithoutHostTargetDir(): void
    {
        // Lancées depuis la prod, sans configuration, audit, log et rollback agissent sur place.
        self::assertSame($this->projectDir(), $this->context()->targetDir());
        self::assertTrue($this->context()->targetIsProject());
    }

    public function testTargetDirUsesHostTargetDirWithoutTrailingSeparator(): void
    {
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', 'D:/www/facturation/');

        self::assertSame('D:/www/facturation', $this->context()->targetDir());
        self::assertFalse($this->context()->targetIsProject());
    }

    public function testTargetIsProjectRecognisesTheSameFolderWrittenDifferently(): void
    {
        // Cas concret : MERGIT_TARGET_DIR recopiée dans le .env.local de la prod elle-même, avec des
        // « \ » et un séparateur final. merge doit voir que B et la prod sont le même dossier.
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', str_replace('/', '\\', $this->projectDir()) . '\\');

        self::assertTrue($this->context()->targetIsProject());
    }

    // -------------------------------------------------------------------------
    //  overlap()
    // -------------------------------------------------------------------------

    /** @return iterable<string, array{string|null, string|null, string|null}> Relais, prod, et les deux rôles en cause (null = séparés) ; chemins relatifs au dossier de l'essai. */
    public static function layouts(): iterable
    {
        yield 'relais dans la prod, pas encore créé'     => ['site/relais', 'site', " - relais : %s/site/relais\n - prod : %s/site"];
        yield 'relais dans la prod, chemin détourné'     => ['autre/../site/relais', 'site', " - relais : %s/autre/../site/relais\n - prod : %s/site"];
        yield 'projet dans la prod'                      => ['relais', '', ' - prod : %s'];
        yield 'prod dans le projet'                      => ['relais', 'Cap-Saint-Quentinois/prod', ' - prod : %s/Cap-Saint-Quentinois/prod'];
        yield 'même début de nom'                        => ['site-relais', 'site', null];
        yield 'rien de renseigné'                        => [null, null, null];
    }

    #[DataProvider('layouts')]
    public function testFoldersPlacedInsideOneAnotherAreRefused(?string $relay, ?string $prod, ?string $expected): void
    {
        $this->filesystem->mkdir([$this->workspace . '/site', $this->workspace . '/autre']);
        $path = fn (?string $name): ?string => null === $name ? null : rtrim("{$this->workspace}/{$name}", '/');

        $overlap = MergitContext::overlap(['relais' => $path($relay), 'prod' => $path($prod), 'projet' => $this->projectDir()]);

        null === $expected ? self::assertNull($overlap) : self::assertStringContainsString(str_replace('%s', $this->workspace, $expected), (string) $overlap);
    }

    // -------------------------------------------------------------------------
    //  remoteName()
    // -------------------------------------------------------------------------

    public function testRemoteNamePrefersTheLastSegmentOfHostRemoteDir(): void
    {
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', 'C:\\git\\remote\\Mon-Relais\\');
        $this->writeComposerJson('clchevrin/depuis-composer');

        self::assertSame('monrelais', $this->context()->remoteName());
    }

    public function testRemoteNameFallsBackToTheComposerPackageName(): void
    {
        $this->writeComposerJson('clchevrin/prod-mergit');

        self::assertSame('prodmergit', $this->context()->remoteName());
    }

    public function testRemoteNameFallsBackToTheProjectFolderName(): void
    {
        // composer.json corrompu : pas d'exception, repli silencieux sur le nom du dossier.
        file_put_contents($this->projectDir() . '/composer.json', '{ ceci n’est pas du JSON');

        self::assertSame('capsaintquentinois', $this->context()->remoteName());
    }

    public function testRemoteNameHasAFallbackWhenEveryCandidateIsEmpty(): void
    {
        $dir = $this->workspace . '/___';
        $this->filesystem->mkdir($dir);

        self::assertSame('projet', (new MergitContext($dir))->remoteName());
    }

    // -------------------------------------------------------------------------

    private function context(): MergitContext { return new MergitContext($this->projectDir()); }

    private function projectDir(): string { return $this->workspace . '/Cap-Saint-Quentinois'; }

    private function writeComposerJson(string $name): void
    {
        file_put_contents($this->projectDir() . '/composer.json', json_encode(['name' => $name], \JSON_THROW_ON_ERROR));
    }
}
