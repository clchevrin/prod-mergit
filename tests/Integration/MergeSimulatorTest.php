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
use Clchevrin\ProdMergit\Model\ConflictSide;
use Clchevrin\ProdMergit\Model\ProdState;
use Clchevrin\ProdMergit\Model\Simulation;
use Clchevrin\ProdMergit\Service\ConflictInspector;
use Clchevrin\ProdMergit\Service\DeliveryBuilder;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\MergeSimulator;
use Clchevrin\ProdMergit\Service\SnapshotWriter;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Côté prod : simulation de la fusion d'une livraison, sans toucher aux fichiers.
 *
 * Chaque test monte B, le relais et la prod ; la livraison est construite et déposée sur la
 * référence temporaire du relais comme le fait mergit:merge.
 */
#[CoversClass(MergeSimulator::class)]
#[CoversClass(Simulation::class)]
final class MergeSimulatorTest extends GitWorkspaceTestCase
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
        $this->writeFile($this->source, 'src/Rapport.php', str_repeat("contenu stable du rapport\n", 20));
        $this->writeFile($this->source, 'src/FactureController.php', self::facture());
        $this->commitAll($this->source, 'v1 en dév');
    }

    public function testANewProdIsReportedAsToBeFilledFromTheDelivery(): void
    {
        $delivery = $this->deliver();
        $absent   = $this->simulate($delivery);

        self::assertSame(ProdState::Absent, $absent->prodState);
        self::assertTrue($absent->prodState->isNew());
        self::assertSame(['src/App.php', 'src/FactureController.php', 'src/Obsolete.php', 'src/Rapport.php'], $absent->added);
        self::assertDirectoryDoesNotExist($this->prod, 'La simulation ne crée jamais le dossier.');

        $this->filesystem->mkdir($this->prod);

        self::assertSame(ProdState::Empty, $this->simulate($delivery)->prodState);
        self::assertSame([], array_diff(scandir($this->prod) ?: [], ['.', '..']), 'Un dossier vide reste vide.');
    }

    public function testAProdWithoutGitGetsARepositoryButNoCommitAndNoChange(): void
    {
        // Cas concret : premier passage en v1 sur une appli en service, des fichiers mais pas de dépôt.
        $this->writeFile($this->prod, 'src/App.php', "v0 prod\n");
        $this->writeFile($this->prod, 'src/Rapport.php', str_repeat("contenu stable du rapport\n", 20));
        $this->writeFile($this->prod, 'uploads/photo.jpg', 'jpg');

        $simulation = $this->simulate($this->deliver());

        self::assertSame(ProdState::WithoutHistory, $simulation->prodState);
        self::assertSame(3, $simulation->prodFiles);
        self::assertNull($simulation->prodHead);
        self::assertTrue($simulation->repositoryCreated);
        self::assertTrue($simulation->unrelated);
        self::assertSame(['src/FactureController.php', 'src/Obsolete.php'], $simulation->added);
        self::assertCount(1, $simulation->conflicts->markers, 'Contenu différent des deux côtés, sans historique commun : conflit.');
        self::assertSame('src/App.php', $simulation->conflicts->markers[0]->path);
        self::assertSame([], $simulation->deleted, 'Un fichier propre à la prod (uploads) ne doit jamais partir.');

        self::assertFalse($this->git(['rev-parse', '--verify', '--quiet', 'HEAD'], $this->prod)->isSuccessful(), 'Aucun commit en prod.');
        self::assertSame("v0 prod\n", file_get_contents($this->prod . '/src/App.php'));
        self::assertSame($this->relay, trim($this->git(['remote', 'get-url', 'demo'], $this->prod)->getOutput()));
    }

    public function testChangesAreClassifiedAgainstWhatIsReallyInProd(): void
    {
        $this->promoteAndCloneProd();
        $this->writeFile($this->source, 'src/App.php', "v2\n");
        $this->writeFile($this->source, 'src/Export.php', "export\n");
        $this->filesystem->remove($this->source . '/src/Obsolete.php');
        $this->filesystem->rename($this->source . '/src/Rapport.php', $this->source . '/src/RapportMensuel.php');
        $this->commitAll($this->source, 'v2 en dév');

        $simulation = $this->simulate($this->deliver());

        self::assertSame(ProdState::Versioned, $simulation->prodState);
        self::assertSame(4, $simulation->prodFiles);
        self::assertSame(trim($this->git(['rev-parse', 'HEAD'], $this->prod)->getOutput()), $simulation->prodHead);
        self::assertFalse($simulation->unrelated);
        self::assertSame(['src/Export.php'], $simulation->added);
        self::assertSame(['src/App.php'], $simulation->modified);
        self::assertSame(['src/Obsolete.php'], $simulation->deleted);
        self::assertSame([['from' => 'src/Rapport.php', 'to' => 'src/RapportMensuel.php']], $simulation->renamed);
        self::assertTrue($simulation->conflicts->isSettled());
    }

    public function testUncommittedProdChangesAreSimulatedWithoutBeingCommitted(): void
    {
        // Correctif fait à chaud en prod sur la ligne 3, que dév modifie aussi : la simulation doit voir
        // le conflit, sans pour autant commiter le correctif ni toucher au fichier.
        $this->promoteAndCloneProd();
        $hotfix = str_replace("ligne 3\n", "ligne 3 corrigée en prod\n", self::facture());
        $this->writeFile($this->prod, 'src/FactureController.php', $hotfix);
        $this->writeFile($this->source, 'src/FactureController.php', str_replace("ligne 3\n", "ligne 3 dév\n", self::facture()));
        $this->commitAll($this->source, 'v2 en dév');
        $head   = trim($this->git(['rev-parse', 'HEAD'], $this->prod)->getOutput());
        $status = $this->git(['status', '--porcelain'], $this->prod)->getOutput();

        $simulation = $this->simulate($this->deliver());

        self::assertTrue($simulation->localChanges);
        self::assertCount(1, $simulation->conflicts->markers);
        self::assertSame(3, $simulation->conflicts->markers[0]->line);
        self::assertSame($head, trim($this->git(['rev-parse', 'HEAD'], $this->prod)->getOutput()));
        self::assertSame($status, $this->git(['status', '--porcelain'], $this->prod)->getOutput());
        self::assertSame($hotfix, file_get_contents($this->prod . '/src/FactureController.php'));
    }

    public function testADeletionInDevOfAFileFixedInProdIsAConflictNotADeletion(): void
    {
        $this->promoteAndCloneProd();
        $this->writeFile($this->prod, 'src/Obsolete.php', "obsolète + correctif prod\n");
        $this->commitAll($this->prod, 'Correctif prod');
        $this->filesystem->remove($this->source . '/src/Obsolete.php');
        $this->commitAll($this->source, 'v2 en dév');

        $simulation = $this->simulate($this->deliver());

        self::assertSame([], $simulation->deleted);
        self::assertCount(1, $simulation->conflicts->deletions);
        self::assertSame(ConflictSide::Dev, $simulation->conflicts->deletions[0]->deletedIn);
    }

    public function testAFileRenamedOnBothSidesIsOnlyAConflict(): void
    {
        $this->writeFile($this->source, 'src/Aide.php', str_replace('ligne', 'aide', self::facture()));
        $this->commitAll($this->source, 'Page d’aide');
        $this->promoteAndCloneProd();
        $this->git(['mv', 'src/Aide.php', 'src/Assistance.php'], $this->prod);
        $this->commitAll($this->prod, 'Renommé en prod');
        $this->git(['mv', 'src/Aide.php', 'src/Guide.php'], $this->source);
        $this->commitAll($this->source, 'Renommé en dév');

        $simulation = $this->simulate($this->deliver());

        self::assertSame('src/Guide.php', $simulation->conflicts->renames[0]->inDev ?? null);
        self::assertSame([], [...$simulation->added, ...$simulation->modified, ...$simulation->deleted, ...$simulation->renamed], 'Ni ajout, ni suppression à confirmer.');
    }

    public function testAProdThatAlreadyHasTheDeliveryHasNothingToDo(): void
    {
        $this->promoteAndCloneProd();

        self::assertTrue($this->simulate($this->deliver())->isNoop());
    }

    public function testAPreviewReplacedInTheMeantimeIsDetected(): void
    {
        // Deux dry-runs simultanés sur le même relais : le second a écrasé la référence temporaire.
        $mine = $this->deliver();
        $this->writeFile($this->source, 'src/App.php', "version d'un autre poste\n");
        $this->commitAll($this->source, 'autre poste');
        $this->deliver();
        $this->writeFile($this->prod, 'index.php', "prod\n");

        $this->expectException(DeploymentException::class);
        $this->expectExceptionMessage('remplacée pendant la simulation');

        $this->simulate($mine);
    }

    // -------------------------------------------------------------------------

    /** @return string Contrôleur de dix lignes, « ligne 1 » à « ligne 10 ». */
    private static function facture(): string { return implode('', array_map(static fn (int $n): string => "ligne {$n}\n", range(1, 10))); }

    private function simulator(): MergeSimulator
    {
        $git = new GitRunner();

        return new MergeSimulator($git, new SnapshotWriter($git), new ConflictInspector($git));
    }

    private function simulate(string $delivery): Simulation { return $this->simulator()->simulate($this->prod, 'demo', $this->relay, $delivery); }

    /** Construit la livraison de B et la dépose sur la référence temporaire du relais ; renvoie son commit. */
    private function deliver(): string
    {
        $git     = new GitRunner();
        $builder = new DeliveryBuilder($git, new SnapshotWriter($git));
        $builder->prepareRelay($this->relay);
        $delivery = $builder->build($this->source, $builder->fetchRelayTip($this->source, 'demo', $this->relay), null);
        $builder->publishPreview($this->source, 'demo', $delivery);

        return $delivery->sha;
    }

    /** Place la livraison de B sur main du relais, puis crée la prod par clone, comme après une première fusion. */
    private function promoteAndCloneProd(): void
    {
        $this->git(['push', '--quiet', $this->relay, $this->deliver() . ':refs/heads/main'], $this->source);
        $this->git(['clone', '--quiet', $this->relay, $this->prod], $this->workspace);
        $this->git(['config', 'user.name', 'prod-mergit tests'], $this->prod);
        $this->git(['config', 'user.email', 'tests@example.invalid'], $this->prod);
    }
}
