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

use Clchevrin\ProdMergit\Command\GitAuditCommand;
use Clchevrin\ProdMergit\Command\GitCheckCommand;
use Clchevrin\ProdMergit\Command\GitLogCommand;
use Clchevrin\ProdMergit\Command\GitMergeCommand;
use Clchevrin\ProdMergit\Command\GitRollbackCommand;
use Clchevrin\ProdMergit\ProdMergitBundle;
use Clchevrin\ProdMergit\Service\ProdHistory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Essais de casse : quelque chose est supprimé ou abîmé hors de mergit, puis une livraison est faite.
 *
 * Point de départ de chaque essai : une prod installée (v1), mise à jour (v2), avec la vie d'un vrai serveur (un correctif
 * à chaud, un .env.local, un document déposé). La livraison v3 modifie une ligne, ajoute un fichier et en supprime un.
 * Trois issues sont admises : mergit s'en remet seul, il s'arrête en disant quoi faire, ou il passe par des conflits.
 * Jamais : écraser le correctif du serveur, perdre un fichier en silence, ou faire entrer vendor/ ou .env.local dans git.
 */
#[CoversClass(ProdHistory::class)]
#[Group('casse')]
final class BrokenEnvironmentTest extends GitWorkspaceTestCase
{
    private const YES = ['o', 'o', 'o', 'o', 'o', 'o', 'o', 'o'];

    /** Copie du point de départ, gardée d'un essai à l'autre. */
    private static ?string $model = null;

    private string $source;
    private string $relay;
    private string $prod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = str_replace('\\', '/', realpath($this->workspace) ?: $this->workspace);
        $this->source    = $this->workspace . '/b';
        $this->relay     = $this->workspace . '/relais';
        $this->prod      = $this->workspace . '/site/prod';
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', $this->relay);
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', $this->prod);

        // Le point de départ demande deux livraisons complètes : construit une fois, il est recopié pour chaque essai.
        if (null === self::$model) {
            $this->buildServer();
            self::$model = $this->workspace . '-modele';
            $this->filesystem->mirror($this->workspace, self::$model);
        } else {
            $this->filesystem->mirror(self::$model, $this->workspace);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (null !== self::$model) {
            self::delete(self::$model);
            self::$model = null;
        }
    }

    private function buildServer(): void
    {
        foreach ([
            '.gitignore'          => "/var/\n/vendor/\n/.env.local\n",
            'composer.lock'       => "{\"v\": 1}\n",
            'vendor/autoload.php' => "<?php // v1\n",
            'src/App.php'         => self::lines(),
            'src/Stable.php'      => "stable\n",
            'src/Obsolete.php'    => "obsolète\n",
            'config/a.yaml'       => self::lines(),
        ] as $path => $content) {
            $this->writeFile($this->source, $path, $content);
        }
        $this->deliver();

        $this->writeFile($this->source, 'src/App.php', self::lines([1 => 'ligne 1 v2']));
        $this->writeFile($this->source, 'composer.lock', "{\"v\": 2}\n");
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v2\n");
        $this->deliver();

        $this->writeFile($this->prod, 'config/a.yaml', self::lines([10 => 'ligne 10 corrigée en prod']));
        $this->writeFile($this->prod, '.env.local', "APP_SECRET=prod\n");
        $this->writeFile($this->prod, 'public/doc.pdf', 'pdf');
    }

    /** @return iterable<string, array{list<string>}> Chemins supprimés, relatifs au dossier de l'essai ; « = » vide le fichier ou le dossier au lieu de le supprimer. */
    public static function recoverable(): iterable
    {
        yield '.git de la prod'                  => [['site/prod/.git']];
        yield '.git du dossier décompressé'      => [['b/.git']];
        yield 'relais'                           => [['relais']];
        yield 'relais vidé'                      => [['=relais']];
        yield 'relais et .git de la prod'        => [['relais', 'site/prod/.git']];
        yield 'tous les git'                     => [['relais', 'site/prod/.git', 'b/.git']];
        yield '.gitignore de la prod'            => [['site/prod/.gitignore']];
        yield '.git et .gitignore de la prod'    => [['site/prod/.git', 'site/prod/.gitignore']];
        yield 'fichier de la prod'               => [['site/prod/src/Stable.php']];
        yield 'vendor/ de la prod'               => [['site/prod/vendor']];
        yield 'vendor/ vidé, archives abîmées'   => [['=site/prod/vendor', '=site/prod/.mergit/deps/vendor-*.zip']];
        yield 'archives et registre de la prod'  => [['site/prod/.mergit']];
    }

