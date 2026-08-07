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
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Déploiement « air-gapped » — mise en place de la prod avant le PREMIER déploiement.
 *
 * Pourquoi cette commande
 * -----------------------
 * Le premier déploiement était la seule étape restée manuelle : sept commandes git
 * à recopier sur le serveur, dont un chemin de relais à saisir sans se tromper. C'est
 * à la fois le moment le plus risqué du cycle et celui où l'on a le moins de repères,
 * puisque rien n'est encore en place. Or toutes les informations nécessaires sont
 * déjà dans le .env : autant les utiliser.
 *
 * Où elle s'exécute
 * -----------------
 * C'est la seule commande du flux prod à ne PAS travailler dans le dossier d'où on
 * la lance : elle agit sur HOST_TARGET_DIR. La raison est mécanique — si la prod a
 * besoin d'une baseline, c'est qu'elle est encore vierge, donc qu'elle n'a ni
 * `bin/console` ni le bundle dans son `vendor/`. On ne peut pas lancer une commande
 * depuis un dossier qui ne contient pas encore l'application. Elle se lance donc
 * depuis la copie décompressée, et vise la prod.
 *
 * Ce qu'elle fait, dans l'ordre
 * -----------------------------
 *   1. contrôle que git est là, que HOST_TARGET_DIR existe, et que HOST_REMOTE_DIR
 *      désigne un relais valide (sinon, c'est que « mergit:push » n'a pas encore eu lieu) ;
 *   2. initialise le dépôt de la prod sur la branche « main » ;
 *   3. déclare le remote vers le relais et récupère son contenu ;
 *   4. puis, selon l'état de la prod, l'un ou l'autre des deux traitements ci-dessous.
 *
 * Deux prods, deux traitements
 * ----------------------------
 * Prod **vierge** (aucun fichier) : elle reçoit directement le contenu du relais et
 * devient un clone à part entière. Aucun fichier n'étant en jeu, rien ne peut être
 * écrasé — et les déploiements suivants seront de simples avances rapides, sans
 * « histoires non liées » ni conflit artificiel. C'est ce cas qui rend la prod
 * autonome : sans code, elle n'aurait pas de quoi exécuter son propre bin/console.
 *
 * Prod **déjà en service** (des fichiers, mais pas de dépôt) : son état actuel est
 * photographié dans un commit « Baseline prod » et devient le point de départ. Rien
 * n'est écrasé, et la commande s'arrête là : confronter cet état au relais est le
 * travail de « mergit:merge », qui sait gérer les histoires non liées, les conflits et
 * la protection contre les suppressions.
 *
 * Garde-fou
 * ---------
 * Si la prod possède déjà un dossier `.git`, la commande refuse de s'exécuter :
 * rejouer une baseline réécrirait son point de départ. Dans ce cas, c'est
 * « mergit:merge » qu'il faut lancer, depuis la prod.
 */
#[AsCommand(
    name: 'mergit:baseline',
    description: "Prépare la prod au premier déploiement : dépôt, commit de référence et remote vers le relais.",
)]
final class GitBaselineCommand extends AbstractGitCommand
{
    /**
     * Déclare l'argument « name ».
     */
    protected function configure(): void
    {
        $this->addArgument(
            'name',
            InputArgument::OPTIONAL,
            "Nom du remote/relais (par défaut : déduit de HOST_REMOTE_DIR, puis de composer.json, puis du dossier).",
        );
    }

