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
use Clchevrin\ProdMergit\Service\ProdConsole;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * bin/console de la prod : disponibilité, AssetMapper, et environnement propre à la prod.
 */
#[CoversClass(ProdConsole::class)]
final class ProdConsoleTest extends GitWorkspaceTestCase
{
    public function testThePlayedCommandIgnoresTheVariablesLoadedFromTheUnzippedFolder(): void
    {
        // Cas concret : le .env.local de B contient APP_ENV=dev et la base de test ; la prod doit lire les siens.
        $prod = $this->workspace . '/prod';
        $this->writeFile($prod, 'bin/console', "<?php\necho implode(' ', array_slice(\$argv, 1))"
            . ", ' | APP_ENV=', getenv('APP_ENV') ?: '-'"
            . ", ' | DATABASE_URL=', getenv('DATABASE_URL') ?: '-'"
            . ", ' | AUTRE=', getenv('MERGIT_TEST_AUTRE') ?: '-';\n");
        $this->setEnvironmentVariable('SYMFONY_DOTENV_VARS', 'DATABASE_URL,APP_ENV');
        $this->setEnvironmentVariable('APP_ENV', 'dev');
        $this->setEnvironmentVariable('DATABASE_URL', 'sqlite:///b.db');
        $this->setEnvironmentVariable('MERGIT_TEST_AUTRE', 'transmise');

        $process = (new ProdConsole(new GitRunner()))->run($prod, ['cache:clear']);

        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        self::assertSame('cache:clear --no-interaction | APP_ENV=- | DATABASE_URL=- | AUTRE=transmise', trim($process->getOutput()));
    }

    public function testRecompilingIsRecommendedOnlyWhenImportmapOrAssetsChanged(): void
    {
        $prod = $this->workspace . '/prod';
        $this->initRepository($prod);
        $this->commitChanges($prod, ['importmap.php' => "<?php return [];\n", 'src/App.php' => "v1\n"], 'v1');
        $this->commitChanges($prod, ['src/App.php' => "v2\n"], 'Code seul');
        $console = new ProdConsole(new GitRunner());

        self::assertFalse($console->assetsChanged($prod, 'HEAD~1'), 'Seul le PHP a changé.');

        $this->commitChanges($prod, ['assets/app.js' => "console.log('v3');\n"], 'Assets');

        self::assertTrue($console->assetsChanged($prod, 'HEAD~1'));
        self::assertTrue($console->assetsChanged($prod, null), 'Nouvelle prod : rien n’a encore été compilé.');
    }

    public function testItTellsWhetherTheProdCanRunItsConsoleAndUsesAssetMapper(): void
    {
        $prod    = $this->workspace . '/prod';
        $console = new ProdConsole(new GitRunner());
        $this->filesystem->mkdir($prod);

        self::assertFalse($console->isAvailable($prod));
        $this->writeFile($prod, 'bin/console', "<?php\n");
        self::assertFalse($console->isAvailable($prod), 'Sans vendor/, le bin/console de la prod ne démarre pas.');
        $this->writeFile($prod, 'vendor/autoload.php', "<?php\n");
        self::assertTrue($console->isAvailable($prod));

        self::assertFalse($console->usesAssetMapper($prod));
        $this->writeFile($prod, 'importmap.php', "<?php return [];\n");
        self::assertTrue($console->usesAssetMapper($prod));
    }
}
