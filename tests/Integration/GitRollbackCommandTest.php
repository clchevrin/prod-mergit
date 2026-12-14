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

use Clchevrin\ProdMergit\Command\GitRollbackCommand;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\ProdConsole;
use Clchevrin\ProdMergit\Service\ProdMerger;
use Clchevrin\ProdMergit\Service\ProdRollback;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * mergit:rollback : retour à l'état d'avant le dernier déploiement, dépendances comprises, et « --annuler ».
 */
#[CoversClass(GitRollbackCommand::class)]
#[CoversClass(ProdRollback::class)]
final class GitRollbackCommandTest extends GitWorkspaceTestCase
{
    private string $prod;

    /** Commit d'avant le déploiement. */
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prod = $this->workspace . '/prod';
        $this->initRepository($this->prod);
        $this->commitChanges($this->prod, ['.gitignore' => "/vendor/\n", 'src/App.php' => "v1\n", 'composer.lock' => self::lock('v1')], 'Baseline prod');
        $this->markAsProd($this->prod);
        $this->base = $this->head();
    }

    public function testWithoutDeploymentThereIsNothingToRollBack(): void
    {
        $tester = $this->rollback();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Aucun déploiement à annuler', $tester->getDisplay());
    }

    public function testAMergeInProgressMustBeSettledFirst(): void
    {
        $this->git(['checkout', '--quiet', '-b', 'livraison'], $this->prod);
        $this->commitChanges($this->prod, ['src/App.php' => "v2\n"], 'Livraison');
        $this->git(['checkout', '--quiet', 'main'], $this->prod);
        $this->commitChanges($this->prod, ['src/App.php' => "v1 corrigé\n"], 'Correctif prod');
        $this->git(['merge', '--no-commit', '--no-ff', 'livraison'], $this->prod);

        $tester = $this->rollback();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Une fusion est en cours', $tester->getDisplay());
    }

    public function testWithoutAYesNothingChanges(): void
    {
        $deployment = $this->deploy();

        $tester = $this->rollback([], [], interactive: false);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString("Rien n'a été modifié", $tester->getDisplay());
        self::assertSame($deployment, $this->head());
    }

    public function testItReturnsBeforeTheLastDeploymentAndCanBeUndone(): void
    {
        // Après le déploiement : un correctif à chaud sur App.php, et un document déposé par un agent.
        $this->deploy();
        $this->writeFile($this->prod, 'src/App.php', "v2 corrigé à chaud\n");
        $this->writeFile($this->prod, 'public/documents/arrete-2026-118.pdf', 'pdf');

        $tester = $this->rollback([], ['o']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame($this->base, $this->head());
        self::assertSame("v1\n", self::text($this->prod . '/src/App.php'));
        self::assertFileDoesNotExist($this->prod . '/src/Export.php');
        self::assertFileExists($this->prod . '/public/documents/arrete-2026-118.pdf', 'Un fichier non suivi ne doit jamais être touché.');
        $tag = $this->tag(ProdRollback::TAG_PREFIX);
        self::assertStringStartsWith('Delta prod ', trim($this->git(['log', '-1', '--format=%s', $tag], $this->prod)->getOutput()), 'Le correctif à chaud est gardé par le tag.');

        // Retour sur le rollback : le correctif à chaud revient.
        $undo = $this->rollback(['--annuler' => true], ['o']);

        self::assertSame(Command::SUCCESS, $undo->getStatusCode(), $undo->getDisplay());
        self::assertSame(trim($this->git(['rev-parse', "{$tag}^{commit}"], $this->prod)->getOutput()), $this->head());
        self::assertSame("v2 corrigé à chaud\n", self::text($this->prod . '/src/App.php'));
        self::assertFileExists($this->prod . '/src/Export.php');
        self::assertNotSame('', $this->tag(ProdRollback::UNDO_TAG_PREFIX));

        self::assertStringContainsString("déjà à l'état du tag", $this->rollback(['--annuler' => true])->getDisplay());
    }

    public function testDependenciesFollowTheCode(): void
    {
        // vendor/ v1 mis en place par mergit, puis déploiement v2 avec son vendor/.
        $store = new DependencyStore(new GitRunner());
        $store->install($this->prod, $store->plan($this->prod, 'HEAD', $this->source('b1', 'v1'))[0]);
        $this->deploy();
        $store->install($this->prod, $store->plan($this->prod, 'HEAD', $this->source('b2', 'v2'))[0]);

        $tester = $this->rollback([], ['o']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Restauration de vendor/', $tester->getDisplay());
        self::assertSame("<?php // v1\n", file_get_contents($this->prod . '/vendor/autoload.php'));
    }

    public function testAMissingDependencyVersionLetsYouChoose(): void
    {
        // vendor/ v2 mis en place après le déploiement ; la version v1 n'a jamais été archivée.
        $deployment = $this->deploy();
        $store      = new DependencyStore(new GitRunner());
        $store->install($this->prod, $store->plan($this->prod, 'HEAD', $this->source('b2', 'v2'))[0]);

        // Entrée : réponse par défaut, le rollback est annulé.
        $cancelled = $this->rollback([], ['o', '']);

        self::assertStringContainsString('Rollback annulé', $cancelled->getDisplay());
        self::assertSame($deployment, $this->head());

        // Second choix : le code revient, vendor/ reste en v2.
        $kept = $this->rollback([], ['o', '1']);

        self::assertSame(Command::SUCCESS, $kept->getStatusCode(), $kept->getDisplay());
        self::assertSame($this->base, $this->head());
        self::assertStringContainsString('gardé dans sa version actuelle', $kept->getDisplay());
        self::assertSame("<?php // v2\n", file_get_contents($this->prod . '/vendor/autoload.php'));
    }

    // -------------------------------------------------------------------------

    /**
     * Lance mergit:rollback depuis la prod.
     *
     * @param array<string, mixed> $options
     * @param list<string> $inputs Réponses aux questions, dans l'ordre.
     */
    private function rollback(array $options = [], array $inputs = [], bool $interactive = true): CommandTester
    {
        $git     = new GitRunner();
        $command = new GitRollbackCommand(
            $git,
            new MergitContext($this->prod),
            new ProdMerger($git),
            new ProdRollback($git),
            new DependencyStore($git),
            new ProdConsole($git),
        );

        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $tester->execute($options, ['interactive' => $interactive]);

        return $tester;
    }

    /** Déploiement v2 fusionné comme le fait mergit:merge ; renvoie le commit de fusion. */
    private function deploy(): string
    {
        $this->git(['checkout', '--quiet', '-b', 'livraison'], $this->prod);
        $this->commitChanges($this->prod, ['src/App.php' => "v2\n", 'src/Export.php' => "export\n", 'composer.lock' => self::lock('v2')], 'Livraison v2');
        $this->git(['checkout', '--quiet', 'main'], $this->prod);
        $this->git(['merge', '--no-ff', '-m', 'Déploiement 2026-12-08 09:00 — v2', 'livraison'], $this->prod);

        return $this->head();
    }

    /** Dossier décompressé avec le composer.lock et le vendor/ d'une version. */
    private function source(string $name, string $version): string
    {
        $dir = $this->workspace . '/' . $name;
        $this->initRepository($dir);
        $this->writeFile($dir, 'composer.lock', self::lock($version));
        $this->writeFile($dir, 'vendor/autoload.php', "<?php // {$version}\n");

        return $dir;
    }

    /** @return string Dernier tag de ce préfixe, chaîne vide s'il n'y en a pas. */
    private function tag(string $prefix): string
    {
        return trim($this->git(['for-each-ref', '--sort=-refname', '--count=1', '--format=%(refname:short)', "refs/tags/{$prefix}*"], $this->prod)->getOutput());
    }

    private function head(): string { return trim($this->git(['rev-parse', 'HEAD'], $this->prod)->getOutput()); }

    private static function lock(string $version): string { return "{\"packages\": [\"{$version}\"]}\n"; }

    /** Contenu d'un fichier, fins de ligne ramenées à « \n » (git peut les convertir à l'extraction sous Windows). */
    private static function text(string $path): string { return str_replace("\r\n", "\n", (string) file_get_contents($path)); }
}