    /** @param list<string> $broken */
    #[DataProvider('recoverable')]
    public function testTheNextDeliveryGoesThroughAsIfNothingHadHappened(array $broken): void
    {
        $this->break($broken);
        $this->nextVersion();

        $tester = $this->deliver();

        self::assertStringNotContainsString('en conflit.', $tester->getDisplay(), $tester->getDisplay());
        self::assertSame(self::lines([1 => 'ligne 1 v2', 5 => 'ligne 5 v3']), $this->inProd('src/App.php'));
        self::assertSame("nouveau\n", $this->inProd('src/Nouveau.php'));
        self::assertFileDoesNotExist($this->prod . '/src/Obsolete.php');
        self::assertSame("stable\n", $this->inProd('src/Stable.php'));
        self::assertSame("<?php // v2\n", $this->inProd('vendor/autoload.php'));
        self::assertFileExists($this->prod . '/.gitignore');
        $this->assertTheServerIsRespected();

        self::assertStringContainsString("déjà à l'état de cette livraison", $this->deliver()->getDisplay());
        self::assertSame(Command::SUCCESS, $this->launch(GitCheckCommand::class)->getStatusCode());
    }

    /** @return iterable<string, array{list<string>, string}> Chemins supprimés ou vidés, et ce que le message doit dire. */
    public static function damaged(): iterable
    {
        yield 'relais sans HEAD'        => [['relais/HEAD'], 'Renommez ce dossier, puis relancez'];
        yield 'relais sans contenu'     => [['=relais/objects'], 'Renommez ce dossier, puis relancez'];
        yield '.git de la prod vide'    => [['=site/prod/.git'], 'Déplacez-le hors du site'];
        yield '.git de la prod troué'   => [['=site/prod/.git/objects'], 'Déplacez-le hors du site'];
        yield '.git décompressé vide'   => [['=b/.git'], 'Supprimez-le, puis relancez'];
    }

    /** @param list<string> $broken */
    #[DataProvider('damaged')]
    public function testADamagedRepositoryStopsEverythingAndTheMessageSaysWhatToDo(array $broken, string $advice): void
    {
        $this->break($broken);
        $this->nextVersion();

        $merge = $this->launch(GitMergeCommand::class, self::YES);

        self::assertSame(Command::FAILURE, $merge->getStatusCode());
        self::assertStringContainsString($advice, self::oneLine($merge));
        self::assertSame(self::lines([1 => 'ligne 1 v2']), $this->inProd('src/App.php'), 'Rien n’est appliqué.');
        self::assertSame(Command::FAILURE, $this->launch(GitCheckCommand::class)->getStatusCode(), 'mergit:check le dit aussi, avant la livraison.');
    }

    public function testTheFoldersOfAnotherAccountAreAllowedWhenAskedAndOnlyOnce(): void
    {
        // Un collègue a installé la prod et le relais avec son compte ; cette livraison part d'un autre.
        $this->nextVersion();
        $this->workFromAnotherAccount($this->source);

        $check = $this->launch(GitCheckCommand::class);
        self::assertSame(2, substr_count(self::oneLine($check), "✗ Git refuse de travailler dans ce dossier, parce qu'il appartient à un autre compte"), $check->getDisplay());
        self::assertStringNotContainsString('Autoriser git', $check->getDisplay(), 'mergit:check ne modifie rien : il ne demande rien.');

        $refused = $this->launch(GitMergeCommand::class, ['n']);
        self::assertSame(Command::FAILURE, $refused->getStatusCode());
        self::assertSame([$this->source], $this->allowedFolders());
        self::assertSame(self::lines([1 => 'ligne 1 v2']), $this->inProd('src/App.php'), 'Rien n’est appliqué.');

        $accepted = $this->launch(GitMergeCommand::class, ['o', 'o', ...self::YES]);
        self::assertSame(Command::SUCCESS, $accepted->getStatusCode(), $accepted->getDisplay());
        self::assertSame(2, substr_count($accepted->getDisplay(), 'Autoriser git'), 'Une question par dossier.');
        self::assertSame([$this->source, $this->prod, $this->relay], $this->allowedFolders());
        $this->assertTheServerIsRespected();

        self::assertStringNotContainsString('Autoriser git', $this->launch(GitLogCommand::class)->getDisplay());
    }

    /** @return iterable<string, array{class-string<Command>}> */
    public static function launchedFromTheProd(): iterable
    {
        yield 'mergit:log'      => [GitLogCommand::class];
        yield 'mergit:audit'    => [GitAuditCommand::class];
        yield 'mergit:rollback' => [GitRollbackCommand::class];
    }