    /**
     * Met la prod en état de recevoir son premier déploiement.
     *
     * @param InputInterface  $input  Entrée console (argument « name »).
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Préparation de la prod au premier déploiement');

        // --- Étape 1 : git est-il présent ? -------------------------------------
        if (!$this->ensureGitIsAvailable()) {
            return Command::FAILURE;
        }

        // --- Étape 2 : où est la prod ? C'est elle qu'on prépare, pas ce dossier. -
        // La commande se lance depuis la copie décompressée : une prod vierge n'a ni
        // bin/console ni le bundle, on ne peut pas y ouvrir un terminal utile.
        $this->doSomethingTitle('Répertoire de la prod:');
        $this->startProcess();
        $targetDir = $this->env('HOST_TARGET_DIR');
        if (null === $targetDir) {
            $this->finishProcess('');
            $io->error("HOST_TARGET_DIR est absente ou vide. Définissez-la dans le .env.local (racine de la prod).");

            return Command::FAILURE;
        }
        if (!is_dir($targetDir)) {
            $this->finishProcess('');
            $io->error("HOST_TARGET_DIR pointe sur un dossier inexistant :\n  {$targetDir}\n\nCréez-le, ou corrigez la variable.");

            return Command::FAILURE;
        }
        $targetDir = rtrim(str_replace('\\', '/', $targetDir), '/');
        $this->finishProcess($targetDir);

        // --- Étape 3 : le relais existe-t-il déjà ? -------------------------------
        $this->doSomethingTitle('Dépôt relais (bare):');
        $this->startProcess();
        $relayDir = $this->relayPath();
        if (null === $relayDir) {
            $this->finishProcess('');
            $io->error("HOST_REMOTE_DIR est absente ou vide. Définissez-la dans le .env.local de la prod, avec la MÊME valeur que côté dév.");

            return Command::FAILURE;
        }
        if (!$this->isGitRepository($relayDir)) {
            $this->finishProcess('');
            $io->error(
                "Aucun dépôt valide au chemin du relais :\n  {$relayDir}\n\n"
                . "Le relais est créé par le premier « mergit:push » lancé côté dév. Lancez-le d'abord,\n"
                . "puis vérifiez que HOST_REMOTE_DIR a la même valeur ici et là-bas.",
            );

            return Command::FAILURE;
        }
        $this->finishProcess("valide : {$relayDir}");

        // --- Étape 4 : garde-fou — la prod est-elle déjà initialisée ? -----------
        // À partir d'ici, chaque appel git porte explicitement sur $targetDir : on
        // prépare la prod, pas le dossier depuis lequel on tape la commande.
        $this->doSomethingTitle('Dépôt git de la prod:');
        $this->startProcess();
        if (is_dir($targetDir . '/.git')) {
            $this->finishProcess('');
            $io->error(
                "La prod possède déjà un dépôt git : la baseline a donc déjà été posée.\n"
                . "  {$targetDir}\n\n"
                . "Rejouer une baseline réécrirait son point de départ. Pour appliquer un déploiement,\n"
                . "placez-vous dans ce dossier et lancez « php bin/console mergit:merge ».",
            );

            return Command::FAILURE;
        }
        if (!$this->git(['init'], $targetDir)->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Échec de « git init » dans la prod : {$targetDir}");

            return Command::FAILURE;
        }
        $this->advanceProcess();
        // Branche « main » dès maintenant, même sans commit (branche « non née »),
        // pour rester cohérent avec le relais créé par mergit:push.
        $this->git(['symbolic-ref', 'HEAD', 'refs/heads/main'], $targetDir);
        $this->finishProcess('initialisé sur « main »');

        // La prod était-elle réellement vierge, ou contient-elle déjà un site ?
        // Aucun .gitignore n'est encore en place : tout ce qui existe apparaît donc
        // comme non suivi, et une sortie vide signifie bien « aucun fichier ».
        $isEmpty = '' === trim($this->git(['status', '--porcelain'], $targetDir)->getOutput());

        // --- Étape 5 : remote vers le relais, puis récupération. ----------------
        $name = $this->resolveRemoteName($input->getArgument('name'));
        $this->doSomethingTitle("Remote « {$name} »:");
        $this->startProcess();
        $this->git(['remote', 'add', $name, $relayDir], $targetDir);
        $this->advanceProcess();
        $fetch = $this->git(['fetch', $name], $targetDir);
        if (!$fetch->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Échec de la récupération :\n" . trim($fetch->getErrorOutput()));

            return Command::FAILURE;
        }
        $this->finishProcess("relais récupéré depuis {$relayDir}");

        // --- Étape 6 : deux prods, deux traitements. ----------------------------
        return $isEmpty
            ? $this->populate($targetDir, $name)
            : $this->recordExistingState($targetDir);
    }

    /**
     * Prod vierge : on y recopie le relais, elle devient un clone à part entière.
     *
     * Aucun fichier n'est en jeu, donc rien ne peut être écrasé, et il n'y a pas de
     * commit de référence à poser : la prod adopte directement l'historique du relais.
     * L'effet secondaire est le plus précieux — les déploiements suivants seront de
     * simples avances rapides, sans « histoires non liées » ni conflit artificiel.
     *
     * @param string $targetDir Racine de la prod.
     * @param string $name      Nom du remote pointant sur le relais.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    private function populate(string $targetDir, string $name): int
    {
        $io = $this->io;
        if (null === $io) {
            return Command::FAILURE;
        }

        $this->doSomethingTitle('Prod vierge — mise en place du code:');
        $this->startProcess();
        $reset = $this->git(['reset', '--hard', "{$name}/main"], $targetDir);
        if (!$reset->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Échec de la mise en place du code :\n" . trim($reset->getErrorOutput() ?: $reset->getOutput()));

            return Command::FAILURE;
        }
        $tracked = count($this->lines($this->git(['ls-files'], $targetDir)->getOutput()));
        $this->finishProcess("{$tracked} fichier(s) déposés depuis le relais");

        $io->success("Prod initialisée à partir du relais.\n{$targetDir}");
        $io->writeln('La prod est un clone du relais : les prochains déploiements seront de simples avances rapides.');
        $io->newLine();

        $this->doSomethingTitle('Étape suivante, depuis ce dossier-ci:');
        $io->writeln('  php bin/console mergit:deps    # copie de vendor/ et node_modules/ vers la prod');
        $io->writeln('  <comment>(sans vendor/, la prod n’a pas de quoi exécuter son propre bin/console)</comment>');
        $io->newLine();
        $io->writeln("Ensuite, tout se pilote depuis <comment>{$targetDir}</comment>.");
        $io->newLine();

        return Command::SUCCESS;
    }

    /**
     * Prod déjà en service : son état actuel devient le point de départ.
     *
     * Rien n'est écrasé — le commit « Baseline prod » photographie l'existant, et
     * c'est « mergit:merge » qui confrontera ensuite cet état au relais.
     *
     * @param string $targetDir Racine de la prod.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    private function recordExistingState(string $targetDir): int
    {
        $io = $this->io;
        if (null === $io) {
            return Command::FAILURE;
        }

        $this->doSomethingTitle('Commit de référence:');
        $this->startProcess();
        if (!$this->git(['add', '-A'], $targetDir)->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Échec de « git add -A » dans la prod.");

            return Command::FAILURE;
        }
        $this->advanceProcess();

        if (!$this->git(['commit', '-m', 'Baseline prod'], $targetDir)->isSuccessful()) {
            $this->finishProcess('');
            $io->error(
                "Échec du commit de référence.\n"
                . "Vérifiez que git connaît une identité sur cette machine :\n"
                . "  git config --global user.name \"Deploiement\"\n"
                . "  git config --global user.email \"deploiement@local\"",
            );

            return Command::FAILURE;
        }
        $tracked = count($this->lines($this->git(['ls-files'], $targetDir)->getOutput()));
        $this->finishProcess("« Baseline prod » créé, {$tracked} fichier(s) suivi(s)");

        $io->success("Prod prête : le premier déploiement peut être appliqué.\n{$targetDir}");
        $io->writeln("L'état actuel de la prod a été photographié, rien n'a été écrasé.");
        $io->newLine();

        $this->doSomethingTitle('Étape suivante, depuis ce dossier-ci:');
        $io->writeln('  php bin/console mergit:deps    # copie de vendor/ et node_modules/ vers la prod');

        $io->newLine();
        $this->doSomethingTitle('Puis, depuis la prod:');
        $io->writeln([
            "  cd \"{$targetDir}\"",
            '  php bin/console mergit:diff    # relecture de ce qui va changer',
            '  php bin/console mergit:merge   # application',
        ]);
        $io->newLine();

        return Command::SUCCESS;
    }
}
