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

use Clchevrin\ProdMergit\Command\GitPackCommand;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use Clchevrin\ProdMergit\Service\LineEndings;
use Clchevrin\ProdMergit\Service\MergitSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * mergit:pack : exclusions (YAML + options), --no-config, taille maximale, chemins refusés.
 */
#[CoversClass(GitPackCommand::class)]
final class GitPackCommandTest extends GitWorkspaceTestCase
{
    private string $project;
    private string $out;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = $this->workspace . '/projet';
        $this->out     = $this->workspace . '/out';

        // Appli type : code versionné, règle de fin de ligne ; cache, logs, .env.local et documents déposés ignorés par git.
        $this->initRepository($this->project);
        $this->writeFile($this->project, '.gitignore', "/var/\n/.env.local\n/public/uploads/\n/vendor/\n");
        $this->writeFile($this->project, '.gitattributes', "* text=auto eol=lf\n");
        $this->writeFile($this->project, 'src/App.php', "<?php // appli\n");
        $this->commitAll($this->project, 'Appli');
        $this->writeFile($this->project, 'var/cache/prod/container.php', "<?php // cache\n");
        $this->writeFile($this->project, 'var/log/prod.log', "journal\n");
        $this->writeFile($this->project, '.env.local', "DATABASE_URL=mysql://dev:secret@localhost/appli\n");
        $this->writeFile($this->project, 'public/uploads/arrete.pdf', 'pdf');
        $this->writeFile($this->project, 'vendor/autoload.php', "<?php // vendor\n");
    }

    public function testExclusionsOfTheConfigurationAndOfTheOptionsAddUp(): void
    {
        $tester = $this->pack(['--exclude' => ['public/uploads', 'var/cache']], new MergitSettings(exclude: ['var/cache', '.env.local']));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('var/cache, .env.local (configuration) + public/uploads (option)', $tester->getDisplay());
        $entries = $this->entries();
        self::assertContains('projet/src/App.php', $entries);
        self::assertContains('projet/var/log/prod.log', $entries);
        self::assertContains('projet/vendor/autoload.php', $entries);
        self::assertContains('projet/.git/HEAD', $entries, 'L’historique part toujours : le garde-fou en a besoin.');
        self::assertSame([], array_values(preg_grep('#^projet/(var/cache|\.env\.local|public/uploads)#', $entries) ?: []));
    }

    public function testNoConfigIgnoresTheProjectSettings(): void
    {
        $tester = $this->pack(['--no-config' => true, '--exclude' => ['var/log']], new MergitSettings(maxSize: 1, exclude: ['var/cache']));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('ignoré (--no-config)', $tester->getDisplay());
        self::assertStringContainsString('var/log (option)', $tester->getDisplay());
        self::assertContains('projet/var/cache/prod/container.php', $this->entries());
        self::assertNotContains('projet/var/log/prod.log', $this->entries());
    }

    public function testAnArchiveOverTheLimitIsDeletedAndWhatWeighsMostIsListed(): void
    {
        // Des octets aléatoires ne se compressent pas : vendor/ pèse ~200 Ko dans le zip.
        $this->writeFile($this->project, 'vendor/lourd.bin', random_bytes(200 * 1024));

        $tooBig = $this->pack(['--max-size' => '100K'], new MergitSettings(maxSize: 1024 ** 3));

        self::assertSame(Command::FAILURE, $tooBig->getStatusCode(), $tooBig->getDisplay());
        self::assertStringContainsString('taille maximale : 100.0 Ko (option)', $tooBig->getDisplay());
        self::assertStringContainsString('au-delà de la limite de 100.0 Ko (option) : elle a été supprimée', self::flat($tooBig));
        self::assertMatchesRegularExpression('#\* vendor/ — 2\d\d\.\d Ko#', $tooBig->getDisplay(), 'vendor/ en tête de liste.');
        self::assertSame([], glob($this->out . '/*.zip') ?: [], 'Une archive trop grosse ne sert à rien : elle est supprimée.');

        // Limite levée le temps d'un lancement.
        $unlimited = $this->pack(['--max-size' => '0'], new MergitSettings(maxSize: 100 * 1024));

        self::assertSame(Command::SUCCESS, $unlimited->getStatusCode(), $unlimited->getDisplay());
        self::assertCount(1, glob($this->out . '/*.zip') ?: []);
    }

    public function testTheYamlLimitAppliesWithoutOption(): void
    {
        $this->writeFile($this->project, 'vendor/lourd.bin', random_bytes(200 * 1024));

        $tester = $this->pack([], new MergitSettings(maxSize: 100 * 1024));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('(configuration)', $tester->getDisplay());
    }

    public function testOptionsWrittenWithoutValueLeaveTheYamlInCharge(): void
    {
        $this->writeFile($this->project, 'vendor/lourd.bin', random_bytes(200 * 1024));
        $yaml = new MergitSettings(maxSize: 100 * 1024, exclude: ['var/cache']);

        // « --max-size » seul (null) ou vide ('') : la limite du YAML s'applique.
        foreach ([null, '', ' '] as $value) {
            $tester = $this->pack(['--max-size' => $value], $yaml);
            self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString('taille maximale : 100.0 Ko (configuration)', $tester->getDisplay());
        }

        // « --exclude » seul ou vide : seules les exclusions du YAML comptent.
        $tester = $this->pack(['--max-size' => '0', '--exclude' => [null, '', ' ']], $yaml);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('exclusions : var/cache (configuration)', self::flat($tester));
        self::assertNotContains('projet/var/cache/prod/container.php', $this->entries());
    }

    public function testWithoutYamlNorOptionsThereIsNoLimitAndNoExclusion(): void
    {
        $tester = $this->pack(['--max-size' => null, '--exclude' => [null]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('taille maximale : aucune', self::flat($tester));
        self::assertStringContainsString('exclusions : aucune', self::flat($tester));
        self::assertContains('projet/var/cache/prod/container.php', $this->entries());
    }

    public function testThePreviousArchiveIsReplacedOnceTheNewOneIsComplete(): void
    {
        // Deux archives de ce projet, une d'un projet au nom voisin ; plus une oubliée dans un sous-dossier du projet.
        foreach (['projet-20261201-080000.zip', 'projet-20261130-173000.zip', 'projet-2-20261201-080000.zip'] as $name) {
            $this->writeFile($this->out, $name, 'zip');
        }
        $this->writeFile($this->project, 'var/transferts/projet-20261015-090000.zip', 'zip');
        $this->writeFile($this->project, 'vendor/lourd.bin', random_bytes(200 * 1024));

        // Trop grosse, la nouvelle est supprimée : les précédentes sont encore là.
        $refused = $this->pack(['--max-size' => '100K']);
        self::assertSame(Command::FAILURE, $refused->getStatusCode());
        self::assertStringContainsString('Aucune archive précédente n\'a été touchée', self::flat($refused));
        self::assertCount(3, array_diff(scandir($this->out) ?: [], ['.', '..']));

        $tester = $this->pack([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertMatchesRegularExpression('#2 archives précédentes trouvées, remplacées dès que la nouvelle sera complète: \* projet-20261130-173000\.zip — 3 o, du \d\d/.+ \* projet-20261201-080000\.zip — #u', self::flat($tester));
        $left = array_values(array_diff(scandir($this->out) ?: [], ['.', '..']));
        self::assertCount(2, $left);
        self::assertContains('projet-2-20261201-080000.zip', $left, 'Un autre projet n’est pas concerné.');
        $this->filesystem->remove($this->out . '/projet-2-20261201-080000.zip');
        self::assertSame([], preg_grep('#\.zip#', $this->entries()) ?: [], 'Une archive dans l’archive doublerait sa taille à chaque fois.');
        self::assertStringContainsString('Archives précédentes ignorées (elles auraient gonflé celle-ci) : 1', self::flat($tester));
    }

    public function testAnArchiveNamedByHandReplacesTheOneOfTheSameName(): void
    {
        $archive = $this->writeFile($this->project, 'var/transferts/livraison.zip', 'zip');

        $tester = $this->pack(['destination' => 'var/transferts/livraison.zip']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Archive précédente trouvée, remplacée dès que la nouvelle sera complète: * livraison.zip — 3 o', self::flat($tester));
        self::assertSame(['livraison.zip'], array_values(array_diff(scandir(\dirname($archive)) ?: [], ['.', '..'])));
        self::assertGreaterThan(100, filesize($archive));
    }

    public function testALinkedPackageIsPackedWithItsFiles(): void
    {
        // Paquet développé à côté et relié par Composer, avec un lien à l'intérieur ; un autre lien, qui n'est pas un paquet.
        $package = $this->workspace . '/outil';
        $this->initRepository($package);
        $this->commitChanges($package, ['composer.json' => "{}\n", 'src/Outil.php' => "<?php\n", 'src/vendor/a.txt' => "gardé\n"], 'Outil v1');
        $this->writeFile($package, 'vendor/autoload.php', "<?php // propre au paquet\n");
        $this->git(['config', 'core.excludesFile', $this->writeFile($this->workspace, 'exclus', "/vendor/\n/src/lien\n")], $package);
        $this->linkFolder($this->workspace, $package . '/src/lien');
        $this->linkFolder($package, $this->project . '/vendor/acme/outil');
        $this->linkFolder($this->workspace, $this->project . '/var/lien');
        $installed = fn (): string => json_encode(['packages' => [
            ['name' => 'acme/outil', 'dist' => ['type' => 'path', 'url' => '../outil', 'reference' => trim($this->git(['rev-parse', 'HEAD'], $package)->getOutput())]],
            ['name' => 'symfony/console', 'dist' => ['type' => 'zip', 'url' => 'https://example.invalid/console.zip', 'reference' => 'abc']],
        ]], \JSON_THROW_ON_ERROR);
        $this->writeFile($this->project, 'vendor/composer/installed.json', $installed());

        $tester = $this->pack([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Paquets liés, leurs fichiers sont dans l’archive : acme/outil', self::flat($tester));
        self::assertStringContainsString('Liens symboliques ignorés (leur cible n’aurait pas de sens sur le serveur) : 1', self::flat($tester));
        self::assertStringNotContainsString('composer update', $tester->getDisplay(), 'Installé tel qu’il est aujourd’hui : rien à signaler.');
        self::assertSame(
            ['projet/vendor/acme/outil/', 'projet/vendor/acme/outil/composer.json', 'projet/vendor/acme/outil/src/', 'projet/vendor/acme/outil/src/Outil.php', 'projet/vendor/acme/outil/src/vendor/', 'projet/vendor/acme/outil/src/vendor/a.txt'],
            array_values(preg_grep('#^projet/vendor/acme/outil/#', $this->entries(sorted: true)) ?: []),
        );

        // Corrigé depuis, commité ou non, sans « composer update » : composer.lock n'en sait rien, la prod garderait l'ancien.
        $this->writeFile($package, 'src/Outil.php', "<?php // corrigé\n");
        $edited = $this->pack([]);
        $this->commitAll($package, 'Outil v2');
        $committed = $this->pack([]);
        foreach ([$edited, $committed] as $stale) {
            self::assertSame(Command::SUCCESS, $stale->getStatusCode(), 'L’archive se fait quand même.');
            self::assertStringContainsString('lancez « composer update acme/outil », puis refaites l\'archive', self::flat($stale));
        }

        // Paquet sans git : rien ne dit s'il a changé.
        $this->filesystem->rename($package . '/.git', $this->workspace . '/outil.git');
        self::assertStringContainsString('Paquets installés depuis un dossier sans git : acme/outil', self::flat($this->pack([])));
    }

    public function testVerbosityShowsTheGitCommandsLikeTheOtherCommands(): void
    {
        $settings = new MergitSettings(exclude: ['var/cache']);

        // Normal : l'étape et son bilan (vendor/ et var/cache/ ignorés), sans les commandes git.
        $normal = $this->pack([], $settings);
        self::assertSame(Command::SUCCESS, $normal->getStatusCode(), $normal->getDisplay());
        self::assertStringContainsString('Contrôle du .gitignore:', $normal->getDisplay());
        self::assertStringContainsString('2 chemin(s), tous ignorés', $normal->getDisplay());
        self::assertStringNotContainsString('$ git', $normal->getDisplay());
        self::assertStringContainsString('Exclus par la configuration ou les options : 1', $normal->getDisplay());
        self::assertStringNotContainsString('* var/cache', $normal->getDisplay(), 'Le détail des éléments écartés attend -v.');

        // -v : chaque commande git et son dossier (un seul dépôt temporaire), plus le détail des éléments écartés.
        $verbose = $this->pack([], $settings, OutputInterface::VERBOSITY_VERBOSE);
        self::assertSame(Command::SUCCESS, $verbose->getStatusCode(), $verbose->getDisplay());
        self::assertSame(1, substr_count($verbose->getDisplay(), '$ git init'), 'Dépendances et exclusions sont lues par le même dépôt temporaire.');
        self::assertSame(2, substr_count($verbose->getDisplay(), 'check-ignore'));
        self::assertStringContainsString('* var/cache', $verbose->getDisplay());
        self::assertStringNotContainsString('vendor/ : ignoré', $verbose->getDisplay(), 'Le sort de chaque chemin attend -vv.');

        // -vv : en plus, ce que le .gitignore fait de chaque chemin.
        $veryVerbose = $this->pack([], $settings, OutputInterface::VERBOSITY_VERY_VERBOSE);
        self::assertSame(Command::SUCCESS, $veryVerbose->getStatusCode(), $veryVerbose->getDisplay());
        self::assertStringContainsString('vendor/ : ignoré', $veryVerbose->getDisplay());
        self::assertStringContainsString('var/cache/ : ignoré', $veryVerbose->getDisplay());

        // -q : rien ne s'affiche, mais l'archive est faite.
        $quiet = $this->pack([], $settings, OutputInterface::VERBOSITY_QUIET);
        self::assertSame(Command::SUCCESS, $quiet->getStatusCode());
        self::assertSame('', trim($quiet->getDisplay()));
    }

    public function testQuietStillShowsWhyTheArchiveFailed(): void
    {
        $this->writeFile($this->project, 'vendor/lourd.bin', random_bytes(200 * 1024));

        $tester = $this->pack([], new MergitSettings(maxSize: 100 * 1024), OutputInterface::VERBOSITY_QUIET);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('au-delà de la limite de 100.0 Ko', self::flat($tester), 'Sans ce message, -q échouerait sans un mot.');
        self::assertStringNotContainsString('Réglages', $tester->getDisplay(), 'Hors erreur, -q reste muet.');
    }

    public function testVeryVerboseListsEverythingThatWasLeftOut(): void
    {
        // 25 fichiers exclus, tous sous var/ (ignoré) : -v en montre 20, -vv tous.
        $exclude = [];
        for ($i = 1; $i <= 25; ++$i) {
            $this->writeFile($this->project, "var/tmp/f{$i}.txt", "{$i}\n");
            $exclude[] = "var/tmp/f{$i}.txt";
        }
        $settings = new MergitSettings(exclude: $exclude);

        $verbose = $this->pack([], $settings, OutputInterface::VERBOSITY_VERBOSE);
        self::assertSame(Command::SUCCESS, $verbose->getStatusCode(), $verbose->getDisplay());
        self::assertStringContainsString('… et 5 autre(s) (-vv pour tout voir)', $verbose->getDisplay());

        $veryVerbose = $this->pack([], $settings, OutputInterface::VERBOSITY_VERY_VERBOSE);
        self::assertStringNotContainsString('autre(s)', $veryVerbose->getDisplay());
        self::assertStringContainsString('* var/tmp/f25.txt', $veryVerbose->getDisplay());
    }

    public function testProtectedPathsAndVersionedFilesCannotBeExcluded(): void
    {
        $protected = $this->pack(['--exclude' => ['vendor']]);
        self::assertSame(Command::FAILURE, $protected->getStatusCode());
        self::assertStringContainsString('recouvre vendor/', self::flat($protected));

        // src/ n'est pas ignoré : absent de l'archive, il serait proposé à la suppression en prod.
        $delivered = $this->pack([], new MergitSettings(exclude: ['src', '.idea']));
        self::assertSame(Command::FAILURE, $delivered->getStatusCode());
        self::assertStringContainsString('Non ignoré par le .gitignore, donc livré : src/.', self::flat($delivered), '.idea n’existe pas : rien à vérifier.');

        self::assertDirectoryDoesNotExist($this->out, 'Rien ne doit être écrit avant les contrôles.');
    }

    public function testADependencyLetThroughByTheGitignoreIsRefused(): void
    {
        file_put_contents($this->project . '/.gitignore', "/var/\n/.env.local\n");

        $tester = $this->pack([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("n'ignore pas vendor/", self::flat($tester));
        self::assertDirectoryDoesNotExist($this->out);
    }

    public function testAProjectWithoutGitIsPackedAndItsExclusionsChecked(): void
    {
        // Même appli, sans dépôt git : le .gitignore reste la référence, et rien n'est écrit dans le projet.
        $this->project = $this->workspace . '/sans-git/projet';
        $this->writeFile($this->project, '.gitignore', "/var/\n/vendor/\n");
        $this->writeFile($this->project, 'src/App.php', "<?php // appli\n");
        $this->writeFile($this->project, 'var/cache/prod/container.php', "<?php // cache\n");
        $this->writeFile($this->project, 'vendor/autoload.php', "<?php // vendor\n");

        $refused = $this->pack(['--exclude' => ['src']]);
        self::assertSame(Command::FAILURE, $refused->getStatusCode());
        self::assertStringContainsString('donc livré : src/', self::flat($refused));

        $packed = $this->pack(['--exclude' => ['var/cache']]);
        self::assertSame(Command::SUCCESS, $packed->getStatusCode(), $packed->getDisplay());
        self::assertDirectoryDoesNotExist($this->project . '/.git');
        self::assertNotContains('projet/var/cache/prod/container.php', $this->entries());
    }

    public function testDependenciesThatDoNotMatchTheirLockFileAreRefused(): void
    {
        // Cas concret : composer.lock récupéré d'un collègue (dompdf ajouté), « composer install » oublié.
        $this->commitChanges($this->project, ['composer.lock' => self::json(['packages' => [['name' => 'dompdf/dompdf', 'version' => 'v3.1.0']]])], 'dompdf');
        $this->writeFile($this->project, 'vendor/composer/installed.json', self::json(['dev' => true, 'packages' => []]));

        $refused = $this->pack([]);

        self::assertSame(Command::FAILURE, $refused->getStatusCode());
        self::assertStringContainsString('vendor/ : en écart avec son fichier de lock', $refused->getDisplay());
        self::assertStringContainsString('vendor/ ne correspond pas à composer.lock : - dompdf/dompdf : absent', self::flat($refused));
        self::assertStringContainsString('Lancez « composer install », puis relancez mergit:pack.', self::flat($refused));
        self::assertDirectoryDoesNotExist($this->out);

        // « composer install » fait : l'archive part.
        $this->writeFile($this->project, 'vendor/composer/installed.json', self::json(['dev' => true, 'packages' => [['name' => 'dompdf/dompdf', 'version' => 'v3.1.0']]]));
        $packed = $this->pack([]);

        self::assertSame(Command::SUCCESS, $packed->getStatusCode(), $packed->getDisplay());
        self::assertStringContainsString('vendor/ : conforme à son fichier de lock', $packed->getDisplay());
    }

    public function testWorkNotYetSharedIsReportedButTheArchiveIsMade(): void
    {
        // Poste relié à son dépôt, tout poussé : rien à dire.
        $remote = $this->workspace . '/depot.git';
        $this->git(['init', '--bare', '--quiet', $remote], $this->workspace);
        $this->git(['remote', 'add', 'origin', $remote], $this->project);
        $this->git(['push', '--quiet', '-u', 'origin', 'main'], $this->project);
        $clean = $this->pack([]);
        self::assertSame(Command::SUCCESS, $clean->getStatusCode(), $clean->getDisplay());
        self::assertStringNotContainsString('pas encore', $clean->getDisplay());

        // Cas concret : un commit pas poussé, un correctif et un brouillon jamais commités.
        $this->commitChanges($this->project, ['src/Export.php' => "<?php // export\n"], 'Export');
        $this->writeFile($this->project, 'src/App.php', "<?php // corrigé, pas commité\n");
        $this->writeFile($this->project, 'src/Brouillon.php', "<?php // jamais commité\n");

        $tester = $this->pack([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString("Changements pas encore commités, que l'archive emporte quand même : src/App.php, src/Brouillon.php.", self::flat($tester));
        self::assertStringContainsString("la livraison suivante d'un collègue les annulerait", self::flat($tester));
        self::assertStringContainsString('1 commit(s) pas encore poussé(s) sur origin/main', self::flat($tester));
        self::assertContains('projet/src/Brouillon.php', $this->entries(), 'Signalé, pas retiré : l’archive part telle quelle.');
    }

    public function testTheLineEndingRuleIsOfferedAndTheArchiveWaitsForItsCommit(): void
    {
        $this->git(['rm', '--quiet', '.gitattributes'], $this->project);
        $this->commitAll($this->project, 'Sans règle de fin de ligne');

        // -n : signalé, l'archive part quand même.
        $batch = $this->pack([], interactive: false);
        self::assertSame(Command::SUCCESS, $batch->getStatusCode(), $batch->getDisplay());
        self::assertStringContainsString('! pas de .gitattributes', $batch->getDisplay());
        self::assertCount(1, glob($this->out . '/*.zip') ?: []);

        // « non » : rien n'est écrit, l'archive part.
        $declined = $this->pack([], inputs: ['n']);
        self::assertSame(Command::SUCCESS, $declined->getStatusCode(), $declined->getDisplay());
        self::assertStringContainsString('Créer ce .gitattributes ? Conseillé, pas obligatoire. [O/n]', $declined->getDisplay());
        self::assertFileDoesNotExist($this->project . '/.gitattributes');

        // « oui » : le fichier est écrit, l'archive attend qu'il soit commité.
        $this->filesystem->remove($this->out);
        $accepted = $this->pack([], inputs: ['o']);
        self::assertSame(Command::SUCCESS, $accepted->getStatusCode(), $accepted->getDisplay());
        self::assertStringContainsString('.gitattributes créé', $accepted->getDisplay());
        self::assertStringContainsString('Archive non créée', self::flat($accepted));
        self::assertStringContainsString('git add --renormalize .', $accepted->getDisplay());
        self::assertStringContainsString('3. relancer mergit:pack', $accepted->getDisplay());
        self::assertTrue(LineEndings::hasRule($this->project));
        self::assertDirectoryDoesNotExist($this->out);

        // Commitée, la règle ne fait plus poser de question.
        $this->commitAll($this->project, 'Règle de fin de ligne');
        $after = $this->pack([]);
        self::assertSame(Command::SUCCESS, $after->getStatusCode(), $after->getDisplay());
        self::assertStringNotContainsString('Fins de ligne', $after->getDisplay());
    }

    public function testAGitattributesWithoutTheRuleGetsItOnTop(): void
    {
        $this->commitChanges($this->project, ['.gitattributes' => "/tests export-ignore\n"], 'Sans règle de fin de ligne');

        $tester = $this->pack([], inputs: ['o']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('.gitattributes ne règle pas les fins de ligne', $tester->getDisplay());
        self::assertStringContainsString('règle placée en tête de .gitattributes', $tester->getDisplay());
        self::assertStringEndsWith("\n\n/tests export-ignore\n", (string) file_get_contents($this->project . '/.gitattributes'));
    }

    // -------------------------------------------------------------------------

    /** @param array<mixed> $data */
    private static function json(array $data): string { return json_encode($data, \JSON_THROW_ON_ERROR); }

    /**
     * Lance mergit:pack vers le dossier de sortie.
     *
     * @param array<string, mixed> $options
     * @param OutputInterface::VERBOSITY_* $verbosity
     * @param list<string> $inputs Réponses aux questions, dans l'ordre.
     */
    private function pack(
        array $options,
        MergitSettings $settings = new MergitSettings(),
        int $verbosity = OutputInterface::VERBOSITY_NORMAL,
        array $inputs = [],
        bool $interactive = true,
    ): CommandTester {
        $runner = new GitRunner();
        $tester = new CommandTester(new GitPackCommand($this->project, $runner, new IgnoreChecker($runner), $settings));
        $tester->setInputs($inputs);
        $tester->execute(['destination' => $this->out, ...$options], ['verbosity' => $verbosity, 'interactive' => $interactive]);

        return $tester;
    }

    /** @return string Sortie sur une ligne : les blocs d'erreur de SymfonyStyle coupent leurs messages à la largeur du terminal. */
    private static function flat(CommandTester $tester): string { return (string) preg_replace('/\s+/', ' ', $tester->getDisplay()); }

    /** @return list<string> Entrées de l'unique archive du dossier de sortie, séparateurs « / ». */
    private function entries(bool $sorted = false): array
    {
        $archives = glob($this->out . '/*.zip') ?: [];
        self::assertCount(1, $archives);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archives[0]));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $entries[] = str_replace('\\', '/', (string) $zip->getNameIndex($i));
        }
        $zip->close();
        if ($sorted) {
            sort($entries);
        }

        return $entries;
    }
}
