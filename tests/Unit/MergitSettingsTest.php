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

use Clchevrin\ProdMergit\Service\MergitSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lecture des tailles et des chemins à exclure, partagée par le YAML et les options de mergit:pack.
 */
#[CoversClass(MergitSettings::class)]
final class MergitSettingsTest extends TestCase
{
    /** @return iterable<string, array{int|string, int|null}> */
    public static function sizes(): iterable
    {
        yield 'octets'           => ['1048576', 1024 ** 2];
        yield 'entier YAML'      => [2048, 2048];
        yield 'kilo'             => ['800K', 800 * 1024];
        yield 'méga, minuscule'  => ['500m', 500 * 1024 ** 2];
        yield 'giga, espaces'    => [' 2 G ', 2 * 1024 ** 3];
        yield 'zéro : sans limite' => ['0', null];
    }

    #[DataProvider('sizes')]
    public function testSizesAreReadLikeInPhpIni(int|string $value, ?int $bytes): void
    {
        self::assertSame($bytes, MergitSettings::parseSize($value));
    }

    public function testAnUnreadableSizeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Taille illisible : « 500 Mo »');

        MergitSettings::parseSize('500 Mo');
    }

    public function testExclusionsAreNormalised(): void
    {
        self::assertSame('var/cache', MergitSettings::exclusion('var\\cache\\'));
        self::assertSame('public/uploads', MergitSettings::exclusion('./public//uploads'));
        self::assertSame('.env.local', MergitSettings::exclusion(' .env.local '));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedExclusions(): iterable
    {
        yield 'absolu Windows'        => ['C:/inetpub/appli/var', 'chemin relatif'];
        yield 'absolu'                => ['/var/cache', 'chemin relatif'];
        yield 'hors du projet'        => ['../autre', "à l'intérieur du projet"];
        yield 'tout le projet'        => ['.', "à l'intérieur du projet"];
        yield 'historique'            => ['.git', 'recouvre .git/'];
        yield 'dépendances, casse'    => ['Vendor', 'recouvre vendor/'];
        yield 'sous-dossier protégé'  => ['vendor/symfony', 'recouvre vendor/'];
        yield 'parent d’un protégé'   => ['assets', 'recouvre assets/vendor/'];
        yield 'npm'                   => ['node_modules', 'recouvre node_modules/'];
        yield 'joker *'               => ['*.log', 'jokers'];
        yield 'joker ?'               => ['var/log?', 'jokers'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function commands(): iterable
    {
        yield 'seule'                => [' app:reindex --force ', 'app:reindex --force'];
        yield 'php bin/console'      => ['php bin/console app:reindex', 'app:reindex'];
        yield 'bin\\console, casse'  => ['PHP bin\\console app:reindex', 'app:reindex'];
        yield './bin/console'        => ['./bin/console app:reindex', 'app:reindex'];
        yield 'console en argument'  => ['app:check bin/console', 'app:check bin/console'];
    }

    #[DataProvider('commands')]
    public function testThePhpBinConsolePrefixIsRemoved(string $command, string $expected): void
    {
        self::assertSame($expected, MergitSettings::command($command));
    }

    public function testAPrefixWithoutCommandIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('indiquez la commande à lancer');

        MergitSettings::command('php bin/console');
    }

    public function testProtectedPathsFollowTheDependencies(): void
    {
        self::assertSame(['.git', 'node_modules', 'assets/vendor', 'vendor'], MergitSettings::protectedPaths());
    }

    #[DataProvider('refusedExclusions')]
    public function testSomeExclusionsAreRefused(string $path, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        MergitSettings::exclusion($path);
    }
}
