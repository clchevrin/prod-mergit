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
 * Déploiement « air-gapped » — retour à l'état antérieur à la dernière fusion.
 *
 * Pourquoi cette commande
 * -----------------------
 * Le paquet est prudent AVANT la fusion (les suppressions sont bloquées par défaut,
 * « mergit:diff » permet de relire). Il ne l'était pas APRÈS : une fois « mergit:merge »
 * terminé, plus rien ne permettait de revenir en arrière alors que l'historique git
 * contient précisément ce qu'il faut pour le faire. Sur une production coupée du
 * réseau, qu'on ne peut pas restaurer d'un clic, ce filet manquait.
 *
 * Comment elle procède
 * --------------------
 *   1. elle repère le dernier commit de fusion de l'historique ;
 *   2. elle affiche ce qui va être retiré, puis demande confirmation ;
 *   3. elle pose un tag « avant-rollback-<horodatage> » sur l'état courant, de sorte
 *      que rien n'est réellement perdu et que l'opération reste réversible ;
 *   4. elle remet les fichiers dans l'état du premier parent de la fusion, c'est-à-dire
 *      la prod telle qu'elle était avant que le relais ne soit appliqué.
 *
 * Limite à connaître
 * ------------------
 * Seul ce qui est suivi par git revient en arrière. Les dépendances copiées par
 * « mergit:deps » (vendor/, node_modules/) sont hors git : elles restent dans la version
 * qui vient d'être déployée. Si le retour arrière porte sur un changement de version
 * de dépendances, il faut aussi relancer « mergit:deps » depuis un poste de dév aligné.
 *
 * En cas de fusion NON terminée (conflits en attente), ce n'est pas cette commande
 * qu'il faut mais « mergit:abort ».
 */
#[AsCommand(
    name: 'mergit:rollback',
    description: "Annule la dernière fusion et remet la prod dans l'état qui la précédait.",
)]
final class GitRollbackCommand extends AbstractGitCommand
{
    /**
     * Repère la dernière fusion et, après confirmation, y ramène la prod.
     *
     * @param InputInterface  $input  Entrée console.
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Retour arrière sur la dernière fusion');

        if (!is_dir($this->projectDir . '/.git')) {
            $io->error("Ce dossier n'est pas un dépôt git : il n'y a rien à annuler.");

            return Command::FAILURE;
        }

        // --- Étape 1 : une fusion inachevée doit être traitée par mergit:abort. -----
        if ($this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'])->isSuccessful()) {
            $io->error(
                "Une fusion est encore en cours : il n'y a rien à annuler, il y a une fusion à terminer ou à abandonner.\n"
                . "  - pour la terminer  : php bin/console mergit:audit\n"
                . "  - pour l'abandonner : php bin/console mergit:abort",
            );

            return Command::FAILURE;
        }

        // --- Étape 2 : localiser le dernier commit de fusion. --------------------
        $this->doSomethingTitle('Dernière fusion:');
        $this->startProcess();
        $merge = trim($this->git(['rev-list', '--merges', '-n', '1', 'HEAD'])->getOutput());
        if ('' === $merge) {
            $this->finishProcess('');
            $io->error("Aucune fusion dans l'historique : la prod n'a encore jamais reçu de déploiement à annuler.");

            return Command::FAILURE;
        }
        $this->advanceProcess();

        // Le premier parent d'un commit de fusion, c'est la prod avant le merge.
        $target = trim($this->git(['rev-parse', "{$merge}^1"])->getOutput());
        if ('' === $target) {
            $this->finishProcess('');
            $io->error("Impossible de déterminer l'état antérieur à la fusion {$merge}.");

            return Command::FAILURE;
        }
        $label = trim($this->git(['log', '-1', '--pretty=format:%h — %ad — %s', '--date=format:%d/%m/%Y %H:%M', $merge])->getOutput());
        $this->finishProcess($label);

        // --- Étape 3 : annoncer précisément ce qui disparaît. --------------------
        $removed = $this->lines($this->git(['log', '--oneline', "{$target}..HEAD"])->getOutput());
        $files   = $this->lines($this->git(['diff', '--name-only', "{$target}..HEAD"])->getOutput());

        $this->doSomethingTitle('Commits qui seront retirés:');
        $io->listing([] === $removed ? ['aucun'] : $removed);

        $this->ioMap([
            'fichiers impactés  ' => (string) count($files),
            'état visé          ' => substr($target, 0, 7),
        ]);

        $io->warning(
            "Les dépendances copiées par « mergit:deps » (vendor/, node_modules/) ne sont pas concernées :\n"
            . "elles resteront dans la version actuellement déployée.",
        );

        // --- Étape 4 : confirmation. En non-interactif, on ne fait rien. ---------
        if (!$io->confirm('Confirmer le retour arrière ?', false)) {
            $io->writeln('Retour arrière annulé, rien n’a été modifié.');
            $io->newLine();

            return Command::SUCCESS;
        }

        // --- Étape 5 : filet de sécurité — l'état courant est étiqueté. ----------
        $this->doSomethingTitle('Sauvegarde de l’état courant:');
        $this->startProcess();
        $tag = 'avant-rollback-' . date('Ymd-His');
        if (!$this->git(['tag', $tag, 'HEAD'])->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Impossible de poser le tag de sauvegarde « {$tag} ». Retour arrière interrompu, rien n'a été modifié.");

            return Command::FAILURE;
        }
        $this->finishProcess("tag « {$tag} » posé");

        // --- Étape 6 : retour effectif. -----------------------------------------
        $this->doSomethingTitle('Retour arrière:');
        $this->startProcess();
        $reset = $this->git(['reset', '--hard', $target]);
        if (!$reset->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Échec du retour arrière :\n" . trim($reset->getErrorOutput() ?: $reset->getOutput()));

            return Command::FAILURE;
        }
        $this->finishProcess('prod ramenée à l’état d’avant la fusion');

        $io->success('Retour arrière effectué.');
        $io->writeln("Pour revenir sur cette décision : <comment>git reset --hard {$tag}</comment>");
        $io->writeln('Pour redéployer : <comment>php bin/console mergit:diff</comment> puis <comment>php bin/console mergit:merge</comment>');
        $io->newLine();

        return Command::SUCCESS;
    }
}
