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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * bin/console de la prod : disponibilité, AssetMapper, environnement propre à la prod, cache supprimé et cause d'un échec.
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

    public function testClearingTheCacheDoesNotStartOnTheOneOfThePreviousVersion(): void
    {
        // Cas concret : en APP_ENV=prod, un rollback retire Monolog, que le conteneur compilé cherche encore. Aucune commande ne démarre.
        $prod = $this->workspace . '/prod';
        $this->writeFile($prod, 'bin/console', "<?php\nexit(is_file('var/cache/prod/App_KernelProdContainer.php') ? 255 : 0);\n");
        foreach (['cache/prod/App_KernelProdContainer.php', 'cache/prod/twig/ab/page.php', 'cache/dev/App_KernelDevDebugContainer.php', 'cache/.gitkeep', 'log/prod.log'] as $path) {
            $this->writeFile($prod, "var/{$path}", "<?php\n");
        }
        $console = new ProdConsole(new GitRunner());

        self::assertFalse($console->run($prod, ['asset-map:compile'])->isSuccessful(), 'Seul cache:clear supprime le cache.');
        self::assertTrue($console->run($prod, ['cache:clear'])->isSuccessful());
        self::assertSame(['.gitkeep'], self::content("{$prod}/var/cache"));
        self::assertFileExists("{$prod}/var/log/prod.log");
    }

    public function testACommandLaunchedFromTheProdKeepsTheContainerItRunsOn(): void
    {
        // mergit:rollback lancé depuis la prod : Symfony charge encore getConsole_ErrorListenerService.php à la fin de la commande.
        $prod  = $this->workspace . '/prod';
        $cache = 'var/cache/prod';
        $this->writeFile($prod, 'bin/console', "<?php\n");
        foreach (['App_KernelProdContainer.php', 'ContainerAvant/App_KernelProdContainer.php', 'ContainerEnCours/getConsole_ErrorListenerService.php'] as $path) {
            $this->writeFile($prod, "{$cache}/{$path}", "<?php\n");
        }
        include $this->writeFile($prod, "{$cache}/ContainerEnCours/App_KernelProdContainer.php", "<?php\n");

        (new ProdConsole(new GitRunner()))->run($prod, ['cache:clear']);

        self::assertSame(['prod'], self::content("{$prod}/var/cache"));
        self::assertSame(['ContainerEnCours'], self::content("{$prod}/{$cache}"));
        self::assertFileExists("{$prod}/{$cache}/ContainerEnCours/getConsole_ErrorListenerService.php");
    }

    /** @return iterable<string, array{string, string, string}> Sortie d'erreur, sortie, cause attendue. */
    public static function failures(): iterable
    {
        yield 'commande Symfony' => [
            "\nIn ErrorChunk.php line 73:\n                    \n  Couldn't connect to \"https://github.com\".  \n                    \n\nasset-map:compile\n",
            " ! [NOTE] Downloading Sass binary\n",
            'Couldn\'t connect to "https://github.com". (ErrorChunk.php, ligne 73)',
        ];
        yield 'commande inconnue, parmi des lignes de log' => [
            "{\"message\":\"Command not found\"}\n15:31:08 CRITICAL  [console] Error\n\n          \n  There are no commands defined in the \"app\" namespace.  \n          \n  Did you mean this?  \n\n",
            '',
            'There are no commands defined in the "app" namespace.',
        ];
        yield 'Symfony arrêté au démarrage' => [
            "2026-12-16T15:18:39+00:00 [critical] Uncaught Error: Class \"Monolog\\Logger\" not found\n",
            "ClassNotFoundError {#92\n  #message: \"…\"\n  #file: \"./var/cache/prod/ContainerA0zyF0W/getLoggerService.php\"\n  #line: 21\n  trace: {}\n}\n",
            'Class "Monolog\Logger" not found (./var/cache/prod/ContainerA0zyF0W/getLoggerService.php, ligne 21)',
        ];
        yield 'erreur fatale de PHP' => [
            "PHP Fatal error:  Uncaught Error: Class \"Export\" not found in C:\\prod\\src\\Kernel.php:12\nStack trace:\n#0 {main}\n",
            '',
            'Class "Export" not found (C:\prod\src\Kernel.php, ligne 12)',
        ];
        yield 'bloc [ERROR] d’une commande du projet' => [
            '',
            "\nExport\n======\n\n [ERROR] Le fichier export.csv est ouvert par un autre programme :\n         fermez Excel.\n\n",
            'Le fichier export.csv est ouvert par un autre programme : fermez Excel.',
        ];
        yield 'texte libre' => ['', "étape 1\nétape 2\n\nconnexion refusée\n", 'connexion refusée'];
        yield 'silence' => ['', '', 'aucun message, code retour 3'];
        yield 'message interminable' => [str_repeat('mot ', 200), '', str_repeat('mot ', 60) . '…'];
    }

    #[DataProvider('failures')]
    public function testTheCauseOfAFailureFitsInTwoLines(string $errors, string $output, string $expected): void
    {
        $prod = $this->workspace . '/prod';
        $this->writeFile($prod, 'erreurs.txt', $errors);
        $this->writeFile($prod, 'sortie.txt', $output);
        $this->writeFile($prod, 'bin/console', "<?php\nfwrite(STDERR, file_get_contents('erreurs.txt'));\necho file_get_contents('sortie.txt');\nexit(3);\n");

        self::assertSame($expected, ProdConsole::cause((new ProdConsole(new GitRunner()))->run($prod, ['app:essai'])));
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
        self::assertFalse($console->lacksVendor($prod), 'Un site sans Symfony ni Composer n’a pas besoin de vendor/.');
        $this->writeFile($prod, 'bin/console', "<?php\n");
        $this->filesystem->mkdir($prod . '/vendor');
        self::assertFalse($console->isAvailable($prod), 'Sans vendor/, le bin/console de la prod ne démarre pas.');
        self::assertTrue($console->lacksVendor($prod), 'Vide, vendor/ compte comme absent.');
        $this->writeFile($prod, 'vendor/autoload.php', "<?php\n");
        self::assertTrue($console->isAvailable($prod));
        self::assertFalse($console->lacksVendor($prod));

        self::assertFalse($console->usesAssetMapper($prod));
        $this->writeFile($prod, 'importmap.php', "<?php return [];\n");
        self::assertTrue($console->usesAssetMapper($prod));
    }

    /** @return list<string> Contenu d'un dossier, trié. */
    private static function content(string $dir): array { return array_values(array_diff(scandir($dir) ?: [], ['.', '..'])); }
}
