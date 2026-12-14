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
use Clchevrin\ProdMergit\Exception\GitUnavailableException;
use Clchevrin\ProdMergit\Service\GitRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Exécution de git : dossier de travail, environnement, verbosité, version minimale, dépôts et identité.
 */
#[CoversClass(GitRunner::class)]
#[CoversClass(GitUnavailableException::class)]
#[CoversClass(DeploymentException::class)]
final class GitRunnerTest extends GitWorkspaceTestCase
{
    public function testItRunsGitInTheGivenFolder(): void
    {
        $dir = $this->workspace . '/depot';
        $this->filesystem->mkdir($dir);

        $process = (new GitRunner())->run(['init'], $dir);

        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        self::assertDirectoryExists($dir . '/.git');
    }

    public function testItAddsVariablesToTheInheritedEnvironment(): void
    {
        // Le dry-run indexera la livraison dans un index jetable (GIT_INDEX_FILE) : la variable
        // doit atteindre git sans remplacer le reste de l'environnement (PATH compris).
        $dir   = $this->workspace . '/depot';
        $index = $this->workspace . '/index-jetable';
        $this->initRepository($dir);
        $this->writeFile($dir, 'a.txt', "contenu\n");

        $process = (new GitRunner())->run(['add', 'a.txt'], $dir, ['GIT_INDEX_FILE' => $index]);

        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        self::assertFileExists($index);
        self::assertFileDoesNotExist($dir . '/.git/index');
    }

    // -------------------------------------------------------------------------
    //  Verbosité
    // -------------------------------------------------------------------------

    public function testItStaysSilentAtNormalVerbosity(): void
    {
        self::assertSame('', $this->runVersionWith(OutputInterface::VERBOSITY_NORMAL));
    }

    public function testVerboseModeShowsTheCommandAndItsFolderOnly(): void
    {
        // Le flux traverse B, le relais et la prod : sans le dossier, « git status » ne dit pas où.
        $display = $this->runVersionWith(OutputInterface::VERBOSITY_VERBOSE);

        self::assertStringContainsString('$ git --version', $display);
        self::assertStringContainsString($this->workspace, $display);
        self::assertStringNotContainsString('git version', $display);
    }

    public function testVeryVerboseModeAlsoShowsTheOutput(): void
    {
        self::assertMatchesRegularExpression('/git version \d+\.\d+/', $this->runVersionWith(OutputInterface::VERBOSITY_VERY_VERBOSE));
    }

    // -------------------------------------------------------------------------
    //  Version minimale
    // -------------------------------------------------------------------------

    public function testVersionReadsTheInstalledGit(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+(\.\d+)?$/', (string) (new GitRunner())->version());
    }

    public function testEnsureSupportedAcceptsTheInstalledGit(): void
    {
        // Poste de dév en 2.42, serveurs à jour : la suite elle-même suppose un git ≥ 2.38.
        $runner = new GitRunner();

        self::assertSame($runner->version(), $runner->ensureSupported());
    }

    public function testEnsureSupportedRefusesAMissingGit(): void
    {
        $this->expectException(GitUnavailableException::class);
        $this->expectExceptionMessage('git est introuvable');

        (new GitRunner($this->workspace . '/git-absent'))->ensureSupported();
    }

    public function testEnsureSupportedRefusesAGitOlderThan238(): void
    {
        // Cas concret : serveur resté en Git 2.30. merge-tree --write-tree n'y existe pas et le
        // dry-run échouerait en cours de route ; on s'arrête avant, version en clair.
        $this->expectException(GitUnavailableException::class);
        $this->expectExceptionMessage('Exécution impossible : Git 2.30.1 détecté, 2.38 minimum requis. Vérifiez que git.exe est à jour.');

        (new GitRunner($this->fakeGit('git version 2.30.1.windows.1')))->ensureSupported();
    }

    // -------------------------------------------------------------------------
    //  Exécution stricte, dépôts, remote
    // -------------------------------------------------------------------------

    public function testMustRunReturnsTheOutputWithoutItsFinalLineBreak(): void
    {
        self::assertMatchesRegularExpression('/^git version \S+$/', (new GitRunner())->mustRun(['--version'], $this->workspace, 'Version illisible.'));
    }

    public function testMustRunPutsGitsOwnExplanationUnderTheFailure(): void
    {
        // Le message doit se suffire : ce qui n'a pas pu être fait, puis l'explication de git, sans relancer en -vv.
        $dir = $this->workspace . '/depot';
        $this->initRepository($dir);

        try {
            (new GitRunner())->mustRun(['rev-parse', '--verify', 'branche-inexistante'], $dir, 'Lecture de la branche impossible.');
            self::fail('Une DeploymentException était attendue.');
        } catch (DeploymentException $e) {
            self::assertStringStartsWith("Lecture de la branche impossible.\n", $e->getMessage());
            self::assertGreaterThan(\strlen("Lecture de la branche impossible.\n"), \strlen($e->getMessage()));
        }
    }

