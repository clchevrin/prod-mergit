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
 * Déploiement « air-gapped » — brancher la copie décompressée sur le relais.
 *
 * Pourquoi cette commande
 * -----------------------
 * Le `.git` que l'on trouve dans le dossier décompressé vient du poste de dév : son
 * remote pointe donc sur GitHub, ou sur un chemin du poste de dév — jamais sur le
 * relais du serveur. Il arrive aussi qu'il n'y ait pas de `.git` du tout, supprimé
 * avant la mise en archive ou après la décompression.
 *
 * « mergit:remote » traite ces deux cas, et rien d'autre :
 *   - dépôt présent → l'URL du remote est posée sur HOST_REMOTE_DIR ;
 *   - dépôt absent → le dépôt est réinitialisé sur « main », puis le remote ajouté.
 *
 * Elle ne commite pas, ne pousse pas, ne crée pas le relais. Elle dit au passage ce
 * qu'elle trouve au bout de HOST_REMOTE_DIR, ce qui oriente la suite : un relais déjà
 * peuplé se relit avec « mergit:preview », un relais absent sera créé par « mergit:push ».
 *
 * Verbosité
 * ---------
 *   - normal : l'état du relais, l'ancienne et la nouvelle URL du remote ;
 *   - `-v` : affiche en plus chaque commande `git` exécutée ;
 *   - `-vv` : affiche aussi la sortie brute de chaque commande `git`.
 */
