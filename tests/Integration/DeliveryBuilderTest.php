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
use Clchevrin\ProdMergit\Model\Delivery;
use Clchevrin\ProdMergit\Model\SourceCheck;
use Clchevrin\ProdMergit\Service\DeliveryBuilder;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\SnapshotWriter;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Côté B : dépôt, relais, garde-fou Source-HEAD, commit de livraison et référence temporaire.
 */
#[CoversClass(DeliveryBuilder::class)]
#[CoversClass(Delivery::class)]
final class DeliveryBuilderTest extends GitWorkspaceTestCase
{
    private string $source;
    private string $relay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = $this->workspace . '/b';
        $this->relay  = $this->workspace . '/relais';

        $this->initRepository($this->source);
        $this->writeFile($this->source, 'src/FactureController.php', "v1\n");
        $this->commitAll($this->source, 'v1 en dév');
    }

    // -------------------------------------------------------------------------
    //  Préparation de B et du relais
    // -------------------------------------------------------------------------

    public function testItCreatesTheBareRelayOnMainThenRecognisesIt(): void
    {
        self::assertTrue($this->builder()->prepareRelay($this->relay));
        self::assertSame('true', trim($this->git(['rev-parse', '--is-bare-repository'], $this->relay)->getOutput()));
        self::assertSame('refs/heads/main', trim($this->git(['symbolic-ref', 'HEAD'], $this->relay)->getOutput()));
        self::assertFalse($this->builder()->prepareRelay($this->relay));
    }

    public function testItRefusesARelayPathThatHoldsAWorkingCopy(): void
    {
        // Cas concret : MERGIT_RELAY_DIR recopié par erreur depuis MERGIT_TARGET_DIR, il désigne la prod.
        $prod = $this->workspace . '/prod';
        $this->initRepository($prod);
        $this->writeFile($prod, 'index.php', "prod\n");

        $this->expectException(DeploymentException::class);
        $this->expectExceptionMessage("n'est pas un relais");

        $this->builder()->prepareRelay($prod);
    }

    public function testItCreatesTheSourceRepositoryWhenTheArchiveHasNone(): void
    {
        $dir = $this->workspace . '/archive-sans-git';
        $this->writeFile($dir, 'index.php', "contenu\n");

        self::assertTrue($this->builder()->prepareSource($dir));
        self::assertDirectoryExists($dir . '/.git');
        self::assertFalse($this->builder()->prepareSource($dir));
    }

    // -------------------------------------------------------------------------
    //  Livraison
    // -------------------------------------------------------------------------

    public function testTheFirstDeliveryHasNoParentAndRecordsTheSourceHead(): void
    {
        $tip = $this->prepare();

        $delivery = $this->builder()->build($this->source, $tip, 'première');

        self::assertNull($tip);
        self::assertTrue($delivery->isNew());
        self::assertNull($delivery->parent);
        self::assertSame($this->head(), $delivery->sourceHead);
        self::assertMatchesRegularExpression('/^Livraison \d{4}-\d{2}-\d{2} \d{2}:\d{2} — première$/u', $this->subject($delivery->sha));
        self::assertSame($this->head(), $this->trailer($delivery->sha));
    }

    public function testTheDeliveryHoldsTheFolderWithoutMovingHeadOrTheIndex(): void
    {
        $this->writeFile($this->source, 'src/Ajout.php', "décompressé, jamais commité\n");
        $head  = $this->head();
        $index = md5_file($this->source . '/.git/index');

        $delivery = $this->builder()->build($this->source, $this->prepare(), null);

        self::assertSame($head, $this->head());
        self::assertSame($index, md5_file($this->source . '/.git/index'));
        self::assertStringContainsString('src/Ajout.php', $this->git(['ls-tree', '-r', '--name-only', $delivery->sha], $this->source)->getOutput());
    }

    public function testThePreviewNeverTouchesMainAndCanBeDropped(): void
    {
        $builder  = $this->builder();
        $delivery = $builder->build($this->source, $this->prepare(), null);

        $builder->publishPreview($this->source, 'demo', $delivery);

        self::assertSame($delivery->sha, trim($this->git(['rev-parse', DeliveryBuilder::PREVIEW_REF], $this->relay)->getOutput()));
        self::assertFalse($this->git(['rev-parse', '--verify', '--quiet', 'refs/heads/main'], $this->relay)->isSuccessful(), 'main ne doit pas être écrit.');

        $builder->dropPreview($this->relay);
        $builder->dropPreview($this->relay);

        self::assertSame('', trim($this->git(['for-each-ref', 'refs/mergit'], $this->relay)->getOutput()));
    }

    public function testANewDeliveryIsAnchoredOnTheLastOne(): void
    {
        $first = $this->deliverAndPromote();
        $this->writeFile($this->source, 'src/FactureController.php', "v2\n");
        $this->commitAll($this->source, 'v2 en dév');

        $tip      = $this->prepare();
        $delivery = $this->builder()->build($this->source, $tip, null);

        self::assertSame($first, $tip);
        self::assertSame($first, $delivery->parent);
        self::assertTrue($delivery->isNew());
    }

    public function testAnUnchangedFolderProducesNoNewCommit(): void
    {
        $first = $this->deliverAndPromote();

        $delivery = $this->builder()->build($this->source, $this->prepare(), null);

        self::assertFalse($delivery->isNew());
        self::assertSame($first, $delivery->sha);
    }

    // -------------------------------------------------------------------------
    //  Promotion sur main
    // -------------------------------------------------------------------------

    public function testFilesLeftOutAreReportedEvenWhenNothingElseChanged(): void
    {
        // La même archive est relivrée, et la prod garde toujours son .env.local : ce refus est à noter comme la première fois.
        $last = $this->deliverAndPromote();
        $this->writeFile($this->source, '.env.local', "dév\n");

        $delivery = $this->builder()->build($this->source, $last, null, null, ['.env.local'], ['/.env.local']);

        self::assertSame($last, $delivery->sha);
        self::assertSame(['/.env.local'], $delivery->keptLines);
    }

    public function testPromotionPutsTheDeliveryOnMain(): void
    {
        $builder  = $this->builder();
        $delivery = $builder->build($this->source, $this->prepare(), null);

        $builder->promote($this->source, 'demo', $delivery);

        self::assertSame($delivery->sha, $this->relayMain());
    }

    public function testAnUnchangedDeliveryNeedsNoPromotion(): void
    {
        $first    = $this->deliverAndPromote();
        $delivery = $this->builder()->build($this->source, $this->prepare(), null);

        $this->builder()->promote($this->source, 'demo', $delivery);

        self::assertSame($first, $this->relayMain());
    }

    public function testPromotionIsRefusedWhenAnotherDeliveryArrivedInTheMeantime(): void
    {
        // Deux livraisons lancées en même temps sur le même relais : la seconde à se poser trouve main déplacé.
        $this->deliverAndPromote();
        $this->writeFile($this->source, 'src/FactureController.php', "v2\n");
        $this->commitAll($this->source, 'v2 en dév');
        $builder = $this->builder();
        $mine    = $builder->build($this->source, $this->prepare(), null);
        $this->writeFile($this->source, 'src/Export.php', "livré par l'autre envoi\n");
        $other = $builder->build($this->source, $this->prepare(), 'autre envoi');
        $builder->promote($this->source, 'demo', $other);

        $this->expectException(DeploymentException::class);
        $this->expectExceptionMessage('Le relais a refusé la livraison');

        $builder->promote($this->source, 'demo', $mine);
    }

    // -------------------------------------------------------------------------
    //  Garde-fou Source-HEAD
    // -------------------------------------------------------------------------

    public function testTheGuardLetsAnArchiveThatContainsTheLastDeliveryThrough(): void
    {
        $this->deliverAndPromote();
        $this->writeFile($this->source, 'src/Export.php', "export\n");
        $this->commitAll($this->source, 'v2 en dév');

        self::assertSame(SourceCheck::Verified, $this->builder()->checkSource($this->source, $this->prepare()));
    }

    public function testTheGuardSpotsAnArchivePackedWithoutTheLastDelivery(): void
    {
        // Cas concret : Clément livre une v2 (Export.php ajouté). Un autre poste packe ensuite depuis
        // une branche qui ne l'a pas : sa livraison retirerait Export.php sans rien dire.
        $this->writeFile($this->source, 'src/Export.php', "export\n");
        $this->commitAll($this->source, 'v2 en dév');
        $this->deliverAndPromote();
        $this->git(['checkout', '--quiet', '-b', 'autre-poste', 'HEAD~1'], $this->source);
        $this->writeFile($this->source, 'src/Autre.php', "autre\n");
        $this->commitAll($this->source, 'Travail sans la v2');

        self::assertSame(SourceCheck::Diverged, $this->builder()->checkSource($this->source, $this->prepare()));
    }

    public function testASquashedPullRequestIsSpottedWithoutBlocking(): void
    {
        // Cas concret (bac à sable) : l'export est livré depuis sa branche, puis la pull request est fusionnée en « Squash and merge ».
        // main contient le même code sous un autre commit : le garde-fou ne peut pas le savoir, il laisse la question à la personne.
        $this->deliverAndPromote();
        $this->git(['checkout', '--quiet', '-b', 'export'], $this->source);
        $this->commitChanges($this->source, ['src/Export.php' => "export\n"], 'Export, étape 1');
        $this->commitChanges($this->source, ['src/Export.php' => "export complet\n"], 'Export, étape 2');
        $branch    = $this->head();
        $delivered = $this->deliverAndPromote();
        $this->git(['checkout', '--quiet', 'main'], $this->source);
        $this->git(['merge', '--quiet', '--squash', 'export'], $this->source);
        $this->git(['commit', '--quiet', '-m', 'Export (#12)'], $this->source);
        $this->git(['branch', '--quiet', '-D', 'export'], $this->source);

        self::assertSame($branch, $this->builder()->sourceHead($delivered, $this->source));
        self::assertSame(SourceCheck::Diverged, $this->builder()->checkSource($this->source, $this->prepare()));
    }

    public function testAnArchiveThatNeverSawTheLastDeliveryIsUnknown(): void
    {
        // Poste qui n'a pas récupéré la dernière livraison, ou .git recréé : son historique ne connaît pas du tout ce commit.
        $this->deliverAndPromote();
        $other = $this->workspace . '/autre-poste';
        $this->initRepository($other);
        $this->commitChanges($other, ['src/FactureController.php' => "v1\n"], 'v1, autre historique');
        $builder = $this->builder();
        $builder->prepareSource($other);

        self::assertSame(SourceCheck::Unknown, $builder->checkSource($other, $builder->fetchRelayTip($other, 'demo', $this->relay)));
    }

    public function testTheGuardIsSkippedWhenTheLastDeliveryPredatesTheTrailer(): void
    {
        // Relais alimenté par l'ancien « mergit:push » : son dernier commit ne porte pas de Source-HEAD.
        $this->builder()->prepareRelay($this->relay);
        $this->git(['push', '--quiet', $this->relay, 'HEAD:refs/heads/main'], $this->source);

        self::assertSame(SourceCheck::NoTrailer, $this->builder()->checkSource($this->source, $this->prepare()));
        self::assertNull($this->builder()->sourceHead($this->relayMain(), $this->relay));
    }

    public function testTheGuardCannotCheckAnArchiveWithoutHistory(): void
    {
        $this->deliverAndPromote();
        $archive = $this->workspace . '/archive-sans-git';
        $this->writeFile($archive, 'src/FactureController.php', "v2\n");
        $builder = $this->builder();
        $builder->prepareSource($archive);

        self::assertSame(SourceCheck::NoHistory, $builder->checkSource($archive, $builder->fetchRelayTip($archive, 'demo', $this->relay)));
    }

    public function testTheFirstDeliveryHasNothingToCheck(): void
    {
        self::assertSame(SourceCheck::FirstDelivery, $this->builder()->checkSource($this->source, $this->prepare()));
    }

    // -------------------------------------------------------------------------

    private function builder(): DeliveryBuilder
    {
        $git = new GitRunner();

        return new DeliveryBuilder($git, new SnapshotWriter($git));
    }

    /** Prépare le relais et renvoie la dernière livraison, comme mergit:merge avant de construire. */
    private function prepare(): ?string
    {
        $builder = $this->builder();
        $builder->prepareRelay($this->relay);

        return $builder->fetchRelayTip($this->source, 'demo', $this->relay);
    }

    /** Livre B puis place la livraison sur main du relais, comme le fera la fusion (lot 3). */
    private function deliverAndPromote(): string
    {
        $delivery = $this->builder()->build($this->source, $this->prepare(), null);
        $this->git(['push', '--quiet', $this->relay, "{$delivery->sha}:refs/heads/main"], $this->source);

        return $delivery->sha;
    }

    private function head(): string { return trim($this->git(['rev-parse', 'HEAD'], $this->source)->getOutput()); }

    private function relayMain(): string { return trim($this->git(['rev-parse', 'refs/heads/main'], $this->relay)->getOutput()); }

    private function subject(string $sha): string { return trim($this->git(['log', '-1', '--format=%s', $sha], $this->source)->getOutput()); }

    private function trailer(string $sha): string
    {
        return trim($this->git(['show', '--no-patch', '--format=%(trailers:key=Source-HEAD,valueonly)', $sha], $this->source)->getOutput());
    }
}
