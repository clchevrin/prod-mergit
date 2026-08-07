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
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Déploiement « air-gapped » — application côté PROD (reconnexion + fetch + merge).
 *
 * À lancer dans la prod (le dépôt cible). Elle enchaîne :
 *
 *   1. Reconnexion robuste. Si le dossier `.git` de la prod a disparu, elle le
 *      réinitialise (git init + branche « main ») et recrée le remote à partir de
 *      HOST_REMOTE_DIR. Si le chemin du relais déduit du .env ne pointe sur aucun
 *      dépôt valide, elle alerte : il y a sans doute une divergence entre le .env de
 *      dev et celui de prod, à corriger en alignant HOST_REMOTE_DIR côté prod.
 *
 *   2. Fetch du relais.
 *
 *   3. Commit auto des modifications faites directement en prod et non commitées
 *      (« delta prod »), sinon git refuserait le merge.
 *
 *   4. Merge SANS suppression (par défaut) : les fichiers que dev a supprimés sont
 *      restaurés (le merge n'AJOUTE et ne MODIFIE que). Utiliser --delete pour laisser
 *      les suppressions de dev se propager.
 *        - aucun conflit → la fusion est finalisée ;
 *        - conflit       → la liste des fichiers est affichée ; on les édite à la main
 *          puis on finalise avec « mergit:audit ».
 *
 * Note : un fichier créé UNIQUEMENT en prod (jamais présent dans dev) n'est de toute
 * façon jamais supprimé par un merge — le no-delete protège en plus le cas où dev
 * supprime un fichier qui existait des deux côtés.
 */
#[AsCommand(
    name: 'mergit:merge',
    description: "Reconnecte si besoin, récupère le relais et fusionne dans la prod (sans suppression par défaut).",
)]
final class GitMergeCommand extends AbstractGitCommand
{
    /**
     * Déclare l'argument « name » et l'option « delete ».
     */
    protected function configure(): void
    {
        $this
            ->addArgument(
                'name',
                InputArgument::OPTIONAL,
                "Nom du remote/relais (par défaut : déduit de HOST_REMOTE_DIR, puis de composer.json, puis du dossier).",
            )
            ->addOption(
                'delete',
                null,
                InputOption::VALUE_NONE,
                "Laisse les suppressions venant de dev se propager (par défaut elles sont bloquées).",
            );
    }

