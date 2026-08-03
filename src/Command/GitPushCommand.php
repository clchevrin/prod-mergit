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
use Symfony\Component\Console\Helper\ProgressIndicator;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Déploiement « air-gapped » basé sur Git — côté SOURCE.
 *
 * Contexte
 * --------
 * Le serveur de production n'a ni SSH ni accès réseau (intranet isolé). Le seul
 * canal de transfert est un zip déposé à la main sur le serveur. Plutôt que de
 * copier-coller les fichiers à l'aveugle (lent, imprécis, source d'erreurs), on
 * utilise Git comme moteur de mise à jour : il calcule le différentiel et permet
 * une relecture fichier par fichier des changements appliqués à la prod.
 *
 * Rôle de cette commande
 * ----------------------
 * Elle ne gère que le côté SOURCE :
 *   1. elle commit l'état courant du projet en respectant le `.gitignore` : seul le
 *      CODE part par git. Les grosses dépendances (vendor/, node_modules/) en sont
 *      exclues et transférées à part par la commande « git:deps » ;
 *   2. elle pousse ce commit vers un dépôt relais local de type « bare », situé
 *      exactement à HOST_REMOTE_DIR (un relais par projet).
 *
 * Le côté CIBLE (fetch + merge dans la prod) est pris en charge par « git:merge »
 * et « git:audit ». Les commandes du premier déploiement (à faire à la main) sont
 * rappelées en fin d'exécution.
 *
 * Verbosité
 * ---------
 *   - normal : la liste des étapes et leur résultat (« ✓ » ou erreur) ;
 *   - `-v`   : affiche en plus chaque commande `git` réellement exécutée ;
 *   - `-vv`  : affiche aussi la sortie brute de chaque commande `git`.
 *
 * Variables d'environnement (.env / .env.local)
 * ---------------------------------------------
 *   HOST_REMOTE_DIR : chemin du dépôt relais bare de CE projet (ex. "C:/git/relais-monprojet").
 *   HOST_TARGET_DIR : emplacement de la prod, repris dans les instructions finales.
 */
#[AsCommand(
    name: 'git:push',
    description: "Commit le code (gitignore respecté) et le pousse vers le dépôt relais local.",
)]
final class GitPushCommand extends AbstractGitCommand
{
    /**
     * Déclare l'argument « name » et l'option « message ».
     */
    protected function configure(): void
    {
        $this
            ->addArgument(
                'name',
                InputArgument::OPTIONAL,
                "Nom du dépôt relais (par défaut : déduit de HOST_REMOTE_DIR, puis de composer.json, puis du dossier).",
            )
            ->addOption(
                'message',
                'm',
                InputOption::VALUE_REQUIRED,
                "Message de commit (par défaut : « Déploiement <date> »).",
            );
    }

