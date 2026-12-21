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

use Clchevrin\ProdMergit\Model\Dependency;
use Clchevrin\ProdMergit\Service\InstalledPackages;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Dossiers de dépendances face à leur fichier de lock : Composer, npm, importmap ; ce qui n'est pas vérifiable.
 */
#[CoversClass(InstalledPackages::class)]
final class InstalledPackagesTest extends GitWorkspaceTestCase
{
    private string $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = $this->workspace . '/projet';
    }

    public function testAVendorInstalledFromItsLockFileHasNoGap(): void
    {
        $this->composer(['symfony/console' => 'v7.4.26', 'dompdf/dompdf' => 'v3.1.0'], ['dompdf/dompdf' => 'v3.1.0', 'symfony/console' => 'v7.4.26']);

        self::assertSame([], InstalledPackages::gaps($this->project, Dependency::Vendor));
    }

    public function testAForgottenComposerInstallShowsWhatIsMissingDifferentOrLeftOver(): void
    {
        // Cas concret : composer.lock récupéré d'un collègue (dompdf ajouté, mailer monté, monolog retiré), « composer install » oublié.
        $this->composer(
            ['symfony/console' => 'v7.4.26', 'symfony/mailer' => 'v7.4.26', 'dompdf/dompdf' => 'v3.1.0'],
            ['symfony/console' => 'v7.4.26', 'symfony/mailer' => 'v7.4.20', 'monolog/monolog' => '3.9.0'],
        );

        self::assertSame(
            ['symfony/mailer : v7.4.20 au lieu de v7.4.26', 'dompdf/dompdf : absent', 'monolog/monolog : installé, mais plus dans composer.lock'],
            InstalledPackages::gaps($this->project, Dependency::Vendor),
        );
    }

    public function testDevPackagesAreOnlyExpectedWhenTheyWereInstalled(): void
    {
        $this->composer(['symfony/console' => 'v7.4.26'], ['symfony/console' => 'v7.4.26'], ['phpunit/phpunit' => '10.5.0'], dev: false);
        self::assertSame([], InstalledPackages::gaps($this->project, Dependency::Vendor), '« composer install --no-dev » : les paquets de dév ne sont pas attendus.');

        $this->composer(['symfony/console' => 'v7.4.26'], ['symfony/console' => 'v7.4.26'], ['phpunit/phpunit' => '10.5.0'], dev: true);
        self::assertSame(['phpunit/phpunit : absent'], InstalledPackages::gaps($this->project, Dependency::Vendor));
    }

    public function testTheCommitOfABranchCountsButNotTheOneOfAPathPackage(): void
    {
        // « dev-main » des deux côtés : seul le commit dit si la branche a bougé. Un paquet « path » est suivi à part (PathPackages).
        $this->writeJson('composer.lock', ['packages' => [
            ['name' => 'acme/client', 'version' => 'dev-main', 'source' => ['type' => 'git', 'reference' => 'bbbbbbb2222']],
            ['name' => 'acme/outil', 'version' => 'dev-main', 'dist' => ['type' => 'path', 'reference' => 'ddddddd4444']],
        ]]);
        $this->writeJson('vendor/composer/installed.json', ['dev' => true, 'packages' => [
            ['name' => 'acme/client', 'version' => 'dev-main', 'source' => ['type' => 'git', 'reference' => 'aaaaaaa1111']],
            ['name' => 'acme/outil', 'version' => 'dev-main', 'dist' => ['type' => 'path', 'reference' => 'ccccccc3333']],
        ]]);

        self::assertSame(['acme/client : dev-main, commit aaaaaaa au lieu de bbbbbbb'], InstalledPackages::gaps($this->project, Dependency::Vendor));
    }

    public function testNpmMayLeaveOutOptionalAndDevPackages(): void
    {
        // Selon la plateforme et les options d'installation, npm ne pose pas tous les paquets facultatifs ou de dév.
        $this->writeJson('package-lock.json', ['lockfileVersion' => 3, 'packages' => [
            ''                                => ['name' => 'appli'],
            'node_modules/@hotwired/stimulus' => ['version' => '3.2.2'],
            'node_modules/bootstrap'          => ['version' => '5.3.3'],
            'node_modules/@esbuild/linux-x64' => ['version' => '0.24.0', 'optional' => true],
            'node_modules/sass'               => ['version' => '1.80.0', 'dev' => true],
            'node_modules/chart.js'           => ['version' => '4.4.0'],
        ]]);
        $this->writeJson('node_modules/.package-lock.json', ['lockfileVersion' => 3, 'packages' => [
            'node_modules/@hotwired/stimulus' => ['version' => '3.2.2'],
            'node_modules/bootstrap'          => ['version' => '5.3.2'],
        ]]);

        self::assertSame(['bootstrap : 5.3.2 au lieu de 5.3.3', 'chart.js : absent'], InstalledPackages::gaps($this->project, Dependency::NodeModules));
    }

    public function testImportmapOnlyCountsDownloadedPackages(): void
    {
        $this->writeFile($this->project, 'importmap.php', "<?php return [\n"
            . "    'app' => ['path' => './assets/app.js', 'entrypoint' => true],\n"
            . "    '@hotwired/stimulus' => ['version' => '3.2.2'],\n"
            . "    'bootstrap' => ['version' => '5.3.3'],\n"
            . "    'chart.js' => ['version' => '4.4.1'],\n"
            . "];\n");
        $this->writeFile($this->project, 'assets/vendor/installed.php', "<?php return [\n"
            . "    '@hotwired/stimulus' => ['version' => '3.2.2', 'dependencies' => [], 'extraFiles' => []],\n"
            . "    'bootstrap' => ['version' => '5.3.2', 'dependencies' => [], 'extraFiles' => []],\n"
            . "    'jquery' => ['version' => '3.7.1', 'dependencies' => [], 'extraFiles' => []],\n"
            . "];\n");

        self::assertSame(
            ['bootstrap : 5.3.2 au lieu de 5.3.3', 'chart.js : absent'],
            InstalledPackages::gaps($this->project, Dependency::AssetsVendor),
            'jquery, resté dans le relevé, n’est pas un écart : AssetMapper ne le réécrit que s’il télécharge.',
        );
    }

    public function testNothingIsClaimedWithoutTheFolderTheLockFileOrTheRecord(): void
    {
        self::assertNull(InstalledPackages::gaps($this->project, Dependency::Vendor), 'Pas de vendor/.');

        $this->writeFile($this->project, 'vendor/autoload.php', "<?php\n");
        $this->writeJson('composer.lock', ['packages' => []]);
        self::assertNull(InstalledPackages::gaps($this->project, Dependency::Vendor), 'vendor/ sans le relevé de Composer.');

        $this->writeJson('vendor/composer/installed.json', ['dev' => true, 'packages' => []]);
        $this->filesystem->remove($this->project . '/composer.lock');
        self::assertNull(InstalledPackages::gaps($this->project, Dependency::Vendor), 'Pas de composer.lock.');

        $this->writeFile($this->project, 'composer.lock', "<<<<<<< HEAD\n{}\n");
        self::assertNull(InstalledPackages::gaps($this->project, Dependency::Vendor), 'composer.lock illisible.');

        // npm d'avant la v7 : ni « packages » dans package-lock.json, ni relevé dans node_modules/.
        $this->writeJson('package-lock.json', ['lockfileVersion' => 1, 'dependencies' => ['bootstrap' => ['version' => '5.3.3']]]);
        $this->writeFile($this->project, 'node_modules/bootstrap/package.json', "{}\n");
        self::assertNull(InstalledPackages::gaps($this->project, Dependency::NodeModules));

        // importmap.php qui ne se charge pas : un marqueur de conflit oublié.
        $this->writeFile($this->project, 'importmap.php', "<?php return [\n<<<<<<< HEAD\n];\n");
        $this->writeFile($this->project, 'assets/vendor/installed.php', "<?php return [];\n");
        self::assertNull(InstalledPackages::gaps($this->project, Dependency::AssetsVendor));
    }

    public function testTheReviewNamesTheFoldersAndWhatToRun(): void
    {
        $this->composer(['dompdf/dompdf' => 'v3.1.0'], []);
        $this->writeFile($this->project, 'node_modules/stimulus/index.js', "// js\n");
        $this->writeFile($this->project, 'importmap.php', "<?php return [];\n");
        $this->writeFile($this->project, 'assets/vendor/installed.php', "<?php return [];\n");

        $review = InstalledPackages::review($this->project);
        $faulty = InstalledPackages::faulty($review);

        self::assertSame(['node_modules' => null, 'assets/vendor' => [], 'vendor' => ['dompdf/dompdf : absent']], $review);
        self::assertSame(
            'vendor/ : en écart avec son fichier de lock ; assets/vendor/ : conforme à son fichier de lock ; node_modules/ : non vérifiable',
            InstalledPackages::summary($review),
        );
        self::assertTrue(InstalledPackages::anyVerified($review));
        self::assertSame(['vendor' => ['dompdf/dompdf : absent']], $faulty);
        self::assertStringContainsString("vendor/ ne correspond pas à composer.lock :\n - dompdf/dompdf : absent\n", InstalledPackages::explain($faulty));
        self::assertSame('« composer install »', InstalledPackages::commands($faulty));
        self::assertSame('« composer install » et « npm install »', InstalledPackages::commands([...$faulty, 'node_modules' => ['bootstrap : absent']]));
        self::assertSame('aucun dossier de dépendances', InstalledPackages::summary([]));
        self::assertFalse(InstalledPackages::anyVerified(['node_modules' => null]));
    }

    public function testALongListIsCut(): void
    {
        $lock = [];
        for ($i = 1; $i <= 12; ++$i) {
            $lock["acme/paquet-{$i}"] = '1.0.0';
        }
        $this->composer($lock, []);

        $explain = InstalledPackages::explain(InstalledPackages::faulty(InstalledPackages::review($this->project)));

        self::assertStringContainsString(' - acme/paquet-10 : absent', $explain);
        self::assertStringNotContainsString('acme/paquet-11', $explain);
        self::assertStringContainsString(' - … et 2 autre(s)', $explain);
    }

    // -------------------------------------------------------------------------

    /**
     * Écrit composer.lock et le relevé de Composer (vendor/composer/installed.json).
     *
     * @param array<string, string> $lock Paquets attendus : nom => version.
     * @param array<string, string> $installed Paquets installés.
     * @param array<string, string> $lockDev Paquets de dév attendus.
     * @param bool $dev « dev » du relevé : faux après « composer install --no-dev ».
     */
    private function composer(array $lock, array $installed, array $lockDev = [], bool $dev = true): void
    {
        $this->writeJson('composer.lock', ['packages' => self::packages($lock), 'packages-dev' => self::packages($lockDev)]);
        $this->writeJson('vendor/composer/installed.json', ['packages' => self::packages($installed), 'dev' => $dev]);
    }

    /**
     * @param array<string, string> $versions Nom => version.
     *
     * @return list<array<string, mixed>> Paquets tels que Composer les écrit ; la référence (commit) suit la version.
     */
    private static function packages(array $versions): array
    {
        $packages = [];
        foreach ($versions as $name => $version) {
            $packages[] = ['name' => $name, 'version' => $version, 'dist' => ['type' => 'zip', 'reference' => sha1("{$name} {$version}")]];
        }

        return $packages;
    }

    /** @param array<mixed> $data */
    private function writeJson(string $path, array $data): void { $this->writeFile($this->project, $path, json_encode($data, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT)); }
}
