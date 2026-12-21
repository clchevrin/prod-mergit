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
use Clchevrin\ProdMergit\Command\GitMergeCommand;
use Clchevrin\ProdMergit\Service\ConflictInspector;
use Clchevrin\ProdMergit\Service\DeliveryBuilder;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use Clchevrin\ProdMergit\Service\MergeSimulator;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\MergitSettings;
use Clchevrin\ProdMergit\Service\ProdConsole;
use Clchevrin\ProdMergit\Service\ProdIgnore;
use Clchevrin\ProdMergit\Service\ProdMerger;
use Clchevrin\ProdMergit\Service\SnapshotWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * mergit:merge lancé depuis B : contrôles, simulation, puis fusion après confirmation, et abandon.
 *
 * Reprend les scénarios de l'ancien DeploymentFlowTest : code de dév qui arrive en prod, fichiers propres
 * à la prod jamais touchés, Delta prod, suppressions refusées ou acceptées, double fusion.
 */
#[CoversClass(GitMergeCommand::class)]
final class GitMergeCommandTest extends GitWorkspaceTestCase
{
    private string $source;
    private string $relay;
    private string $prod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = $this->workspace . '/b';
        $this->relay  = $this->workspace . '/relais';
        $this->prod   = $this->workspace . '/prod';