    /** @param class-string<Command> $class */
    #[DataProvider('launchedFromTheProd')]
    public function testFromTheProdOfAnotherAccountTheCommandAsksFirst(string $class): void
    {
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', null);
        $this->workFromAnotherAccount();

        $refused = $this->launch($class, ['n'], $this->prod);

        self::assertSame(Command::FAILURE, $refused->getStatusCode(), $refused->getDisplay());
        self::assertSame(1, substr_count($refused->getDisplay(), 'Autoriser git'));
        self::assertStringContainsString("Git n'est pas autorisé à travailler dans ce dossier", self::oneLine($refused));
    }

    /** @return iterable<string, array{list<string>, string}> Ce qui est supprimé ou vidé, et le dossier qui reste alors sans dépôt. */
    public static function withoutRepository(): iterable
    {
        yield 'prod vide'                      => [['=site/prod'], 'site/prod'];
        yield 'site en place, sans historique' => [['site/prod/.git', 'site/prod/.mergit'], 'site/prod'];
        yield 'relais vide'                    => [['=relais'], 'relais'];
    }

    /** @param list<string> $broken */
    #[DataProvider('withoutRepository')]
    public function testNothingIsLeftInAFolderOfAnotherAccountWhenItIsRefused(array $broken, string $folder): void
    {
        $this->break($broken);
        $this->nextVersion();
        $folder = "{$this->workspace}/{$folder}";
        $this->workFromAnotherAccount(...array_diff([$this->source, $this->relay, $this->prod], [$folder]));
        $before = scandir($folder);

        $refused = $this->launch(GitMergeCommand::class, ['n']);
        self::assertSame(Command::FAILURE, $refused->getStatusCode(), $refused->getDisplay());
        self::assertSame($before, scandir($folder));

        $accepted = $this->launch(GitMergeCommand::class, self::YES);
        self::assertSame(Command::SUCCESS, $accepted->getStatusCode(), $accepted->getDisplay());
        self::assertSame(1, substr_count($accepted->getDisplay(), 'Autoriser git'));
    }

    public function testAnEmptyGitFolderNeverReachesTheRepositoryAround(): void
    {
        // Le dossier qui contient la prod est lui-même un dépôt : avec un .git vide, git remonterait jusqu'à lui.
        $around = $this->workspace . '/site';
        $this->initRepository($around);
        $this->commitChanges($around, ['autre-site.txt' => "autre\n"], 'Autre site');
        $this->break(['=site/prod/.git']);
        $this->nextVersion();

        $this->launch(GitMergeCommand::class, self::YES);
        $this->launch(GitRollbackCommand::class, self::YES);

        self::assertSame('1', trim($this->git(['rev-list', '--count', 'HEAD'], $around)->getOutput()));
        self::assertSame('', trim($this->git(['diff', '--cached', '--name-only'], $around)->getOutput()));
    }

    public function testAnInterruptedGitCommandIsExplained(): void
    {
        $this->writeFile($this->prod, '.git/index.lock', '');
        $this->nextVersion();

        $merge = $this->launch(GitMergeCommand::class, self::YES);

        self::assertSame(Command::FAILURE, $merge->getStatusCode());
        self::assertStringContainsString('supprimez ce fichier, puis relancez', self::oneLine($merge));
        self::assertStringContainsString('a laissé un verrou', self::oneLine($this->launch(GitCheckCommand::class)));
    }

    public function testWithoutAnyTraceLeftTheHistoryStartsOverAndConflictsProtectTheServer(): void
    {
        $this->break(['relais', 'site/prod/.git', 'site/prod/.mergit', 'b/.git']);
        $this->nextVersion();

        $tester = $this->launch(GitMergeCommand::class, self::YES);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('2 fichier(s) en conflit', self::oneLine($tester));
        self::assertStringContainsString('ligne 10 corrigée en prod', $this->inProd('config/a.yaml'));
        self::assertStringContainsString('<<<<<<<', $this->inProd('config/a.yaml'));
        self::assertFileDoesNotExist($this->prod . '/vendor/vendor');
        self::assertSame("APP_SECRET=prod\n", $this->inProd('.env.local'));
    }