    /**
     * Orchestration du déploiement côté source.
     *
     * Chaque étape est annoncée puis validée ; au moindre échec, un message d'erreur
     * explicite est affiché et la commande s'arrête avec {@see Command::FAILURE}.
     *
     * @param InputInterface  $input  Entrée console (argument « name », option « message »).
     * @param OutputInterface $output Sortie console (le niveau de verbosité en est déduit).
     *
     * @return int {@see Command::SUCCESS} en cas de succès, sinon {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);

        $io->title('Déploiement git vers le relais local');

        // --- Étape 1 : git est-il présent sur le système ? -----------------------
        $this->doSomethingTitle('Vérification de la présence de git:');
        $this->startProcess();
        $version = $this->git(['--version']);
        if (!$version->isSuccessful()) {
            $this->finishProcess("");
            $io->error("Git est introuvable dans le PATH. Installez-le (ou ajoutez-le au PATH) puis relancez.");
            return Command::FAILURE;
        }
        $this->finishProcess(trim($version->getOutput()) . ' détecté');

        // --- Étape 2 : les variables d'environnement sont-elles présentes ? ------
        $this->doSomethingTitle('Vérification des variables d’environnement:');
        $this->startProcess();
        $remoteBase = $this->env('HOST_REMOTE_DIR');
        $this->advanceProcess();
        $targetDir  = $this->env('HOST_TARGET_DIR');
        if (null === $remoteBase) {
            $this->finishProcess("");
            $io->error("HOST_REMOTE_DIR est absente ou vide. Définissez-la dans .env (ex. : HOST_REMOTE_DIR=\"C:/git/relais-monprojet\").");
            return Command::FAILURE;
        }
        if (null === $targetDir) {
            $this->finishProcess("");
            $io->error("HOST_TARGET_DIR est absente ou vide. Définissez-la dans .env (chemin de la prod).");
            return Command::FAILURE;
        }
        $this->finishProcess('HOST_REMOTE_DIR et HOST_TARGET_DIR présentes');

        // --- Étape 3 : nom de relais et chemin du dépôt --------------------------
        $remoteDir   = $this->relayPath(); // = HOST_REMOTE_DIR brut (trailing slash retiré)
        $projectName = $this->resolveRemoteName($input->getArgument('name'));

        $source = str_replace("\\", "/", $this->projectDir);
        $this->ioMap([
            "projet (<comment>source</comment>)" => $source,
            "relais (<comment>bare</comment>)  " => $remoteDir,
            "prod (<comment>cible</comment>)   " => $targetDir,
        ]);

        // --- Étape 4 : le projet est-il déjà un dépôt git ? ----------------------
        $this->doSomethingTitle('Dépôt git du projet:');
        $this->startProcess();
        if (!is_dir($this->projectDir . '/.git')) {
            if (!$this->git(['init'])->isSuccessful()) {
                $this->finishProcess("");
                $io->error("Échec de « git init » dans le projet.");
                return Command::FAILURE;
            }
            // Nomme la branche « main » même avant le premier commit (branche « non née »).
            $this->git(['symbolic-ref', 'HEAD', 'refs/heads/main']);
            $this->finishProcess('absent du dépot → initialisation sur « main »');
        } else {
            $this->finishProcess('dépot déjà présent');
        }

        // --- Étape 5 : le dépôt relais (bare) existe-t-il ? ----------------------
        $this->doSomethingTitle('Dépôt relais (bare):');
        $this->startProcess();
        if (!$this->isGitRepository($remoteDir)) {
            if (!$this->git(['init', '--bare', $remoteDir])->isSuccessful()) {
                $this->finishProcess("");
                $io->error("Échec de la création du dépôt relais : {$remoteDir}");
                return Command::FAILURE;
            }
            // HEAD du bare sur « main », sinon un futur clone du relais sortirait vide.
            $this->git(['symbolic-ref', 'HEAD', 'refs/heads/main'], $remoteDir);
            $this->finishProcess('absent du dépot → création');
        } else {
            $this->finishProcess('dépot déjà présent');
        }
        // --- Étape 6 : configuration du remote nommé d'après le projet -----------
        $this->doSomethingTitle("Configuration du remote « {$projectName} »:");
        $this->startProcess();
        if ($this->git(['remote', 'get-url', $projectName])->isSuccessful()) {
            $this->advanceProcess();
            $this->git(['remote', 'set-url', $projectName, $remoteDir]);
            $this->finishProcess('URL mise à jour');
        } else {
            $this->advanceProcess();
            $this->git(['remote', 'add', $projectName, $remoteDir]);
            $this->finishProcess('remote ajouté');
        }

        // --- Étape 7 : indexation — le .gitignore fait le tri ---------------------
        $this->doSomethingTitle('Indexation des fichiers (git add -A):');
        $this->startProcess();
        if (!$this->git(['add', '-A'])->isSuccessful()) {
            $this->advanceProcess();
            $io->error("Échec de « git add -A ».");
            return Command::FAILURE;
        }
        $this->finishProcess('fichiers indexés');

        // --- Étape 8 : commit, seulement s'il y a des changements ---------------
        // `git diff --cached --quiet` renvoie 0 (succès) lorsqu'il n'y a RIEN à committer.
        $this->doSomethingTitle('Commit:');
        $this->startProcess();
        $hasChanges = !$this->git(['diff', '--cached', '--quiet'])->isSuccessful();
        if ($hasChanges) {
            $this->advanceProcess();
            $message = $input->getOption('message') ?? ('Déploiement ' . date('Y-m-d H:i:s'));
            if (!$this->git(['commit', '-m', $message])->isSuccessful()) {
                $this->finishProcess("");
                $io->error("Échec du commit.");
                return Command::FAILURE;
            }
            $this->finishProcess("commit créé : « {$message} »");
        } else {
            $this->finishProcess("aucun changement (on pousse l'état déjà committé)");
        }

        // --- Étape 9 : push de la branche courante vers « main » sur le relais ---
        $this->doSomethingTitle('Push vers le relais:');
        $this->startProcess();
        $push = $this->git(['push', $projectName, 'HEAD:main']);
        if (!$push->isSuccessful()) {
            $this->finishProcess("");
            $io->error("Échec du push vers le relais :\n" . trim($push->getErrorOutput()));
            return Command::FAILURE;
        }
        $this->finishProcess("poussé sur {$projectName}/main");

        $io->success("Projet poussé vers le relais « {$projectName} ».");

        // --- Étape 10 : instructions pour la suite (premier déploiement) ---------
        $this->printNextSteps($projectName, $remoteDir, $targetDir);

        return Command::SUCCESS;
    }

    /**
     * Affiche les commandes du PREMIER déploiement, à exécuter à la main côté prod.
     *
     * Une fois ce socle posé, les déploiements suivants se font avec « git:merge »
     * puis « git:audit ».
     *
     * @param string $projectName Nom du remote/relais.
     * @param string $remoteDir   Chemin du dépôt relais (bare).
     * @param string $targetDir   Chemin de la prod.
     */
    private function printNextSteps(string $projectName, string $remoteDir, string $targetDir): void
    {
        $io = $this->io;
        if (null === $io) {
            return;
        }

        $io->section('Premier déploiement — à faire une fois, à la main, dans la prod');

        $this->doSomethingTitle('La prod n’a pas encore de .git :');
        $io->writeln([
            "  cd \"{$targetDir}\"",
            '  git init',
            '  git add -A',
            '  git commit -m "Baseline prod"',
            "  git remote add {$projectName} \"{$remoteDir}\"",
            "  git fetch {$projectName}",
            "  git merge {$projectName}/main --allow-unrelated-histories",
        ]);

        $io->newLine();
        $this->doSomethingTitle('Ensuite, les déploiements suivants se font avec :');
        $io->writeln([
            '  php bin/console git:deps',
            '  php bin/console git:merge',
            '  php bin/console git:audit',
        ]);
        $io->newLine();
    }
}
