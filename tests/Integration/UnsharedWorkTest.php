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
use Clchevrin\ProdMergit\Service\UnsharedWork;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Travail du poste pas encore partagé : changements non commités, commits pas encore poussés.
 */
#[CoversClass(UnsharedWork::class)]
final class UnsharedWorkTest extends GitWorkspaceTestCase
{
    private string $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = $this->workspace . '/projet';
        $this->initRepository($this->project);
        $this->commitChanges($this->project, [
            '.gitignore'               => "/var/\n",
            'src/App.php'              => "v1\n",
            'src/Ancien.php'           => "ancien\n",
            'src/Outil.php'            => "outil\nligne 2\nligne 3\n",
            'templates/home.html.twig' => "titre\n",
        ], 'v1');
    }

    public function testItListsWhatGitHasNotRecordedYet(): void
    {
        // Modifié, ajouté, supprimé, renommé (par « git mv », ou à la main puis « git add -N ») : tout ce qui partirait dans l'archive
        // sans être dans le dépôt. Ni ce qui est ignoré, ni ce qui est écarté.
        $this->writeFile($this->project, 'templates/home.html.twig', "titre corrigé\n");
        $this->writeFile($this->project, 'src/Brouillon.php', "brouillon\n");
        $this->writeFile($this->project, 'var/log/dev.log', "ignoré\n");
        $this->writeFile($this->project, 'projet-20261221-101500.zip', 'zip');
        $this->filesystem->remove($this->project . '/src/Ancien.php');
        $this->git(['mv', 'src/App.php', 'src/Appli.php'], $this->project);
        $this->filesystem->rename($this->project . '/src/Outil.php', $this->project . '/src/Outils.php');
        $this->git(['add', '-N', 'src/Outils.php'], $this->project);

        $files = UnsharedWork::uncommitted(new GitRunner(), $this->project, static fn (string $path): bool => str_ends_with($path, '.zip'));

        self::assertNotNull($files);
        sort($files);
        self::assertSame(['src/Ancien.php', 'src/Appli.php', 'src/Brouillon.php', 'src/Outils.php', 'templates/home.html.twig'], $files);
    }

    public function testAProjectWithoutGitHasNothingToSay(): void
    {
        $plain = $this->workspace . '/sans-git';
        $this->writeFile($plain, 'index.php', "<?php\n");

        self::assertNull(UnsharedWork::uncommitted(new GitRunner(), $plain));
        self::assertNull(UnsharedWork::unpushed(new GitRunner(), $plain));
    }

    public function testItCountsTheCommitsTheRemoteBranchHasNotYet(): void
    {
        $git    = new GitRunner();
        $remote = $this->workspace . '/depot.git';
        $this->git(['init', '--bare', '--quiet', $remote], $this->workspace);

        self::assertNull(UnsharedWork::unpushed($git, $this->project), 'Branche qui ne suit aucune branche distante : rien à comparer.');

        $this->git(['remote', 'add', 'origin', $remote], $this->project);
        $this->git(['push', '--quiet', '-u', 'origin', 'main'], $this->project);
        self::assertSame(['count' => 0, 'upstream' => 'origin/main'], UnsharedWork::unpushed($git, $this->project));

        $this->commitChanges($this->project, ['src/Export.php' => "export\n"], 'Export');
        $this->commitChanges($this->project, ['src/Export.php' => "export v2\n"], 'Export v2');
        self::assertSame(['count' => 2, 'upstream' => 'origin/main'], UnsharedWork::unpushed($git, $this->project));
    }
}