    public function testAGitDeletedInTheMiddleOfAConflictDoesNotDeliverTheMarkers(): void
    {
        // Même ligne corrigée en prod et en dév : conflit. Puis le .git de la prod est supprimé au lieu d'arbitrer.
        $this->writeFile($this->source, 'config/a.yaml', self::lines([10 => 'ligne 10 v3']));
        $this->launch(GitMergeCommand::class, self::YES);
        self::assertStringContainsString('<<<<<<<', $this->inProd('config/a.yaml'));
        $this->break(['site/prod/.git']);

        $tester = $this->launch(GitMergeCommand::class, self::YES);

        self::assertStringContainsString('en conflit', self::oneLine($tester));
        self::assertTrue($this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'], $this->prod)->isSuccessful(), 'La fusion attend un arbitrage, elle ne se termine pas toute seule.');
    }

    public function testAfterARollbackTheDeletedHistoryRestartsFromTheRightDelivery(): void
    {
        // Retour en v1, puis .git supprimé. Repartir de la v2 ferait croire que le serveur a choisi de rester en v1.
        $this->launch(GitRollbackCommand::class, self::YES);
        self::assertSame(self::lines(), $this->inProd('src/App.php'));
        $this->break(['site/prod/.git']);
        $this->nextVersion();

        $this->deliver();

        self::assertSame(self::lines([1 => 'ligne 1 v2', 5 => 'ligne 5 v3']), $this->inProd('src/App.php'));
        self::assertFileDoesNotExist($this->prod . '/src/Obsolete.php');
        self::assertSame("APP_SECRET=prod\n", $this->inProd('.env.local'));
    }

    public function testAProtectedFileStaysProtectedOnceTheHistoryIsGone(): void
    {
        // En dév, le .gitignore oublie .env.local. Réponse « non » : la prod garde le sien, même sans .git ni relais à la livraison suivante.
        $this->writeFile($this->source, '.gitignore', "/var/\n/vendor/\n");
        $this->writeFile($this->source, '.env.local', "APP_SECRET=poste\n");
        $refused = $this->launch(GitMergeCommand::class, ['n', ...self::YES]);
        self::assertSame(Command::SUCCESS, $refused->getStatusCode(), $refused->getDisplay());
        $this->break(['relais', 'site/prod/.git']);
        $this->writeFile($this->source, '.env.local', "APP_SECRET=poste-2\n");
        $this->nextVersion();

        $next = $this->deliver();

        self::assertStringNotContainsString('en conflit.', $next->getDisplay());
        self::assertStringNotContainsString('Est-ce volontaire', $next->getDisplay());
        self::assertSame(self::lines([1 => 'ligne 1 v2', 5 => 'ligne 5 v3']), $this->inProd('src/App.php'));
        $this->assertTheServerIsRespected();
    }

    public function testFilesErasedOnPurposeStayErased(): void
    {
        $this->break(['site/prod/src/Stable.php']);

        $tester = $this->launch(GitMergeCommand::class, ['n']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Absents de la prod', $tester->getDisplay());
        self::assertFileDoesNotExist($this->prod . '/src/Stable.php');
        self::assertStringContainsString('1 fichier(s) de la dernière livraison effacé(s)', self::oneLine($this->launch(GitCheckCommand::class)));

        // Même livraison, réponse oui : le fichier revient, sans autre fusion.
        self::assertStringContainsString('Prod complétée', $this->launch(GitMergeCommand::class, self::YES)->getDisplay());
        self::assertSame("stable\n", $this->inProd('src/Stable.php'));
    }

    public function testAnotherGitInTheArchiveIsAQuestionNotADeadEnd(): void
    {
        // Projet de dév versionné, livré, puis .git recréé : le commit de la dernière livraison n'existe plus nulle part.
        $this->recreateDevGit('v2b');
        $this->writeFile($this->source, 'src/App.php', self::lines([1 => 'ligne 1 v2b']));
        $this->commitAll($this->source, 'v2b');
        $this->deliver();
        $this->nextVersion();
        $this->recreateDevGit('projet repris');

        $refused = $this->launch(GitMergeCommand::class, ['n']);
        self::assertStringContainsString('Livraison abandonnée', $refused->getDisplay());
        self::assertSame(self::lines([1 => 'ligne 1 v2b']), $this->inProd('src/App.php'));

        $this->deliver();
        self::assertSame(self::lines([1 => 'ligne 1 v2', 5 => 'ligne 5 v3']), $this->inProd('src/App.php'));
    }

    public function testTheLastDeliveryIsQuotedAsItWasWritten(): void
    {
        // Titre de livraison avec des chevrons, puis .git de la prod supprimé : la note qui nomme la dernière livraison
        // l'échappait une seconde fois, et Symfony (7.4.27 et plus) affiche alors « \<contact\> ».
        $this->setEnvironmentVariable('COLUMNS', '120');
        $this->nextVersion();
        $delivered = $this->launch(GitMergeCommand::class, self::YES, options: ['--message' => 'Formulaire <contact>']);
        self::assertSame(Command::SUCCESS, $delivered->getStatusCode(), $delivered->getDisplay());
        $this->break(['site/prod/.git']);
        $this->writeFile($this->source, 'src/Nouveau.php', "nouveau v4\n");

        $display = $this->launch(GitMergeCommand::class, ['n'])->getDisplay();

        self::assertStringContainsString('sa dernière livraison est connue', $display);
        self::assertStringContainsString('Formulaire <contact>', $display);
        self::assertStringNotContainsString('\\<', $display);
    }

    // -------------------------------------------------------------------------

    /** Le correctif fait sur le serveur, sa configuration et ses documents sont intacts, et rien d'indésirable n'est suivi par git. */
    private function assertTheServerIsRespected(): void
    {
        self::assertSame(self::lines([10 => 'ligne 10 corrigée en prod']), $this->inProd('config/a.yaml'));
        self::assertSame("APP_SECRET=prod\n", $this->inProd('.env.local'));
        self::assertSame('pdf', $this->inProd('public/doc.pdf'));
        self::assertDoesNotMatchRegularExpression('#^(vendor/|var/|\.mergit/|\.env\.local)#m', $this->git(['ls-files'], $this->prod)->getOutput());
    }

    /** Livraison suivante, en dév seulement : une ligne modifiée, un ajout, une suppression. */
    private function nextVersion(): void
    {
        $this->writeFile($this->source, 'src/App.php', self::lines([1 => 'ligne 1 v2', 5 => 'ligne 5 v3']));
        $this->writeFile($this->source, 'src/Nouveau.php', "nouveau\n");
        $this->filesystem->remove($this->source . '/src/Obsolete.php');
    }

    /** @param list<string> $paths */
    private function break(array $paths): void
    {
        foreach ($paths as $path) {
            foreach (glob($this->workspace . '/' . ltrim($path, '=')) ?: [] as $target) {
                $isDir = is_dir($target);
                if (str_starts_with($path, '=') && !$isDir) {
                    file_put_contents($target, '');

                    continue;
                }
                self::delete($target);
                if (str_starts_with($path, '=')) {
                    $this->filesystem->mkdir($target);
                }
            }
        }
    }

    private function recreateDevGit(string $message): void
    {
        self::delete($this->source . '/.git');
        $this->initRepository($this->source);
        $this->commitAll($this->source, $message);
    }

    /** Git laisse des fichiers en lecture seule, que Windows refuse de supprimer. */
    private static function delete(string $path): void
    {
        if (is_dir($path)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
                \assert($file instanceof \SplFileInfo);
                @chmod($file->getPathname(), 0o777);
            }
        }
        (new Filesystem())->remove($path);
    }

    private function inProd(string $path): string { return str_replace("\r\n", "\n", (string) file_get_contents("{$this->prod}/{$path}")); }

    /** Livraison acceptée de bout en bout. */
    private function deliver(): CommandTester
    {
        $tester = $this->launch(GitMergeCommand::class, self::YES);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        return $tester;
    }

    /**
     * Lance une commande construite par le conteneur, comme dans une vraie application.
     *
     * @param class-string<Command> $class
     * @param list<string> $inputs
     * @param string|null $from Dossier d'où elle est lancée ; null = le dossier décompressé.
     * @param array<string, string> $options Options de la commande (« --message » => …).
     */
    private function launch(string $class, array $inputs = [], ?string $from = null, array $options = []): CommandTester
    {
        $extension = (new ProdMergitBundle())->getContainerExtension();
        self::assertNotNull($extension);
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', $this->workspace);
        $container->setParameter('kernel.project_dir', $from ?? $this->source);
        $container->setParameter('kernel.logs_dir', ($from ?? $this->source) . '/var/log');
        $extension->load([], $container);
        $container->getDefinition($class)->setPublic(true);
        $container->compile();
        $command = $container->get($class);
        self::assertInstanceOf(Command::class, $command);

        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $tester->execute($options, ['interactive' => true]);

        return $tester;
    }

    private static function oneLine(CommandTester $tester): string { return (string) preg_replace('/\s+/', ' ', $tester->getDisplay()); }

    /** @param array<int, string> $changes Lignes remplacées, parmi douze. */
    private static function lines(array $changes = []): string
    {
        return implode('', array_map(static fn (int $n): string => ($changes[$n] ?? "ligne {$n}") . "\n", range(1, 12)));
    }
}