        $this->initRepository($this->source);
        $this->writeFile($this->source, 'src/App.php', "v1\n");
        $this->writeFile($this->source, 'src/Obsolete.php', "obsolète\n");
        $this->commitAll($this->source, 'v1 en dév');

        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', $this->relay);
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', $this->prod);
    }

    // -------------------------------------------------------------------------
    //  Contrôles
    // -------------------------------------------------------------------------

    public function testItRequiresTheRelayPath(): void
    {
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', null);

        $tester = $this->merge();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('MERGIT_RELAY_DIR', $tester->getDisplay());
    }

    public function testItRefusesToDeliverIntoTheFolderItRunsFrom(): void
    {
        // Sans MERGIT_TARGET_DIR, la cible serait B lui-même : la commande se lance depuis B, pas depuis la prod.
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', null);

        $tester = $this->merge();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('MERGIT_TARGET_DIR', $tester->getDisplay());
    }

    public function testItStopsBeforeWritingWhenARelayIsInsideTheProd(): void
    {
        $this->writeFile($this->prod, 'index.php', "prod\n");
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', $this->prod . '/relais');

        $tester = $this->merge([], ['o', 'o']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("Un dossier est dans l'autre", $tester->getDisplay());
        self::assertSame(['index.php'], array_values(array_diff(scandir($this->prod) ?: [], ['.', '..'])));
    }

    public function testDryRunAndAbortDoNotMix(): void
    {
        self::assertSame(Command::FAILURE, $this->merge(['--dry-run' => true, '--abort' => true])->getStatusCode());
    }

    public function testItStopsWhenAMergeIsAlreadyInProgressInProd(): void
    {
        $this->initRepository($this->prod);
        $this->writeFile($this->prod, 'a.txt', "base\n");
        $this->commitAll($this->prod, 'Base');
        $this->git(['checkout', '--quiet', '-b', 'livraison'], $this->prod);
        $this->writeFile($this->prod, 'a.txt', "dév\n");
        $this->commitAll($this->prod, 'Livraison');
        $this->git(['checkout', '--quiet', 'main'], $this->prod);
        $this->writeFile($this->prod, 'a.txt', "prod\n");
        $this->commitAll($this->prod, 'Correctif prod');
        $this->git(['merge', '--no-commit', '--no-ff', 'livraison'], $this->prod);

        $tester = $this->merge();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('déjà en cours', $tester->getDisplay());
        self::assertStringContainsString('mergit:merge --abort', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->relay, 'Rien ne doit être préparé avant les contrôles.');
    }

    public function testADependencyLetThroughByTheGitignoreStopsBeforeAnythingIsSent(): void
    {
        // B sans .gitignore : vendor/ partirait dans le relais.
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php\n");

        $tester = $this->merge();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("n'ignore pas vendor/", (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertDirectoryDoesNotExist($this->relay);
    }

    public function testAnArchiveWithoutTheLastDeliveryNeedsAYes(): void
    {
        $this->writeFile($this->source, 'src/Export.php', "export\n");
        $this->commitAll($this->source, 'v2 en dév');
        $this->promoteAndCloneProd();
        $this->git(['checkout', '--quiet', '-b', 'autre-poste', 'HEAD~1'], $this->source);

        // « non », et « non » d'office en -n : rien n'est envoyé.
        $refused = $this->merge([], ['n']);
        $batch   = $this->merge([], [], interactive: false);

        foreach ([$refused, $batch] as $tester) {
            self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString("connaît le commit de dév de la dernière livraison", self::flat($tester));
            self::assertStringContainsString('squash', self::flat($tester));
            self::assertStringContainsString('Livraison abandonnée', $tester->getDisplay());
        }
        self::assertSame('', $this->gitOutput(['for-each-ref', 'refs/mergit'], $this->relay));

        // La simulation ne pose pas la question : son rapport sert justement à trancher.
        $preview = $this->merge();
        self::assertSame(Command::SUCCESS, $preview->getStatusCode(), $preview->getDisplay());
        self::assertStringContainsString('src/Export.php', $preview->getDisplay());
        self::assertFileExists($this->prod . '/src/Export.php');
    }

    public function testAfterASquashTheCodeOfMainIsDeliveredOnceConfirmed(): void
    {
        // Cas concret (bac à sable) : l'export est livré depuis sa branche, la pull request fusionnée en « Squash and merge »,
        // puis Alice ajoute une v3 sur main. Avant, la livraison suivante était bloquée sans issue.
        $this->promoteAndCloneProd();
        $this->git(['checkout', '--quiet', '-b', 'export'], $this->source);
        $this->commitChanges($this->source, ['src/Export.php' => "export\n"], 'Export, étape 1');
        $this->commitChanges($this->source, ['src/Export.php' => "export complet\n"], 'Export, étape 2');
        $fromBranch = $this->merge([], ['o']);
        self::assertSame(Command::SUCCESS, $fromBranch->getStatusCode(), $fromBranch->getDisplay());
        $this->git(['checkout', '--quiet', 'main'], $this->source);
        $this->git(['merge', '--quiet', '--squash', 'export'], $this->source);
        $this->git(['commit', '--quiet', '-m', 'Export (#12)'], $this->source);
        $this->git(['branch', '--quiet', '-D', 'export'], $this->source);
        $this->commitChanges($this->source, ['src/App.php' => "v3\n"], 'v3 en dév');

        $tester = $this->merge([], ['o', 'o']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('connaît la dernière livraison, mais ne la contient pas', self::flat($tester));
        self::assertStringContainsString('[OK] Livraison terminée', $tester->getDisplay());
        self::assertSame("v3\n", self::text($this->prod . '/src/App.php'));
        self::assertSame("export complet\n", self::text($this->prod . '/src/Export.php'));
    }

    public function testDependenciesThatDoNotMatchTheirLockFileStopBeforeAnythingIsSent(): void
    {
        // Archive faite après un « composer install » oublié : vendor/ n'a pas dompdf, que composer.lock attend.
        $this->commitChanges($this->source, [
            '.gitignore'    => "/vendor/\n",
            'composer.lock' => json_encode(['packages' => [['name' => 'dompdf/dompdf', 'version' => 'v3.1.0']]], \JSON_THROW_ON_ERROR),
        ], 'dompdf');
        $this->writeFile($this->source, 'vendor/composer/installed.json', json_encode(['dev' => true, 'packages' => []], \JSON_THROW_ON_ERROR));

        $tester = $this->merge([], ['o']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('vendor/ ne correspond pas à composer.lock : - dompdf/dompdf : absent', self::flat($tester));
        self::assertStringContainsString("Rien n'a été appliqué. Sur le poste de dév, lancez « composer install »", self::flat($tester));
        self::assertDirectoryDoesNotExist($this->relay);
    }

    // -------------------------------------------------------------------------
    //  Simulation
    // -------------------------------------------------------------------------

    public function testADryRunReportsWhatWouldChangeAndLeavesEverythingInPlace(): void
    {
        // Premier passage sur une appli en service : des fichiers, pas de dépôt.
        $this->writeFile($this->prod, 'src/App.php', "v0 prod\n");
        $this->writeFile($this->prod, 'uploads/photo.jpg', 'jpg');
        $head = $this->gitOutput(['rev-parse', 'HEAD'], $this->source);

        $tester  = $this->merge();
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString('prod en service, sans historique git — 2 fichier(s)', $display);
        self::assertStringContainsString('src/Obsolete.php', $display);
        self::assertStringContainsString('Conflits prévus', $display);
        self::assertStringContainsString('src/App.php — 1 bloc(s) à arbitrer', $display);
        self::assertStringContainsString('Simulation terminée', $display);

        self::assertSame("v0 prod\n", file_get_contents($this->prod . '/src/App.php'));
        self::assertSame($head, $this->gitOutput(['rev-parse', 'HEAD'], $this->source));
        self::assertSame('', $this->gitOutput(['for-each-ref'], $this->relay), 'Ni main ni référence temporaire ne doivent rester sur le relais.');
    }

    public function testOnAProdInServiceDeletionsAreAnnouncedAsSubjectToConfirmation(): void
    {
        $this->promoteAndCloneProd();
        $this->filesystem->remove($this->source . '/src/Obsolete.php');
        $this->commitAll($this->source, 'v2 en dév');

        $tester  = $this->merge();
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString('prod en service — 2 fichier(s) suivis, dernier commit « Livraison', $display);
        self::assertStringContainsString('Suppressions', $display);
        self::assertStringContainsString('confirmez', $display);
        self::assertFileExists($this->prod . '/src/Obsolete.php');
    }

    // -------------------------------------------------------------------------
    //  Fusion
    // -------------------------------------------------------------------------

    public function testAfterConfirmationTheDeliveryReachesProd(): void
    {
        // Un document déposé en prod, jamais commité : il doit survivre, et entrer dans le Delta prod.
        $this->promoteAndCloneProd();
        $this->writeFile($this->prod, 'uploads/photo.jpg', 'jpg');
        $this->writeFile($this->source, 'src/App.php', "v2\n");
        $this->writeFile($this->source, 'src/Export.php', "export\n");
        $this->commitAll($this->source, 'v2 en dév');
        $sourceHead = $this->gitOutput(['rev-parse', 'HEAD'], $this->source);

        $tester  = $this->merge(['--message' => 'correctif facture'], ['o']);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString('[OK] Livraison terminée', $display);
        self::assertSame("v2\n", self::text($this->prod . '/src/App.php'));
        self::assertFileExists($this->prod . '/src/Export.php');
        self::assertFileExists($this->prod . '/uploads/photo.jpg');

        self::assertMatchesRegularExpression('/^Déploiement .+ — correctif facture$/u', $this->gitOutput(['log', '-1', '--format=%s'], $this->prod));
        self::assertStringStartsWith('Delta prod ', $this->gitOutput(['log', '-1', '--format=%s', 'HEAD^1'], $this->prod));
        self::assertSame($sourceHead, $this->trailer('Source-HEAD'));
        self::assertSame($this->gitOutput(['rev-parse', 'refs/heads/main'], $this->relay), $this->trailer('Livraison'));
        self::assertSame($this->gitOutput(['rev-parse', 'HEAD^2'], $this->prod), $this->trailer('Livraison'));
        self::assertSame('', $this->gitOutput(['for-each-ref', 'refs/mergit'], $this->relay));

        // Deuxième passage sans rien de nouveau : aucune question, la prod est à jour.
        $again = $this->merge([]);

        self::assertSame(Command::SUCCESS, $again->getStatusCode(), $again->getDisplay());
        self::assertStringContainsString("déjà à l'état de cette livraison", $again->getDisplay());
    }

    public function testRefusedDeletionsStayInProd(): void
    {
        $this->promoteAndCloneProd();
        $this->filesystem->remove($this->source . '/src/Obsolete.php');
        $this->commitAll($this->source, 'v2 en dév');

        $tester = $this->merge([], ['o', 'n']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('1 fichier(s) conservé(s) en prod', $tester->getDisplay());
        self::assertFileExists($this->prod . '/src/Obsolete.php');
        self::assertStringContainsString('src/Obsolete.php', $this->gitOutput(['ls-tree', '-r', '--name-only', 'HEAD'], $this->prod));
    }

    public function testAcceptedDeletionsReachProd(): void
    {
        $this->promoteAndCloneProd();
        $this->filesystem->remove($this->source . '/src/Obsolete.php');
        $this->commitAll($this->source, 'v2 en dév');

        $tester = $this->merge([], ['o', 'o']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileDoesNotExist($this->prod . '/src/Obsolete.php');
        self::assertStringNotContainsString('src/Obsolete.php', $this->gitOutput(['ls-tree', '-r', '--name-only', 'HEAD'], $this->prod));
    }

    public function testAFileProtectedByTheProdIsKeptUnlessItsReplacementIsWanted(): void
    {
        // Prod en service, avec sa configuration hors de git ; en dév, le .gitignore a perdu les deux lignes qui la protègent.
        $this->writeFile($this->source, '.gitignore', "/var/\n/.env.local\n/config/local/\n");
        $this->commitAll($this->source, 'Configuration locale ignorée');
        $this->promoteAndCloneProd();
        $this->writeFile($this->prod, '.env.local', "APP_SECRET=prod\n");
        $this->writeFile($this->prod, 'config/local/ldap.yaml', "hote: prod\n");
        $this->writeFile($this->source, '.gitignore', "/var/\n");
        $this->writeFile($this->source, '.env.local', "APP_SECRET=poste\n");
        $this->writeFile($this->source, 'config/local/ldap.yaml', "hote: poste\n");
        $this->writeFile($this->source, 'src/App.php', "v2\n");
        $prod = fn (): array => [self::text($this->prod . '/.env.local'), self::text($this->prod . '/config/local/ldap.yaml')];

        // Simulation : la question est annoncée, pas posée.
        $dryRun = $this->merge();
        self::assertSame(Command::SUCCESS, $dryRun->getStatusCode(), $dryRun->getDisplay());
        self::assertStringContainsString('demandera s’il faut les remplacer', self::flat($dryRun));
        self::assertStringNotContainsString('Les remplacer ? [o/N]', $dryRun->getDisplay());

        // Réponse de « -n », puis Entrée : c'est non, la prod garde les siens et le reste est livré.
        self::assertStringContainsString('Fusion non lancée', $this->merge([], [], interactive: false)->getDisplay());
        self::assertFileDoesNotExist($this->prod . '/.mergit/gitignore', 'Fusion non lancée : rien n’est noté.');
        $refused = $this->merge([], ['', 'o']);
        self::assertSame(Command::SUCCESS, $refused->getStatusCode(), $refused->getDisplay());
        self::assertStringContainsString(
            'Lignes du .gitignore de la prod absentes de la livraison : * /.env.local * /config/local/ La livraison remplacerait ces fichiers, sans retour arrière possible : * .env.local * config/local/ldap.yaml Est-ce volontaire ? Les remplacer ? [o/N]',
            self::flat($refused),
        );
        self::assertSame(["APP_SECRET=prod\n", "hote: prod\n"], $prod());
        self::assertSame("v2\n", self::text($this->prod . '/src/App.php'));
        self::assertSame("/var/\n", self::text($this->prod . '/.gitignore'));
        self::assertSame('', $this->gitOutput(['log', '--all', '--oneline', '--', '.env.local', 'config/local'], $this->relay), 'Écartés, ils ne partent pas non plus sur le relais.');

        // Livraison suivante, qui les a encore changés : la réponse est retenue, rien n'est redemandé.
        $this->writeFile($this->source, '.env.local', "APP_SECRET=poste-2\n");
        $this->writeFile($this->source, 'src/App.php', "v3\n");
        $next = $this->merge([], ['o']);
        self::assertSame(Command::SUCCESS, $next->getStatusCode(), $next->getDisplay());
        self::assertStringContainsString('depuis un « non » précédent (.mergit/gitignore) : * .env.local * config/local/ldap.yaml', self::flat($next));
        self::assertSame("v3\n", self::text($this->prod . '/src/App.php'));
        self::assertSame(["APP_SECRET=prod\n", "hote: prod\n"], $prod());
        self::assertSame('', $this->gitOutput(['status', '--porcelain'], $this->prod));
        self::assertSame('', $this->gitOutput(['log', '--all', '--oneline', '--', '.env.local', 'config/local'], $this->prod), 'Les secrets du serveur n’entrent pas dans git.');

        // Changement d'avis : le fichier supprimé du serveur, il n'y a plus rien à garder.
        $this->filesystem->remove($this->prod . '/config/local/ldap.yaml');
        $changed = $this->merge([], ['o']);
        self::assertSame(Command::SUCCESS, $changed->getStatusCode(), $changed->getDisplay());
        self::assertSame(["APP_SECRET=prod\n", "hote: poste\n"], $prod());
    }

    public function testAYesReplacesTheFileTheProdWasProtecting(): void
    {
        $this->writeFile($this->source, '.gitignore', "/config/local/\n");
        $this->commitAll($this->source, 'Configuration locale ignorée');
        $this->promoteAndCloneProd();
        $this->writeFile($this->prod, 'config/local/ldap.yaml', "hote: prod\n");
        $this->writeFile($this->source, '.gitignore', "/var/\n");
        $this->writeFile($this->source, 'config/local/ldap.yaml', "hote: poste\n");

        $tester = $this->merge([], ['o', 'o']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame("hote: poste\n", self::text($this->prod . '/config/local/ldap.yaml'));
        self::assertFileDoesNotExist($this->prod . '/.mergit/gitignore');

        // Versionné désormais des deux côtés : plus aucune question, la fusion s'en occupe.
        $this->writeFile($this->source, 'config/local/ldap.yaml', "hote: poste-2\n");
        $next = $this->merge([], ['o']);
        self::assertStringContainsString("aucun fichier de la prod n'est menacé", $next->getDisplay());
        self::assertSame("hote: poste-2\n", self::text($this->prod . '/config/local/ldap.yaml'));
    }

    public function testALineRemovedFromTheGitignoreWithoutDangerIsOnlyShown(): void
    {
        $this->writeFile($this->source, '.gitignore', "/var/\n/files/\n");
        $this->commitAll($this->source, 'Dépôts ignorés');
        $this->promoteAndCloneProd();
        $this->writeFile($this->prod, 'files/contrat.pdf', 'pdf');
        $this->writeFile($this->source, '.gitignore', "/var/\n");

        $tester = $this->merge([], ['o']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString("1 ligne(s) absente(s) de la livraison, aucun fichier de la prod n'est menacé Lignes du .gitignore de la prod absentes de la livraison : * /files/", self::flat($tester));
        self::assertStringNotContainsString('Est-ce volontaire', $tester->getDisplay());
        self::assertFileExists($this->prod . '/files/contrat.pdf');
    }

    public function testWithoutAYesNothingIsApplied(): void
    {
        $this->promoteAndCloneProd();
        $this->writeFile($this->source, 'src/App.php', "v2\n");
        $this->commitAll($this->source, 'v2 en dév');
        $prodHead  = $this->gitOutput(['rev-parse', 'HEAD'], $this->prod);
        $relayMain = $this->gitOutput(['rev-parse', 'refs/heads/main'], $this->relay);

        // Mode non interactif (-n) : la réponse vaut « non ». Puis réponse « n » explicite.
        $silent = $this->merge([], [], interactive: false);
        $no     = $this->merge([], ['n']);

        foreach ([$silent, $no] as $tester) {
            self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString('Fusion non lancée', $tester->getDisplay());
        }
        self::assertSame($prodHead, $this->gitOutput(['rev-parse', 'HEAD'], $this->prod));
        self::assertSame("v1\n", self::text($this->prod . '/src/App.php'));
        self::assertSame($relayMain, $this->gitOutput(['rev-parse', 'refs/heads/main'], $this->relay), 'main ne doit pas avancer sans confirmation.');
        self::assertSame('', $this->gitOutput(['for-each-ref', 'refs/mergit'], $this->relay));
    }

    public function testANewProdIsAnnouncedAsSuchThenCreatedAfterConfirmation(): void
    {
        // MERGIT_TARGET_DIR désigne un dossier qui n'existe pas : le rapport le dit avant la question.
        $tester  = $this->merge([], ['o']);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString("nouvelle prod — le dossier n'existe pas", $display);
        self::assertStringContainsString('Nouvelle prod installée', $display);
        self::assertSame("v1\n", self::text($this->prod . '/src/App.php'));
        self::assertSame($this->gitOutput(['rev-parse', 'refs/heads/main'], $this->relay), $this->gitOutput(['rev-parse', 'HEAD'], $this->prod));
        self::assertSame($this->relay, $this->gitOutput(['remote', 'get-url', 'relais'], $this->prod));
    }

    public function testAProdInServiceWithoutHistoryWaitsForTheAuditOrCanBeAbandoned(): void
    {
        // Premier passage sur une appli en service : App.php diffère, la fusion s'arrête sur un conflit.
        $this->writeFile($this->prod, 'src/App.php', "v0 prod\n");
        $this->writeFile($this->prod, 'uploads/photo.jpg', 'jpg');

        $tester  = $this->merge([], ['o']);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString("{$this->prod}/src/App.php:1 — 1 bloc(s) à arbitrer", $display);
        self::assertStringContainsString('mergit:audit', $display);
        self::assertSame('Baseline prod', $this->gitOutput(['log', '-1', '--format=%s'], $this->prod));
        self::assertTrue($this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'], $this->prod)->isSuccessful());
        self::assertStringStartsWith('Déploiement ', (string) file_get_contents($this->prod . '/.git/MERGE_MSG'));

        // Abandon : refusé une fois, puis confirmé.
        $kept = $this->merge(['--abort' => true], ['n']);
        self::assertStringContainsString("Rien n'a été abandonné", $kept->getDisplay());
        self::assertTrue($this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'], $this->prod)->isSuccessful());

        $abort = $this->merge(['--abort' => true], ['o']);

        self::assertSame(Command::SUCCESS, $abort->getStatusCode(), $abort->getDisplay());
        self::assertFalse($this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'], $this->prod)->isSuccessful());
        self::assertSame("v0 prod\n", self::text($this->prod . '/src/App.php'));
        self::assertSame('Baseline prod', $this->gitOutput(['log', '-1', '--format=%s'], $this->prod), 'La photo de la prod reste.');
        self::assertStringContainsString('Aucune fusion en cours', $this->merge(['--abort' => true])->getDisplay());
    }

    // -------------------------------------------------------------------------
    //  Dépendances, assets, cache
    // -------------------------------------------------------------------------

    public function testDependenciesAssetsAndCacheFollowTheMerge(): void
    {
        // Appli Symfony type : composer.lock versionné, vendor/ ignoré mais présent dans l'archive, AssetMapper.
        // Le bin/console factice note ce qu'on lui demande dans var/console.log.
        $this->writeFile($this->source, '.gitignore', "/vendor/\n/var/\n/assets/vendor/\n");
        $this->writeFile($this->source, 'composer.lock', "{\"packages\": [\"v1\"]}\n");
        $this->writeFile($this->source, 'importmap.php', "<?php return [];\n");
        $this->writeFile($this->source, 'bin/console', self::fakeConsole());
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v1\n");
        $this->commitAll($this->source, 'Appli v1');

        // Nouvelle prod : clone, puis vendor/ (indispensable), cache et assets.
        $install = $this->merge([], ['o', 'o', 'o', 'o']);

        self::assertSame(Command::SUCCESS, $install->getStatusCode(), $install->getDisplay());
        self::assertStringContainsString('vendor/ — absent de la prod → copie indispensable', $install->getDisplay());
        self::assertSame("<?php // v1\n", file_get_contents($this->prod . '/vendor/autoload.php'));
        self::assertCount(1, glob($this->prod . '/.mergit/deps/vendor-*.zip') ?: []);
        self::assertSame("cache:clear --no-interaction\nasset-map:compile --no-interaction\n", self::text($this->prod . '/var/console.log'), 'Le cache d’abord : les assets se compilent avec la configuration qu’il contient.');
        self::assertSame('', $this->gitOutput(['status', '--porcelain'], $this->prod), '.mergit/ exclu, vendor/ et var/ ignorés.');

        // Livraison suivante : composer.lock et vendor/ changent ; cache et assets déclinés.
        $this->writeFile($this->source, 'composer.lock', "{\"packages\": [\"v2\"]}\n");
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // v2\n");
        $this->writeFile($this->source, 'src/App.php', "v2\n");
        $this->commitAll($this->source, 'Appli v2');

        $update = $this->merge([], ['o', 'o', 'n', 'n']);

        self::assertSame(Command::SUCCESS, $update->getStatusCode(), $update->getDisplay());
        self::assertStringContainsString('vendor/ — composer.lock modifié → copie recommandée', $update->getDisplay());
        self::assertSame("<?php // v2\n", file_get_contents($this->prod . '/vendor/autoload.php'));
        self::assertCount(2, glob($this->prod . '/.mergit/deps/vendor-*.zip') ?: [], 'Une archive par version de composer.lock.');

        // Rien de nouveau : la prod est à jour, aucune question n'est posée.
        $again = $this->merge([]);

        self::assertSame(Command::SUCCESS, $again->getStatusCode(), $again->getDisplay());
        self::assertStringContainsString('vendor/ : à jour', $again->getDisplay());
    }

    public function testAMissingVendorIsAnErrorWhileAnOutdatedOneIsAChoice(): void
    {
        // Nouvelle prod, copie de vendor/ refusée : le site ne peut pas démarrer.
        $this->appWithVendor('v1');
        $missing = $this->merge([], ['o', 'n']);

        self::assertSame(Command::FAILURE, $missing->getStatusCode(), $missing->getDisplay());
        self::assertStringContainsString('vendor/ est absent de la prod', $missing->getDisplay());
        self::assertStringNotContainsString('[OK]', $missing->getDisplay());

        // Même livraison relancée : la copie est proposée de nouveau.
        $copied = $this->merge([], ['o', 'n']);

        self::assertSame(Command::SUCCESS, $copied->getStatusCode(), $copied->getDisplay());
        self::assertStringContainsString("déjà à l'état de cette livraison", $copied->getDisplay());
        self::assertStringContainsString('[OK] Livraison terminée', $copied->getDisplay());

        // Livraison v2, copie refusée : vendor/ reste en v1. Le site peut tourner avec, ce n'est pas une erreur.
        $this->appWithVendor('v2');
        $kept = $this->merge([], ['o', 'n', 'n']);

        self::assertSame(Command::SUCCESS, $kept->getStatusCode(), $kept->getDisplay());
        self::assertStringContainsString('[OK] Livraison terminée', $kept->getDisplay());
        self::assertSame("<?php // v1\n", file_get_contents($this->prod . '/vendor/autoload.php'));
    }

    public function testAProdWhoseGitWasDeletedIsLinkedBackWithoutTouchingItsFiles(): void
    {
        // Prod installée avec son vendor/, puis .git supprimé des deux côtés ; rien d'autre n'a changé.
        $this->appWithVendor('v1');
        $install = $this->merge([], ['o', 'o', 'n']);
        self::assertSame(Command::SUCCESS, $install->getStatusCode(), $install->getDisplay());
        $this->deleteGit($this->source);
        $this->deleteGit($this->prod);

        $tester  = $this->merge([], ['o', 'n']);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertStringContainsString('son historique git a disparu', $display);
        self::assertStringContainsString('vendor/ : à jour', $display, 'Le registre des dépendances a survécu.');
        self::assertSame('Baseline prod', $this->gitOutput(['log', '-1', '--format=%s'], $this->prod));
        self::assertSame($this->gitOutput(['rev-parse', 'refs/heads/main'], $this->relay), $this->gitOutput(['rev-parse', 'HEAD^1'], $this->prod), 'L’historique repart de la livraison déployée.');
        self::assertStringNotContainsString('.mergit', $this->gitOutput(['ls-tree', '-r', '--name-only', 'HEAD'], $this->prod), 'Les archives de vendor/ n’entrent pas dans git.');
        self::assertTrue((new ProdMerger(new GitRunner()))->isProd($this->prod));

        // L'historique est rétabli : une ligne modifiée en dév seulement passe sans conflit.
        $this->writeFile($this->source, 'src/App.php', "v2\n");
        $next = $this->merge([], ['o', 'n']);

        self::assertStringContainsString('[OK] Livraison terminée', $next->getDisplay());
        self::assertSame("v2\n", self::text($this->prod . '/src/App.php'));
    }

    public function testAfterAConflictTheAuditLaunchedFromProdFindsTheDependenciesAndRunsPostDeploy(): void
    {
        // Prod installée en v1, avec son vendor/.
        $this->appWithVendor('v1');
        $install = $this->merge([], ['o', 'o', 'n']);
        self::assertSame(Command::SUCCESS, $install->getStatusCode(), $install->getDisplay());

        // Correctif fait sur le serveur, puis livraison v2 qui touche le même fichier et change composer.lock.
        $this->writeFile($this->prod, 'src/App.php', "v1 corrigé en prod\n");
        $this->writeFile($this->source, 'src/App.php', "v2\n");
        $this->appWithVendor('v2');

        $merge = $this->merge([], ['o']);

        self::assertSame(Command::SUCCESS, $merge->getStatusCode(), $merge->getDisplay());
        self::assertStringContainsString('vendor/ archivé(s) dans .mergit/deps — rien de remplacé en prod', $merge->getDisplay());
        self::assertStringContainsString('Si « php bin/console » ne démarre plus dans la prod', $merge->getDisplay());
        self::assertSame("<?php // v1\n", file_get_contents($this->prod . '/vendor/autoload.php'), 'Rien n’est remplacé avant la fin de la fusion.');

        // Arbitrage dans la prod, puis audit lancé depuis la prod elle-même : elle ne sait pas où est B.
        file_put_contents($this->prod . '/src/App.php', "v2 arbitré\n");
        $this->setEnvironmentVariable('MERGIT_TARGET_DIR', null);
        $this->setEnvironmentVariable('MERGIT_RELAY_DIR', null);

        $audit = $this->audit($this->prod, ['o', 'n', 'o', 'o'], new MergitSettings(postDeploy: ['app:reindex', 'app:notify --force']));

        self::assertSame(Command::SUCCESS, $audit->getStatusCode(), $audit->getDisplay());
        self::assertStringContainsString('vendor/ — composer.lock modifié → copie recommandée', $audit->getDisplay());
        self::assertSame("<?php // v2\n", file_get_contents($this->prod . '/vendor/autoload.php'));
        self::assertSame("app:reindex --no-interaction\napp:notify --force --no-interaction\n", self::text($this->prod . '/var/console.log'));
    }

    public function testAFailingPostDeployCommandStopsTheNextOnes(): void
    {
        $this->appWithVendor('v1');

        $tester  = $this->merge([], ['o', 'o', 'n', 'o'], settings: new MergitSettings(postDeploy: ['app:fail', 'app:next']));
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('✗ échec voulu', $display);
        self::assertStringContainsString('non proposées après cet échec : app:next', $display);
        self::assertStringContainsString("[ERROR] Le code est en place, mais tout n'a pas réussi. En échec : - php bin/console app:fail", $display);
        self::assertStringNotContainsString('[OK]', $display);
        self::assertSame("app:fail --no-interaction\n", self::text($this->prod . '/var/console.log'));
    }

    // -------------------------------------------------------------------------

    /**
     * Appli Symfony type dans B : composer.lock versionné, vendor/ et var/ ignorés, bin/console factice.
     *
     * @param string $version Version écrite dans composer.lock et vendor/autoload.php.
     */
    private function appWithVendor(string $version): void
    {
        $this->writeFile($this->source, '.gitignore', "/vendor/\n/var/\n");
        $this->writeFile($this->source, 'composer.lock', "{\"packages\": [\"{$version}\"]}\n");
        $this->writeFile($this->source, 'bin/console', self::fakeConsole());
        $this->writeFile($this->source, 'vendor/autoload.php', "<?php // {$version}\n");
        $this->commitAll($this->source, "Appli {$version}");
    }

    /** @return string bin/console factice : note ses arguments dans var/console.log ; « app:fail » échoue. */
    private static function fakeConsole(): string
    {
        return "<?php\n"
            . "@mkdir(__DIR__ . '/../var');\n"
            . "file_put_contents(__DIR__ . '/../var/console.log', implode(' ', array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\n"
            . "if ('app:fail' === (\$argv[1] ?? '')) { fwrite(STDERR, \"échec voulu\\n\"); exit(1); }\n";
    }

    /**
     * Lance mergit:audit depuis le dossier donné.
     *
     * @param list<string> $inputs Réponses aux questions, dans l'ordre.
     */
    private function audit(string $projectDir, array $inputs, MergitSettings $settings): CommandTester
    {
        $git     = new GitRunner();
        $command = new GitAuditCommand(
            $git,
            new MergitContext($projectDir),
            new ConflictInspector($git),
            new ProdMerger($git),
            new DependencyStore($git, $settings),
            new ProdConsole($git),
            $settings,
        );

        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $tester->execute([], ['interactive' => true]);

        return $tester;
    }

    /**
     * Lance mergit:merge depuis B.
     *
     * @param array<string, mixed> $options Options de la commande (par défaut : --dry-run).
     * @param list<string> $inputs Réponses aux questions, dans l'ordre.
     * @param MergitSettings $settings Réglages du projet (post_deploy, keep).
     */
    private function merge(
        array $options = ['--dry-run' => true],
        array $inputs = [],
        bool $interactive = true,
        MergitSettings $settings = new MergitSettings(),
    ): CommandTester {
        $git       = new GitRunner();
        $snapshot  = new SnapshotWriter($git);
        $inspector = new ConflictInspector($git);
        $command   = new GitMergeCommand(
            $git,
            new MergitContext($this->source),
            new DeliveryBuilder($git, $snapshot),
            new MergeSimulator($git, $snapshot, $inspector),
            $inspector,
            new ProdMerger($git),
            new DependencyStore($git, $settings),
            new ProdConsole($git),
            new IgnoreChecker($git),
            new ProdIgnore($git),
            $settings,
        );

        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $tester->execute($options, ['interactive' => $interactive]);

        return $tester;
    }

    /** Livre B sur main du relais puis crée la prod par clone, comme après une première installation. */
    private function promoteAndCloneProd(): void
    {
        $git     = new GitRunner();
        $builder = new DeliveryBuilder($git, new SnapshotWriter($git));
        $builder->prepareRelay($this->relay);
        $delivery = $builder->build($this->source, $builder->fetchRelayTip($this->source, 'demo', $this->relay), null);

        $this->git(['push', '--quiet', $this->relay, "{$delivery->sha}:refs/heads/main"], $this->source);
        $this->git(['clone', '--quiet', $this->relay, $this->prod], $this->workspace);
        $this->git(['config', 'user.name', 'prod-mergit tests'], $this->prod);
        $this->git(['config', 'user.email', 'tests@example.invalid'], $this->prod);
    }

    /** Supprime le .git d'un dossier (git y laisse des fichiers en lecture seule, que Windows refuse de supprimer). */
    private function deleteGit(string $dir): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$dir}/.git", \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            @chmod($file->getPathname(), 0o777);
        }
        $this->filesystem->remove("{$dir}/.git");
    }

    /** @return string Valeur d'un trailer du dernier commit de la prod. */
    private function trailer(string $key): string { return $this->gitOutput(['show', '--no-patch', "--format=%(trailers:key={$key},valueonly)", 'HEAD'], $this->prod); }

    /** @return string Affichage sur une ligne : les blocs de SymfonyStyle coupent leurs messages à la largeur du terminal. */
    private static function flat(CommandTester $tester): string { return (string) preg_replace('/[\s!]+/', ' ', $tester->getDisplay()); }

    /** Contenu d'un fichier, fins de ligne ramenées à « \n » (git peut les convertir à l'extraction sous Windows). */
    private static function text(string $path): string { return str_replace("\r\n", "\n", (string) file_get_contents($path)); }

    /** @param list<string> $args */
    private function gitOutput(array $args, string $dir): string { return trim($this->git($args, $dir)->getOutput()); }
}
