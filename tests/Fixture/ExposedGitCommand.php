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

namespace Clchevrin\ProdMergit\Tests\Fixture;

use Clchevrin\ProdMergit\Command\AbstractGitCommand;
use Clchevrin\ProdMergit\Model\ConflictReport;

/** Expose aux tests unitaires les utilitaires protégés d'AbstractGitCommand. */
final class ExposedGitCommand extends AbstractGitCommand
{
    /**
     * @param list<string> $items
     *
     * @return list<string>
     */
    public function callTruncate(array $items): array { return $this->truncate($items); }

    public function callFileLink(string $absolutePath, string $label): string { return $this->fileLink($absolutePath, $label); }

    /** @return list<string> */
    public function callConflictLines(ConflictReport $report, bool $clickable): array { return $this->conflictLines($report, $clickable); }
}
