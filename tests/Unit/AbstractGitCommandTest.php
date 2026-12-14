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

namespace Clchevrin\ProdMergit\Tests\Unit;

use Clchevrin\ProdMergit\Command\AbstractGitCommand;
use Clchevrin\ProdMergit\Model\ConflictReport;
use Clchevrin\ProdMergit\Model\ConflictSide;
use Clchevrin\ProdMergit\Model\DeletionConflict;
use Clchevrin\ProdMergit\Model\MarkerConflict;
use Clchevrin\ProdMergit\Tests\Fixture\ExposedGitCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Utilitaires d'affichage partagés par les commandes : listes, liens vers les fichiers, conflits.
 */
#[CoversClass(AbstractGitCommand::class)]
final class AbstractGitCommandTest extends TestCase
{
    public function testTruncateKeepsShortListsAndSummarisesLongOnes(): void
    {
        $command = new ExposedGitCommand('/projet');
        $long    = array_map(static fn (int $n): string => "src/Fichier{$n}.php", range(1, 45));

        self::assertSame(['a', 'b'], $command->callTruncate(['a', 'b']));
        self::assertCount(41, $command->callTruncate($long));
        self::assertSame('… et 5 autre(s)', $command->callTruncate($long)[40]);
    }

    public function testFileLinkEncodesSpacesAndAccentsButKeepsTheDriveLetter(): void
    {
        $path = 'C:/inetpub/app/templates/Récap été.html.twig';

        self::assertSame(
            "<href=file:///C:/inetpub/app/templates/R%C3%A9cap%20%C3%A9t%C3%A9.html.twig>{$path}:12</>",
            (new ExposedGitCommand('/projet'))->callFileLink($path, "{$path}:12"),
        );
    }

    public function testConflictLinesTellWhatEachFileNeeds(): void
    {
        $report  = new ConflictReport(
            [new MarkerConflict('src/App.php', 'C:/prod/src/App.php', 12, 2)],
            [new DeletionConflict('src/Export.php', ConflictSide::Dev), new DeletionConflict('src/Rapport.php', ConflictSide::Prod)],
            ['public/logo.png'],
        );
        $command = new ExposedGitCommand('/projet');

        self::assertSame(
            [
                'src/App.php — 2 bloc(s) à arbitrer',
                'src/Export.php — supprimé en dév, modifié en prod',
                'src/Rapport.php — supprimé en prod, modifié en dév',
                'public/logo.png — modifié des deux côtés, sans fusion ligne à ligne possible : une version à choisir',
            ],
            $command->callConflictLines($report, clickable: false),
        );
        self::assertSame(
            '<href=file:///C:/prod/src/App.php>C:/prod/src/App.php:12</> — 2 bloc(s) à arbitrer',
            $command->callConflictLines($report, clickable: true)[0],
        );
    }
}
