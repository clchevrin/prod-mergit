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
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Lecture du .gitignore d'un projet, dépôt git ou non.
 */
#[CoversClass(IgnoreChecker::class)]
#[CoversClass(Dependency::class)]
final class IgnoreCheckerTest extends GitWorkspaceTestCase
{
    private string $project;

    protected function setUp(): void
    {
        parent::setUp();

        // Projet sans dépôt git : Composer et npm, un .gitignore qui oublie node_modules/.
        $this->project = $this->workspace . '/projet';
        $this->writeFile($this->project, '.gitignore', "/vendor/\n/var/\n.env.local\n");
        $this->writeFile($this->project, 'composer.lock', "{}\n");
        $this->writeFile($this->project, 'package-lock.json', "{}\n");
        $this->writeFile($this->project, 'var/cache/prod/container.php', "<?php\n");
    }

    public function testOnlyTheDependenciesTheProjectUsesAreExpectedInTheGitignore(): void
    {
        // vendor/ ignoré ; node_modules/ utilisé (package-lock.json) mais pas ignoré ; pas d'importmap.php.
        self::assertSame([Dependency::NodeModules], $this->checker()->unignoredDependencies($this->project));
        self::assertFileDoesNotExist($this->project . '/.git', 'Rien ne doit être écrit dans le projet.');
    }

    public function testPathsInsideAnIgnoredFolderAreIgnored(): void
    {
        $before = glob(sys_get_temp_dir() . '/prod-mergit-ignore-*') ?: [];

        self::assertSame(['docs/'], $this->checker()->notIgnored($this->project, ['var/cache/', 'docs/', '.env.local']));
        self::assertSame($before, glob(sys_get_temp_dir() . '/prod-mergit-ignore-*') ?: [], 'Le dépôt temporaire est supprimé.');
    }

    public function testEachPathKeepsItsOrderAndItsFate(): void
    {
        self::assertSame(
            [['path' => 'vendor/', 'ignored' => true], ['path' => 'docs/', 'ignored' => false], ['path' => 'var/cache/', 'ignored' => true]],
            $this->checker()->statuses($this->project, ['vendor/', 'docs/', 'var/cache/']),
        );
        self::assertSame([], $this->checker()->statuses($this->project, []));
    }

    public function testOnlyPresentPathsAreKeptFoldersWithASlash(): void
    {
        self::assertSame(['var/cache/', '.gitignore'], IgnoreChecker::presentPaths($this->project, ['var/cache', '.idea', '.gitignore']));
        self::assertSame([Dependency::NodeModules, Dependency::Vendor], IgnoreChecker::usedDependencies($this->project));
        self::assertSame(['node_modules/', 'vendor/'], IgnoreChecker::folders(IgnoreChecker::usedDependencies($this->project)));
    }

    public function testTheMessageGivesTheLinesToAdd(): void
    {
        $message = IgnoreChecker::explain([Dependency::NodeModules, Dependency::Vendor]);

        self::assertStringContainsString("n'ignore pas node_modules/, vendor/", $message);
        self::assertStringContainsString("  /node_modules/\n  /vendor/", $message);
    }

    private function checker(): IgnoreChecker { return new IgnoreChecker(new GitRunner()); }
}
