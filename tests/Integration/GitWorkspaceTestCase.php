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

use Clchevrin\ProdMergit\Service\ProdMerger;
use Clchevrin\ProdMergit\Tests\Fixture\ManagesEnvironment;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Socle des tests d'intégration : de vrais dépôts git dans un dossier temporaire.
 *
 * Ces commandes n'ont d'intérêt que dans leur interaction avec git. Les simuler par
 * des doublures reviendrait à tester la doublure : on préfère payer le coût de vrais
 * dépôts, créés et détruits à chaque test.
 */
abstract class GitWorkspaceTestCase extends TestCase
{
    use ManagesEnvironment;

    protected string $workspace;
    protected Filesystem $filesystem;

    /** @var list<string> Liens à retirer avant le dossier de test : Filesystem::remove() échoue sur une jonction Windows. */
    private array $links = [];

    protected function setUp(): void
    {
        if (!self::gitIsAvailable()) {
            self::markTestSkipped('git est introuvable dans le PATH.');
        }

        $this->filesystem = new Filesystem();
        $this->workspace  = str_replace(
            '\\',
            '/',
            sys_get_temp_dir() . '/prod-mergit-it-' . bin2hex(random_bytes(6)),
        );
        $this->filesystem->mkdir($this->workspace);

        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', null);
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', null);
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironmentVariables();
        foreach ($this->links as $link) {
            '\\' === \DIRECTORY_SEPARATOR ? @rmdir($link) : @unlink($link);
        }

        // Git laisse des fichiers en lecture seule dans .git/objects : sous Windows
        // ils bloquent la suppression tant qu'on ne rétablit pas les droits.
        $this->forceWritable($this->workspace);
        $this->filesystem->remove($this->workspace);
    }

    /**
     * Crée un dépôt git exploitable : identité locale et branche « main ».
     *
     * L'identité est posée en configuration locale plutôt que globale pour ne rien
     * modifier sur la machine qui exécute la suite.
     */
    protected function initRepository(string $dir): void
    {
        $this->filesystem->mkdir($dir);
        $this->git(['init'], $dir);
        $this->git(['symbolic-ref', 'HEAD', 'refs/heads/main'], $dir);
        $this->git(['config', 'user.name', 'prod-mergit tests'], $dir);
        $this->git(['config', 'user.email', 'tests@example.invalid'], $dir);
        $this->git(['config', 'commit.gpgsign', 'false'], $dir);
    }

    /**
     * Écrit un fichier (en créant l'arborescence) puis renvoie son chemin absolu.
     */
    protected function writeFile(string $dir, string $relativePath, string $contents): string
    {
        $path = $dir . '/' . $relativePath;
        $this->filesystem->mkdir(\dirname($path));
        file_put_contents($path, $contents);

        return $path;
    }

    /** Crée un lien vers un dossier comme le fait Composer pour un dépôt « path » : jonction sous Windows, lien symbolique ailleurs. */
    protected function linkFolder(string $target, string $link): void
    {
        $this->filesystem->mkdir(\dirname($link));
        '\\' === \DIRECTORY_SEPARATOR
            ? exec(sprintf('mklink /J "%s" "%s"', str_replace('/', '\\', $link), str_replace('/', '\\', $target)))
            : symlink($target, $link);
        $this->links[] = $link;
    }

    /**
     * Indexe et commite tout le contenu d'un dépôt.
     */
    protected function commitAll(string $dir, string $message): void
    {
        $this->git(['add', '-A'], $dir);
        $this->git(['commit', '-m', $message], $dir);
    }

    /**
     * Monte une prod (« main ») et une livraison (« livraison ») depuis une base commune, puis lance la fusion sans commit.
     *
     * @param array<string, string>      $base Fichiers de la base commune.
     * @param array<string, string|null> $prod Changements côté prod (null = suppression).
     * @param array<string, string|null> $dev  Changements côté livraison (null = suppression).
     *
     * @return string Dossier de la prod, fusion en cours.
     */
    protected function conflictingMerge(array $base, array $prod, array $dev, string $name = 'prod'): string
    {
        $dir = $this->workspace . '/' . $name;
        $this->initRepository($dir);
        $this->commitChanges($dir, $base, 'Base commune');
        $this->git(['checkout', '--quiet', '-b', 'livraison'], $dir);
        $this->commitChanges($dir, $dev, 'Livraison');
        $this->git(['checkout', '--quiet', 'main'], $dir);
        $this->commitChanges($dir, $prod, 'Correctif prod');
        $this->git(['merge', '--no-commit', '--no-ff', 'livraison'], $dir);
        $this->markAsProd($dir);

        return $dir;
    }

    /** Marque un dépôt comme prod déployée par mergit, comme le font l'installation, la Baseline et la fusion. */
    protected function markAsProd(string $dir): void { $this->git(['config', '--local', ProdMerger::PROD_MARK, 'true'], $dir); }

    /**
     * Écrit ou supprime des fichiers, puis commite le tout.
     *
     * @param array<string, string|null> $changes Contenu par chemin, null pour supprimer.
     */
    protected function commitChanges(string $dir, array $changes, string $message): void
    {
        foreach ($changes as $path => $contents) {
            null === $contents ? $this->filesystem->remove("{$dir}/{$path}") : $this->writeFile($dir, $path, $contents);
        }
        $this->commitAll($dir, $message);
    }

    /**
     * Fait croire à git que tous les dépôts ont été créés par un autre compte, sauf ceux-ci.
     *
     * La configuration git du compte est remplacée par un fichier du dossier de test : les accords donnés n'en sortent pas.
     */
    protected function workFromAnotherAccount(string ...$ours): void
    {
        $lines = array_map(static fn (string $dir): string => "\tdirectory = " . str_replace('\\', '/', (string) realpath($dir)) . "\n", $ours);
        $this->setEnvironmentVariable('GIT_TEST_ASSUME_DIFFERENT_OWNER', '1');
        $this->setEnvironmentVariable('GIT_CONFIG_GLOBAL', $this->writeFile($this->workspace, 'gitconfig', "[safe]\n" . implode('', $lines)));
    }

    /** @return list<string> Dossiers que ce compte autorise git à ouvrir, après {@see self::workFromAnotherAccount()}. */
    protected function allowedFolders(): array
    {
        $list = $this->git(['config', '--file', $this->workspace . '/gitconfig', '--get-all', 'safe.directory'], $this->workspace)->getOutput();

        return array_values(array_filter(explode("\n", str_replace("\r", '', $list))));
    }

    /**
     * Exécute une commande git et échoue le test si elle ne réussit pas.
     *
     * @param list<string> $args
     */
    protected function git(array $args, string $cwd): Process
    {
        $process = new Process(['git', ...$args], $cwd);
        $process->setTimeout(60);
        $process->run();

        return $process;
    }

    /**
     * Lance une commande console et renvoie son testeur.
     *
     * @param array<string, mixed> $input
     */
    protected function runCommand(Command $command, array $input = []): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    private static function gitIsAvailable(): bool
    {
        $process = new Process(['git', '--version']);
        $process->run();

        return $process->isSuccessful();
    }

    private function forceWritable(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            \assert($item instanceof \SplFileInfo);
            @chmod($item->getPathname(), 0o777);
        }
    }
}