#[AsCommand(
    name: 'mergit:remote',
    description: "Branche la copie décompressée sur le relais : remote posé sur HOST_REMOTE_DIR.",
)]
final class GitRemoteCommand extends AbstractGitCommand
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
     * Réinitialise le dépôt si besoin, puis pointe son remote sur le relais.
     *
     * @param InputInterface $input Entrée console (argument « name »).
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} en cas de succès, sinon {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Bascule du remote vers le relais');

        // --- Étape 1 : git est-il présent sur le système ? -----------------------
        if (!$this->ensureGitIsAvailable()) {
            return Command::FAILURE;
        }

        // --- Étape 2 : sans HOST_REMOTE_DIR, il n'y a pas de cible. --------------
        $remoteDir = $this->relayPath();
        if (null === $remoteDir) {
            $io->error("HOST_REMOTE_DIR est absente ou vide. Définissez-la dans le .env.local (ex. : HOST_REMOTE_DIR=\"C:/git/relais-monprojet\").");

            return Command::FAILURE;
        }

        // --- Étape 3 : que trouve-t-on au bout de HOST_REMOTE_DIR ? -------------
        // Rien n'est créé ici : le relais est l'affaire du premier « mergit:push ». On
        // se contente de nommer ce qu'on voit, parce que cela oriente la suite.
        $this->doSomethingTitle('Dépôt relais (bare):');
        $this->startProcess();
        $relayExists = $this->isGitRepository($remoteDir);
        $relayCommits  = 0;

        if ($relayExists) {
            $this->advanceProcess();
            // Un relais est un dépôt bare : sans copie de travail, il accepte d'être
            // poussé. Un dépôt ordinaire refuserait la mise à jour de sa branche
            // courante — inutile d'y brancher quoi que ce soit.
            if ('true' !== trim($this->git(['rev-parse', '--is-bare-repository'], $remoteDir)->getOutput())) {
                $this->finishProcess('');
                $io->error(
                    "Le chemin du relais est un dépôt git, mais pas un dépôt « bare » :\n  {$remoteDir}\n\n"
                    . "Un relais n'a pas de copie de travail. Là, HOST_REMOTE_DIR pointe probablement\n"
                    . "sur un clone ordinaire — voire sur le projet lui-même. Rien n'a été modifié.",
                );

                return Command::FAILURE;
            }
            $relayCommits = count($this->lines($this->git(['log', '--oneline', 'main'], $remoteDir)->getOutput()));
            $this->finishProcess(
                0 === $relayCommits
                    ? "présent mais vide : {$remoteDir}"
                    : "présent, {$relayCommits} commit(s) sur « main » : {$remoteDir}",
            );
        } else {
            $this->finishProcess("absent — « mergit:push » le créera : {$remoteDir}");
        }

        // --- Étape 4 : le dépôt local, réinitialisé s'il a disparu. --------------
        $this->doSomethingTitle('Dépôt git du dossier courant:');
        $this->startProcess();
        $reinitialised = !is_dir($this->projectDir . '/.git');

        if ($reinitialised) {
            if (!$this->git(['init'])->isSuccessful()) {
                $this->finishProcess('');
                $io->error("Échec de « git init » dans le dossier courant.");

                return Command::FAILURE;
            }
            // Nomme la branche « main » même avant le premier commit (branche « non née »).
            $this->git(['symbolic-ref', 'HEAD', 'refs/heads/main']);
            $this->finishProcess('absent → réinitialisé sur « main »');
        } else {
            $this->finishProcess('présent');
        }

        // --- Étape 5 : le remote, posé sur le relais. ---------------------------
        $name = $this->resolveRemoteName($input->getArgument('name'));
        $this->doSomethingTitle("Remote « {$name} »:");
        $this->startProcess();
        $existing = $this->git(['remote', 'get-url', $name]);
        $previousUrl = $existing->isSuccessful() ? trim($existing->getOutput()) : null;
        $this->advanceProcess();

        if (null === $previousUrl) {
            if (!$this->git(['remote', 'add', $name, $remoteDir])->isSuccessful()) {
                $this->finishProcess('');
                $io->error("Échec de l'ajout du remote « {$name} ».");

                return Command::FAILURE;
            }
            $this->finishProcess('remote ajouté');
        } elseif ($this->normalize($previousUrl) === $this->normalize($remoteDir)) {
            $this->finishProcess('déjà branché sur HOST_REMOTE_DIR');
        } else {
            if (!$this->git(['remote', 'set-url', $name, $remoteDir])->isSuccessful()) {
                $this->finishProcess('');
                $io->error("Échec de la mise à jour du remote « {$name} ».");

                return Command::FAILURE;
            }
            $this->finishProcess('URL remplacée');
        }

        $this->ioMap(array_filter([
            'ancienne URL' => $previousUrl ?? '',
            'nouvelle URL' => $remoteDir,
        ]));

        // --- Étape 6 : l'avertissement qui compte. ------------------------------
        // Un dépôt réinitialisé repart d'une histoire neuve. Si le relais a déjà reçu
        // des commits, git refusera le push : les deux histoires n'ont aucun ancêtre
        // commun. Mieux vaut le dire ici que sur l'échec de « mergit:push ».
        if ($reinitialised && $relayCommits > 0) {
            $io->warning(
                "Le dépôt de ce dossier vient d'être recréé : son historique est neuf, sans lien avec\n"
                . "celui du relais, qui compte déjà {$relayCommits} commit(s). « mergit:push » sera refusé\n"
                . "(non fast-forward).\n\n"
                . "Repartez d'une archive « mergit:pack » contenant le .git du poste de dév : c'est lui qui\n"
                . "rattache la copie à l'historique du relais.",
            );

            return Command::SUCCESS;
        }

        $io->success("Le dossier courant est branché sur le relais « {$name} ».");
        $io->writeln(
            $relayExists && $relayCommits > 0
                ? 'Pour relire ce qui partirait : <comment>php bin/console mergit:preview</comment>'
                : 'Le relais est vide : <comment>php bin/console mergit:push</comment> y déposera tout le projet.',
        );
        $io->newLine();

        return Command::SUCCESS;
    }

    /**
     * Normalise un chemin pour comparaison : séparateurs Windows et slash final.
     *
     * @param string $path Chemin à normaliser.
     *
     * @return string Chemin comparable.
     */
    private function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
