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
use Clchevrin\ProdMergit\Model\Dependency;
use Clchevrin\ProdMergit\Model\DependencyPlan;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\MergitSettings;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Dossiers de dépendances : point sur les versions, archives, mise en place par renommage, registre.
 */
#[CoversClass(DependencyStore::class)]
#[CoversClass(DependencyPlan::class)]
#[CoversClass(Dependency::class)]
final class DependencyStoreTest extends GitWorkspaceTestCase
{
    private string $source;
    private string $prod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = $this->workspace . '/b';
        $this->prod   = $this->workspace . '/prod';

        $this->initRepository($this->source);
        $this->initRepository($this->prod);
        $this->commitChanges($this->prod, ['.gitignore' => "/vendor/\n/assets/vendor/\n", 'composer.lock' => self::lock('v1')], 'Déploiement v1');
    }

    public function testThePlanComparesWhatTheCodeExpectsWithWhatIsInPlace(): void
    {
        $this->writeFile($this->source, 'composer.lock', self::lock('v1'));
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v1\n");

        $plans = $this->store()->plan($this->prod, 'HEAD', $this->source);

        self::assertCount(1, $plans, 'Ni node_modules/ ni assets/vendor/ : rien à examiner pour eux.');
        $plan = $plans[0];
        self::assertSame(Dependency::Vendor, $plan->dependency);
        self::assertSame($this->version('HEAD'), $plan->wanted);
        self::assertNull($plan->installed);
        self::assertFalse($plan->presentInProd);
        self::assertSame($this->source . '/vendor', $plan->source);
        self::assertFalse($plan->archived);
        self::assertTrue($plan->isAvailable());
        self::assertFalse($plan->isUpToDate());

        // Le composer.lock de B ne correspond pas au code de la prod : son vendor/ n'est pas le bon.
        $this->writeFile($this->source, 'composer.lock', self::lock('v2'));

        self::assertFalse($this->store()->plan($this->prod, 'HEAD', $this->source)[0]->isAvailable());
    }

    public function testInstallArchivesPlacesAndRemembersTheVersion(): void
    {
        $this->writeFile($this->source, 'composer.lock', self::lock('v1'));
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v1\n");
        $this->writeFile($this->source, 'vendor/symfony/console/Application.php', "<?php // console\n");
        $store = $this->store();

        $store->install($this->prod, $store->plan($this->prod, 'HEAD', $this->source)[0]);

        self::assertSame("<?php // console\n", file_get_contents($this->prod . '/vendor/symfony/console/Application.php'));
        self::assertFileExists($store->archive($this->prod, Dependency::Vendor, $this->version('HEAD')));
        self::assertTrue($store->plan($this->prod, 'HEAD')[0]->isUpToDate());
        self::assertStringContainsString('/.mergit/', (string) file_get_contents($this->prod . '/.git/info/exclude'));
        self::assertSame('', trim($this->git(['status', '--porcelain'], $this->prod)->getOutput()), 'Les archives ne doivent jamais entrer dans un Delta prod.');
        self::assertSame([], glob($this->prod . '/.mergit/tmp/*') ?: [], 'Aucun dossier de travail ne doit rester.');
    }

    public function testAPackageLinkedInVendorReachesTheProdWithItsFiles(): void
    {
        // Livraison lancée depuis le projet de dév lui-même : son vendor/ ne contient qu'un lien vers un paquet développé à côté.
        $package = $this->workspace . '/outil';
        $this->writeFile($package, 'composer.json', "{}\n");
        $this->writeFile($package, 'src/Outil.php', "<?php // outil\n");
        $this->writeFile($package, '.git/HEAD', "ref: refs/heads/main\n");
        $this->writeFile($this->source, 'composer.lock', self::lock('v1'));
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v1\n");
        $this->linkFolder($package, $this->source . '/vendor/acme/outil');
        $store = $this->store();

        $store->install($this->prod, $store->plan($this->prod, 'HEAD', $this->source)[0]);

        self::assertSame("<?php // outil\n", file_get_contents($this->prod . '/vendor/acme/outil/src/Outil.php'));
        self::assertSame('dir', filetype($this->prod . '/vendor/acme/outil'));
        self::assertDirectoryDoesNotExist($this->prod . '/vendor/acme/outil/.git');
    }

    public function testAFolderUnknownToTheRegistryIsKeptForTheRollback(): void
    {
        // Prod en service dont vendor/ a été copié avant la v1 : le registre ne le connaît pas.
        $this->writeFile($this->prod, 'vendor/autoload.php', "<?php // v1, copié à la main\n");
        $this->commitChanges($this->prod, ['composer.lock' => self::lock('v2')], 'Déploiement v2');
        $this->writeFile($this->source, 'composer.lock', self::lock('v2'));
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v2\n");
        $store = $this->store();

        $store->install($this->prod, $store->plan($this->prod, 'HEAD', $this->source, 'HEAD~1')[0]);

        self::assertSame("<?php // v2\n", file_get_contents($this->prod . '/vendor/autoload.php'));
        self::assertFileExists($store->archive($this->prod, Dependency::Vendor, $this->version('HEAD~1')), 'L’ancien vendor/ est archivé sous la version d’avant.');

        // Retour au code d'avant : son vendor/ est retrouvé dans les archives, sans B.
        $back = $store->plan($this->prod, 'HEAD~1')[0];
        self::assertTrue($back->archived);
        $store->install($this->prod, $back);

        self::assertSame("<?php // v1, copié à la main\n", file_get_contents($this->prod . '/vendor/autoload.php'));
    }

    public function testAssetsVendorHasItsOwnArchiveAndSurvivesBeingEmpty(): void
    {
        $this->commitChanges($this->prod, ['importmap.php' => "<?php return [];\n"], 'AssetMapper');
        $this->writeFile($this->source, 'importmap.php', "<?php return [];\n");
        $this->filesystem->mkdir($this->source . '/assets/vendor');
        $store = $this->store();
        $plan  = $store->plan($this->prod, 'HEAD', $this->source)[0];

        $store->install($this->prod, $plan);

        self::assertSame(Dependency::AssetsVendor, $plan->dependency);
        self::assertStringStartsWith('assets-vendor-', basename($store->archive($this->prod, Dependency::AssetsVendor, (string) $plan->wanted)));
        self::assertDirectoryExists($this->prod . '/assets/vendor');
        self::assertSame([], array_values(array_diff(scandir($this->prod . '/assets/vendor') ?: [], ['.', '..'])));
    }

    public function testNothingCanBeInstalledWithoutSourceNorArchive(): void
    {
        $this->expectException(DeploymentException::class);
        $this->expectExceptionMessage('Aucune copie de vendor/');

        $this->store()->install($this->prod, new DependencyPlan(Dependency::Vendor, 'abcdef123456', null, false));
    }

    public function testVendorIsPlacedLast(): void
    {
        // Lancée depuis la prod, la commande tourne sur vendor/ : il est remplacé après les autres dossiers.
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php\n");
        $this->writeFile($this->source, 'node_modules/stimulus/index.js', "// js\n");

        $plans = $this->store()->plan($this->prod, 'HEAD', $this->source);

        self::assertSame([Dependency::NodeModules, Dependency::Vendor], array_map(static fn (DependencyPlan $plan): Dependency => $plan->dependency, $plans));
    }

    public function testKeepRemovesTheOldestArchivesButNeverTheVersionInPlace(): void
    {
        $store = $this->store(new MergitSettings(keep: 2));
        $this->writeFile($this->source, 'composer.lock', self::lock('v1'));
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v1\n");
        self::assertSame([], $store->install($this->prod, $store->plan($this->prod, 'HEAD', $this->source)[0]));
        $v1 = $this->version('HEAD');

        // Deux versions plus anciennes déjà archivées, et la v1 en place, la plus ancienne de toutes.
        $old = $this->prod . '/.mergit/deps';
        $this->writeFile($old, 'vendor-aaaaaaaaaaaa.zip', 'zip');
        $this->writeFile($old, 'vendor-bbbbbbbbbbbb.zip', 'zip');
        $this->writeFile($old, 'assets-vendor-cccccccccccc.zip', 'zip');
        touch("{$old}/vendor-aaaaaaaaaaaa.zip", time() - 3000);
        touch("{$old}/vendor-bbbbbbbbbbbb.zip", time() - 2000);
        touch("{$old}/assets-vendor-cccccccccccc.zip", time() - 9000);
        touch($store->archive($this->prod, Dependency::Vendor, $v1), time() - 5000);

        // Déploiement v2 : v2 et bbbb sont les deux plus récentes ; aaaa part ; v1, remplacée, reste.
        $this->commitChanges($this->prod, ['composer.lock' => self::lock('v2')], 'Déploiement v2');
        $this->writeFile($this->source, 'composer.lock', self::lock('v2'));
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v2\n");
        $pruned = $store->install($this->prod, $store->plan($this->prod, 'HEAD', $this->source, 'HEAD~1')[0]);

        self::assertSame(['vendor-aaaaaaaaaaaa.zip'], $pruned);
        self::assertFileExists("{$old}/vendor-bbbbbbbbbbbb.zip");
        self::assertFileExists($store->archive($this->prod, Dependency::Vendor, $v1), 'La version remplacée sert au rollback.');
        self::assertFileExists($store->archive($this->prod, Dependency::Vendor, $this->version('HEAD')));
        self::assertFileExists("{$old}/assets-vendor-cccccccccccc.zip", 'Chaque dossier a ses propres versions.');
    }

    public function testWithoutKeepEveryVersionStays(): void
    {
        $this->writeFile($this->prod . '/.mergit/deps', 'vendor-aaaaaaaaaaaa.zip', 'zip');
        $this->writeFile($this->source, 'composer.lock', self::lock('v1'));
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v1\n");
        $store = $this->store();

        self::assertSame([], $store->install($this->prod, $store->plan($this->prod, 'HEAD', $this->source)[0]));
        self::assertFileExists($this->prod . '/.mergit/deps/vendor-aaaaaaaaaaaa.zip');
    }

    public function testStageArchivesWhatADeliveryExpectsWithoutReplacingAnything(): void
    {
        // La livraison en cours de fusion attend composer.lock v2 ; B a le vendor/ qui va avec.
        $this->git(['checkout', '--quiet', '-b', 'livraison'], $this->prod);
        $this->commitChanges($this->prod, ['composer.lock' => self::lock('v2')], 'Livraison v2');
        $this->git(['checkout', '--quiet', 'main'], $this->prod);
        $this->writeFile($this->source, 'composer.lock', self::lock('v2'));
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v2\n");
        $store = $this->store();

        self::assertSame(['vendor/'], $store->stage($this->prod, 'livraison', $this->source));
        self::assertFileExists($store->archive($this->prod, Dependency::Vendor, $this->version('livraison')));
        self::assertDirectoryDoesNotExist($this->prod . '/vendor', 'Rien n’est mis en place avant la fin de la fusion.');
        self::assertFileDoesNotExist($this->prod . '/.mergit/deps/installed.json');
        self::assertSame([], $store->stage($this->prod, 'livraison', $this->source), 'Déjà archivée : rien à refaire.');
        self::assertTrue($store->plan($this->prod, 'livraison')[0]->isAvailable(), 'Sans B, depuis la prod, la version est disponible.');
    }

    // -------------------------------------------------------------------------

    private function store(MergitSettings $settings = new MergitSettings()): DependencyStore { return new DependencyStore(new GitRunner(), $settings); }

    /** @return string Version qu'attend un commit de la prod : début de l'empreinte git de son composer.lock. */
    private function version(string $commit): string { return substr(trim($this->git(['rev-parse', "{$commit}:composer.lock"], $this->prod)->getOutput()), 0, 12); }

    private static function lock(string $version): string { return "{\"packages\": [\"{$version}\"]}\n"; }
}
