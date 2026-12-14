<?php

/*
 * Ce fichier fait partie du paquet prod-mergit.
 *
 * Copyright (c) 2026 Communauté d'agglomération du Saint-Quentinois
 *
 * Licensed under the EUPL
 *
 * Vous pouvez obtenir une copie de la Licence à l'adresse :
 * https://interoperable-europe.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Clchevrin\ProdMergit\Console;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\FormatterHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Style de sortie des commandes mergit : celui de Symfony, sauf pour les erreurs en mode -q.
 *
 * Symfony promet pour -q « seules les erreurs s'affichent », mais ne tient la promesse que pour les exceptions qui
 * remontent jusqu'à lui. Les commandes mergit attrapent les leurs et les affichent avec error() : sans ce style, un
 * « mergit:pack -q » dont l'archive dépasse la taille maximale échouerait sans un mot. En -q, l'erreur part donc sur
 * la sortie d'erreur, comme celles de Symfony ; seul --silent fait tout taire.
 */
final class MergitStyle extends SymfonyStyle
{
    /** @param OutputInterface $target Sortie console, gardée pour atteindre sa sortie d'erreur en -q. */
    public function __construct(InputInterface $input, private readonly OutputInterface $target)
    {
        parent::__construct($input, $target);
    }

    /** @param string|list<string> $message Message d'erreur, éventuellement sur plusieurs lignes. */
    public function error(string|array $message): void
    {
        if (!$this->isQuiet()) {
            parent::error($message);

            return;
        }

        $lines  = explode("\n", '[ERROR] ' . implode("\n", (array) $message));
        $output = $this->target instanceof ConsoleOutputInterface ? $this->target->getErrorOutput() : $this->target;
        $output->writeln((new FormatterHelper())->formatBlock(array_map(OutputFormatter::escape(...), $lines), 'error', true), OutputInterface::VERBOSITY_QUIET);
    }
}