    /**
     * Reconnecte la prod si besoin, récupère le relais et applique la fusion.
     *
     * @param InputInterface  $input  Entrée console (argument « name », option « delete »).
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} (même en cas de conflit : ils sont listés)
     *             ou {@see Command::FAILURE} sur erreur réelle.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Fusion du relais dans la prod');

        $allowDelete = (bool) $input->getOption('delete');
        $name = $this->resolveRemoteName($input->getArgument('name'));

        // --- Étape 1 : la prod a-t-elle encore son .git ? Sinon on réinitialise. --
        $this->doSomethingTitle('Dépôt git de la prod:');
        $this->startProcess();
        $reinit = false;
        if (!is_dir($this->projectDir . '/.git')) {
            if (!$this->git(['init'])->isSuccessful()) {
                $this->finishProcess('');
                $io->error("Échec de « git init » dans la prod.");

                return Command::FAILURE;
            }
            // Branche « main » même sans commit (branche « non née »).
            $this->git(['symbolic-ref', 'HEAD', 'refs/heads/main']);
            $reinit = true;
            $this->finishProcess('.git absent → réinitialisé sur « main »');
        } else {
            $this->finishProcess('présent');
        }

        // --- Étape 2 : le remote existe-t-il ? Sinon on le (re)crée depuis l'env. --
        $this->doSomethingTitle("Remote « {$name} »:");
        $this->startProcess();
        if (!$this->git(['remote', 'get-url', $name])->isSuccessful()) {
            $relayDir = $this->relayPath();
            if (null === $relayDir) {
                $this->finishProcess('');
                $io->error("Remote « {$name} » absent et HOST_REMOTE_DIR introuvable : impossible de reconnecter. Définis HOST_REMOTE_DIR dans le .env de la prod.");

                return Command::FAILURE;
            }
            $this->advanceProcess();
            $this->git(['remote', 'add', $name, $relayDir]);
            $this->finishProcess('remote (re)créé depuis HOST_REMOTE_DIR');
        } else {
            $this->finishProcess('déjà configuré');
        }

        // --- Étape 3 : le relais pointé est-il un dépôt valide ? -----------------
        $this->doSomethingTitle('Validité du relais:');
        $this->startProcess();
        $url = trim($this->git(['remote', 'get-url', $name])->getOutput());
        if (!$this->isGitRepository($url)) {
            $this->finishProcess('');
            $io->error(
                "Aucun dépôt valide trouvé au chemin du relais :\n  {$url}\n\n"
                . "Il y a probablement une divergence entre le .env de dev et celui de prod.\n"
                . "Pour corriger : aligne HOST_REMOTE_DIR dans le .env de la prod sur la valeur utilisée côté dev.",
            );

            return Command::FAILURE;
        }
        $this->finishProcess("relais valide : {$url}");

        // --- Étape 4 : fetch. ----------------------------------------------------
        $this->doSomethingTitle("Récupération depuis « {$name} »:");
        $this->startProcess();
        $fetch = $this->git(['fetch', $name]);
        if (!$fetch->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Échec du fetch :\n" . trim($fetch->getErrorOutput()));

            return Command::FAILURE;
        }
        $this->finishProcess('relais récupéré');

        // --- Étape 5 : modifs locales non commitées ? On les commit (delta prod). -
        $this->doSomethingTitle('Modifications locales en prod:');
        $this->startProcess();
        if ('' !== trim($this->git(['status', '--porcelain'])->getOutput())) {
            $this->advanceProcess();
            $this->git(['add', '-A']);
            if (!$this->git(['commit', '-m', 'Delta prod (modifs locales avant merge)'])->isSuccessful()) {
                $this->finishProcess('');
                $io->error("Échec du commit du delta prod.");

                return Command::FAILURE;
            }
            $this->finishProcess('modifs locales commitées (delta prod)');
        } else {
            $this->finishProcess('aucune modif locale en attente');
        }

        // --- Étape 6 : merge SANS auto-commit (pour restaurer les suppressions). --
        $this->doSomethingTitle('Fusion:');
        $this->startProcess();
        $args = ['merge', '--no-commit', '--no-ff'];
        // Pas d'ancêtre commun (premier déploiement, ou .git recréé) → on l'autorise.
        if (!$this->git(['merge-base', 'HEAD', "{$name}/main"])->isSuccessful()) {
            $args[] = '--allow-unrelated-histories';
        }
        $args[] = "{$name}/main";
        $merge = $this->git($args);
        $this->advanceProcess();

        // Un merge est-il réellement en cours ? (MERGE_HEAD)
        if (!$this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'])->isSuccessful()) {
            if ($merge->isSuccessful()) {
                $this->finishProcess('déjà à jour');
                $io->success('Prod déjà à jour, rien à fusionner.');

                return Command::SUCCESS;
            }
            $this->finishProcess('');
            $io->error("Échec du merge :\n" . trim($merge->getErrorOutput() ?: $merge->getOutput()));

            return Command::FAILURE;
        }
        $this->finishProcess('fusion en cours');

        // --- Étape 7 : no-delete (défaut) — restaurer ce que dev supprimait. ------
        if (!$allowDelete) {
            $this->doSomethingTitle('Protection contre les suppressions:');
            $this->startProcess();
            $deleted = $this->lines($this->git(['diff', '--cached', '--name-only', '--diff-filter=D'])->getOutput());
            foreach ($deleted as $file) {
                $this->advanceProcess();
                $this->git(['checkout', 'HEAD', '--', $file]);
            }
            $this->finishProcess(
                [] === $deleted
                    ? 'aucune suppression à bloquer'
                    : count($deleted) . ' fichier(s) supprimé(s) par dev : conservé(s) (--delete pour autoriser)',
            );
        }

        // --- Étape 8 : reste-t-il des conflits de contenu ? ----------------------
        $conflicts = $this->lines($this->git(['diff', '--name-only', '--diff-filter=U'])->getOutput());
        if ([] !== $conflicts) {
            $io->warning('Conflits à résoudre dans :');
            $io->listing($conflicts);
            $io->writeln('Résous-les à la main (notepad / VSCode), puis lance :');
            $io->writeln('  <comment>php bin/console mergit:audit</comment>');

            return Command::SUCCESS;
        }

        // --- Étape 9 : aucun conflit → on finalise la fusion. --------------------
        $this->doSomethingTitle('Finalisation:');
        $this->startProcess();
        if (!$this->git(['commit', '--no-edit'])->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Échec du commit de fusion.");

            return Command::FAILURE;
        }
        $this->finishProcess('fusion finalisée');
        $io->success('Prod à jour, aucun conflit' . ($reinit ? ' (prod reconnectée après perte du .git)' : '') . '.');

        return Command::SUCCESS;
    }
}