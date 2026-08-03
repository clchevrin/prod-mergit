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

use Clchevrin\ProdMergit\Command\AbstractGitCommand;
use Clchevrin\ProdMergit\Tests\Fixture\ExposedGitCommand;
use Clchevrin\ProdMergit\Tests\Fixture\ManagesEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Couvre les utilitaires partagés par les quatre commandes.
 *
 * Ce sont eux qui décident du nom du relais et de son emplacement : une erreur ici
 * enverrait un déploiement vers le mauvais dépôt.
 */
#[CoversClass(AbstractGitCommand::class)]
final class AbstractGitCommandTest extends TestCase
{
    use ManagesEnvironment;

    private string $workspace;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->workspace  = sys_get_temp_dir() . '/prod-mergit-unit-' . bin2hex(random_bytes(6));
        $this->filesystem->mkdir($this->workspace);

        // Aucune des deux variables ne doit fuiter du poste vers les tests.
        $this->setEnvironmentVariable('HOST_REMOTE_DIR', null);
        $this->setEnvironmentVariable('HOST_TARGET_DIR', null);
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironmentVariables();
        $this->filesystem->remove($this->workspace);
    }

    // -------------------------------------------------------------------------
    //  env()
    // -------------------------------------------------------------------------

    public function testEnvReadsAValueThatWasSet(): void
    {
        $this->setEnvironmentVariable('HOST_REMOTE_DIR', 'C:/git/remote');

        self::assertSame('C:/git/remote', $this->command()->callEnv('HOST_REMOTE_DIR'));
    }

    public function testEnvReturnsNullWhenTheVariableIsMissing(): void
    {
        self::assertNull($this->command()->callEnv('HOST_REMOTE_DIR'));
    }

    public function testEnvTreatsAnEmptyStringAsMissing(): void
    {
        // Cas réel : une ligne « HOST_REMOTE_DIR= » laissée vide dans le .env.
        // Elle doit être considérée comme absente, pas comme un chemin vide, sinon
        // les commandes tenteraient de créer un dépôt à la racine du disque.
        $this->setEnvironmentVariable('HOST_REMOTE_DIR', '');

        self::assertNull($this->command()->callEnv('HOST_REMOTE_DIR'));
    }

    // -------------------------------------------------------------------------
    //  lines()
    // -------------------------------------------------------------------------

    public function testLinesSplitsGitOutputAndDropsBlankLines(): void
    {
        $output = "src/App.php\n\nconfig/services.yaml\n";

        self::assertSame(
            ['src/App.php', 'config/services.yaml'],
            $this->command()->callLines($output),
        );
    }

    public function testLinesReturnsAnEmptyArrayForEmptyOutput(): void
    {
        self::assertSame([], $this->command()->callLines("\n  \n"));
    }

    public function testLinesReindexesKeysSequentially(): void
    {
        // Le filtrage des lignes vides ne doit pas laisser de trous dans les clés :
        // les appelants itèrent dessus en supposant une liste.
        $result = $this->command()->callLines("a\n\n\nb");

        self::assertSame([0, 1], array_keys($result));
    }

    // -------------------------------------------------------------------------
    //  relayPath()
    // -------------------------------------------------------------------------

    public function testRelayPathStripsTrailingSeparators(): void
    {
        $this->setEnvironmentVariable('HOST_REMOTE_DIR', 'C:/git/remote/');

        self::assertSame('C:/git/remote', $this->command()->callRelayPath());
    }

    public function testRelayPathIsNullWithoutHostRemoteDir(): void
    {
        self::assertNull($this->command()->callRelayPath());
    }

    // -------------------------------------------------------------------------
    //  resolveRemoteName()
    // -------------------------------------------------------------------------

    #[DataProvider('explicitNameProvider')]
    public function testResolveRemoteNameNormalisesAnExplicitArgument(
        string $argument,
        string $expected,
    ): void {
        self::assertSame($expected, $this->command()->callResolveRemoteName($argument));
    }

    /** @return iterable<string, array{string, string}> */
    public static function explicitNameProvider(): iterable
    {
        yield 'passe en minuscules'          => ['MonProjet', 'monprojet'];
        yield 'retire les tirets'            => ['cap-saint-quentinois', 'capsaintquentinois'];
        yield 'ne garde que ce qui suit /'   => ['clchevrin/prod-mergit', 'prodmergit'];
        yield 'retire les points'            => ['app.v2.2', 'appv22'];
        yield 'repli quand tout est filtré'  => ['---', 'projet'];
    }

    public function testResolveRemoteNameFallsBackToHostRemoteDirBasename(): void
    {
        // Sans argument, c'est le dernier segment de HOST_REMOTE_DIR qui prime —
        // avant composer.json, contrairement à ce qu'annonce l'aide des commandes.
        $this->setEnvironmentVariable('HOST_REMOTE_DIR', 'C:/git/remote/Mon-Relais/');
        $this->writeComposerJson('clchevrin/depuis-composer');

        self::assertSame('monrelais', $this->command()->callResolveRemoteName(null));
    }

    public function testResolveRemoteNameFallsBackToComposerJson(): void
    {
        $this->writeComposerJson('clchevrin/prod-mergit');

        self::assertSame('prodmergit', $this->command()->callResolveRemoteName(null));
    }

    public function testResolveRemoteNameFallsBackToTheProjectDirectoryName(): void
    {
        $projectDir = $this->workspace . '/demo-projet';
        $this->filesystem->mkdir($projectDir);

        self::assertSame(
            'demoprojet',
            (new ExposedGitCommand($projectDir))->callResolveRemoteName(null),
        );
    }

    public function testResolveRemoteNameIgnoresAnUnreadableComposerJson(): void
    {
        // composer.json illisible ou corrompu : on ne veut pas d'exception, mais un
        // repli silencieux sur le nom du dossier.
        file_put_contents($this->workspace . '/composer.json', '{ ceci n’est pas du JSON');

        self::assertNotSame('', $this->command()->callResolveRemoteName(null));
    }

    // -------------------------------------------------------------------------

    private function command(): ExposedGitCommand
    {
        return new ExposedGitCommand($this->workspace);
    }

    private function writeComposerJson(string $name): void
    {
        file_put_contents(
            $this->workspace . '/composer.json',
            json_encode(['name' => $name], \JSON_THROW_ON_ERROR),
        );
    }
}