    public function testInitRepositoryStartsOnMainWhateverTheGitConfiguration(): void
    {
        // Cas concret : serveur dont git crée encore « master » par défaut ; mergit attend « main » partout.
        $this->setGitConfiguration(['init.defaultBranch' => 'master']);
        $runner = new GitRunner();

        $runner->initRepository($this->workspace . '/prod');
        $runner->initRepository($this->workspace . '/relais', bare: true);

        self::assertSame('refs/heads/main', trim($this->git(['symbolic-ref', 'HEAD'], $this->workspace . '/prod')->getOutput()));
        self::assertSame('refs/heads/main', trim($this->git(['symbolic-ref', 'HEAD'], $this->workspace . '/relais')->getOutput()));
        self::assertSame('true', trim($this->git(['rev-parse', '--is-bare-repository'], $this->workspace . '/relais')->getOutput()));
    }

    public function testSetRemoteCreatesThenRealignsTheRemote(): void
    {
        // Cas concret : l'archive garde le remote du poste de dév ; dans B, il doit désigner le relais de ce serveur.
        $dir = $this->workspace . '/b';
        $this->initRepository($dir);
        $runner = new GitRunner();

        $runner->setRemote($dir, 'demo', $this->workspace . '/relais-du-poste-de-dev');
        $runner->setRemote($dir, 'demo', $this->workspace . '/relais');

        self::assertSame('demo', trim($this->git(['remote'], $dir)->getOutput()));
        self::assertSame($this->workspace . '/relais', trim($this->git(['remote', 'get-url', 'demo'], $dir)->getOutput()));
    }

    // -------------------------------------------------------------------------
    //  Identité de repli
    // -------------------------------------------------------------------------

    public function testIdentityAddsNothingWhenGitKnowsWhoCommits(): void
    {
        $dir = $this->workspace . '/depot';
        $this->initRepository($dir);

        self::assertSame([], (new GitRunner())->identity($dir));
    }

    public function testIdentityFallsBackToMergitWhenGitKnowsNobody(): void
    {
        // Cas concret : serveur où git n'a jamais été configuré. Sans repli, git refuse tout commit
        // (« Please tell me who you are ») et la simulation s'arrêterait là.
        $dir    = $this->workspace . '/prod';
        $runner = new GitRunner();
        $runner->initRepository($dir);
        $this->setGitConfiguration(['user.useConfigOnly' => 'true'], isolated: true);

        $identity = $runner->identity($dir);
        $tree     = $runner->mustRun(['write-tree'], $dir, 'Arbre vide impossible.');
        $commit   = $runner->mustRun(['commit-tree', $tree, '-m', 'Simulation'], $dir, 'Commit impossible.', $identity);

        self::assertNotSame([], $identity);
        self::assertSame('prod-mergit <mergit@localhost>', trim($this->git(['log', '-1', '--format=%cn <%ce>', $commit], $dir)->getOutput()));
    }

    // -------------------------------------------------------------------------

    /**
     * Impose des réglages git le temps du test, par l'environnement (rien n'est écrit dans la configuration du poste).
     *
     * @param array<string, string> $settings Réglages, ex. ['init.defaultBranch' => 'master'].
     * @param bool $isolated True pour ignorer aussi la configuration globale et système, ainsi que toute identité héritée.
     */
    private function setGitConfiguration(array $settings, bool $isolated = false): void
    {
        $this->setEnvironmentVariable('GIT_CONFIG_COUNT', (string) \count($settings));
        foreach (array_keys($settings) as $n => $key) {
            $this->setEnvironmentVariable("GIT_CONFIG_KEY_{$n}", $key);
            $this->setEnvironmentVariable("GIT_CONFIG_VALUE_{$n}", $settings[$key]);
        }

        if (!$isolated) {
            return;
        }

        $this->setEnvironmentVariable('GIT_CONFIG_GLOBAL', $this->writeFile($this->workspace, 'gitconfig-vide', ''));
        $this->setEnvironmentVariable('GIT_CONFIG_NOSYSTEM', '1');
        foreach (['GIT_AUTHOR_NAME', 'GIT_AUTHOR_EMAIL', 'GIT_COMMITTER_NAME', 'GIT_COMMITTER_EMAIL', 'EMAIL'] as $name) {
            $this->setEnvironmentVariable($name, null);
        }
    }

    /** Lance « git --version » avec la verbosité donnée et renvoie ce qui a été affiché. */
    private function runVersionWith(int $verbosity): string
    {
        $output = new BufferedOutput($verbosity);
        $runner = new GitRunner();
        $runner->useOutput($output);
        $runner->run(['--version'], $this->workspace);

        return $output->fetch();
    }

    /** Crée un faux exécutable git qui affiche la ligne donnée, quel que soit l'argument. */
    private function fakeGit(string $versionLine): string
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            // cmd.exe exige des « \ » dans le chemin d'un exécutable non entouré de guillemets.
            return str_replace('/', '\\', $this->writeFile($this->workspace, 'fake-git.bat', "@echo {$versionLine}\r\n"));
        }

        $path = $this->writeFile($this->workspace, 'fake-git', "#!/bin/sh\necho '{$versionLine}'\n");
        chmod($path, 0o755);

        return $path;
    }
}
