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

namespace Clchevrin\ProdMergit\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Déploiement « air-gapped » — sortie de secours d'une fusion en cours.
 *
 * Pourquoi cette commande
 * -----------------------
 * Quand « mergit:merge » s'arrête sur des conflits, la prod reste dans un état
 * intermédiaire : les fichiers portent des marqueurs « <<<<<<< » et le dépôt attend
 * une décision. « mergit:audit » ne sait que terminer la fusion. Si les conflits sont
 * trop nombreux, ou si l'on préfère traiter le problème côté dév puis repousser un
 * relais propre, il faut pouvoir faire machine arrière : c'est le rôle de cette
 * commande.
 *
 * Ce qu'elle fait
 * ---------------
 * Elle annule la fusion en cours et remet les fichiers dans l'état qu'ils avaient
 * juste avant, marqueurs de conflit compris.
 *
 * Ce qu'elle ne fait PAS
 * ----------------------
 *   - elle ne supprime pas le commit « Delta prod » créé par « mergit:merge » avant la
 *     fusion : ce commit protège les modifications faites directement sur le serveur,
 *     et il doit être conservé ;
 *   - elle ne touche pas aux dépendances copiées par « mergit:deps » (vendor/,
 *     node_modules/), qui sont hors git ;
 *   - pour défaire une fusion déjà terminée, ce n'est pas elle mais « mergit:rollback ».
 */
#[AsCommand(
    name: 'mergit:abort',
    description: "Abandonne la fusion en cours et remet les fichiers dans leur état d'avant.",
)]
final class GitAbortCommand extends AbstractGitCommand
{
    /**
     * Annule la fusion en cours, si tant est qu'il y en ait une.
     *
     * @param InputInterface  $input  Entrée console.
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Abandon de la fusion');

        if (!is_dir($this->projectDir . '/.git')) {
            $io->error("Ce dossier n'est pas un dépôt git : il n'y a aucune fusion à abandonner.");

            return Command::FAILURE;
        }

        // --- Étape 1 : une fusion est-elle réellement en cours ? (MERGE_HEAD) ----
        $this->doSomethingTitle('Fusion en cours ?:');
        $this->startProcess();
        if (!$this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'])->isSuccessful()) {
            $this->finishProcess('aucune');
            $io->success('Aucune fusion en cours — rien à abandonner.');

            return Command::SUCCESS;
        }
        $this->finishProcess('oui');

        // --- Étape 2 : ce qui va être abandonné, pour que ce soit dit. -----------
        $conflicts = $this->lines($this->git(['diff', '--name-only', '--diff-filter=U'])->getOutput());
        if ([] !== $conflicts) {
            $this->doSomethingTitle('Fichiers en conflit qui seront réinitialisés:');
            $io->listing($conflicts);
        }

        // --- Étape 3 : annulation. ----------------------------------------------
        $this->doSomethingTitle('Annulation:');
        $this->startProcess();
        $abort = $this->git(['merge', '--abort']);
        if (!$abort->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Échec de l'abandon :\n" . trim($abort->getErrorOutput() ?: $abort->getOutput()));

            return Command::FAILURE;
        }
        $this->advanceProcess();

        // --- Étape 4 : contrôle — plus aucune fusion ne doit être en cours. ------
        if ($this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'])->isSuccessful()) {
            $this->finishProcess('');
            $io->error("La fusion est toujours en cours après l'abandon. Vérifiez l'état du dépôt à la main (git status).");

            return Command::FAILURE;
        }
        $this->finishProcess('fusion abandonnée');

        $io->success('Fusion abandonnée, la prod est revenue à son état d’avant.');
        $io->writeln('Le commit « Delta prod » (modifications faites sur le serveur) est conservé, c’est voulu.');
        $io->writeln('Pour relancer la fusion : <comment>php bin/console mergit:merge</comment>');
        $io->newLine();

        return Command::SUCCESS;
    }
}
