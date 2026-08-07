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
 * Déploiement « air-gapped » — contrôle de l'environnement AVANT toute opération.
 *
 * Pourquoi cette commande
 * -----------------------
 * La panne la plus fréquente de ce flux est une divergence de HOST_REMOTE_DIR entre
 * le poste de dév et la production : les deux .env.local désignent des chemins
 * différents, et le relais poussé d'un côté n'est pas celui lu de l'autre. Sans
 * cette commande, l'anomalie n'apparaît qu'au milieu de « mergit:merge », donc sur le
 * serveur, en pleine opération.
 *
 * « mergit:check » réunit tous ces contrôles au même endroit et n'applique rien : elle
 * se contente de lire. Le seul écrit qu'elle produit est un « fetch » vers FETCH_HEAD,
 * qui ne touche ni les fichiers du projet ni la configuration du dépôt.
 *
 * Ce qu'elle vérifie
 * ------------------
 *   1. git est accessible dans le PATH ;
 *   2. HOST_REMOTE_DIR et HOST_TARGET_DIR sont définies, et la cible existe ;
 *   3. le dossier courant est un dépôt git ;
 *   4. le chemin du relais pointe bien sur un dépôt git valide ;
 *   5. le remote configuré est aligné sur HOST_REMOTE_DIR (détection de la divergence) ;
 *   6. aucune fusion n'est restée en suspens, et l'état de travail est propre ;
 *   7. l'écart de commits entre le dépôt courant et le relais.
 *
 * Elle sort en échec dès qu'un point bloquant est relevé, pour rester utilisable
 * dans un script.
 */
#[AsCommand(
    name: 'mergit:check',
    description: "Contrôle l'environnement de déploiement et signale les anomalies, sans rien appliquer.",
)]
final class GitCheckCommand extends AbstractGitCommand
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
     * Déroule les contrôles et affiche un récapitulatif des anomalies.
     *
     * @param InputInterface  $input  Entrée console (argument « name »).
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} si tout est en ordre, sinon {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Contrôle de l’environnement de déploiement');

        /** @var list<string> $problems Anomalies bloquantes relevées au fil des contrôles. */
        $problems = [];

        // --- 1. git est-il utilisable ? Sans lui, rien d'autre n'a de sens. ------
        if (!$this->ensureGitIsAvailable()) {
            return Command::FAILURE;
        }

        // --- 2. Variables d'environnement. ---------------------------------------
        $this->doSomethingTitle('Variables d’environnement:');
        $remoteBase = $this->env('HOST_REMOTE_DIR');
        $targetDir  = $this->env('HOST_TARGET_DIR');

        if (null === $remoteBase) {
            $problems[] = "HOST_REMOTE_DIR est absente ou vide : définissez-la dans le .env.local (chemin du dépôt relais bare).";
            $io->writeln('   - HOST_REMOTE_DIR : <error>absente</error>');
        } else {
            $this->ioMap(['HOST_REMOTE_DIR' => $remoteBase]);
        }

        if (null === $targetDir) {
            $problems[] = "HOST_TARGET_DIR est absente ou vide : définissez-la dans le .env.local (racine de la prod).";
            $io->writeln('   - HOST_TARGET_DIR : <error>absente</error>');
        } elseif (!is_dir($targetDir)) {
            $problems[] = "HOST_TARGET_DIR pointe sur un dossier inexistant : {$targetDir}";
            $io->writeln("   - HOST_TARGET_DIR : <error>{$targetDir} (dossier inexistant)</error>");
        } else {
            $this->ioMap(['HOST_TARGET_DIR' => $targetDir]);
        }

        // --- 3. Le dossier courant est-il un dépôt git ? --------------------------
        $this->doSomethingTitle('Dépôt git courant:');
        $this->startProcess();
        $isRepository = is_dir($this->projectDir . '/.git');
        if ($isRepository) {
            $this->finishProcess('présent');
        } else {
            $this->finishProcess('absent');
            $io->writeln('     Dans la copie décompressée, « mergit:remote » ou « mergit:push » le créera.');
            $io->writeln('     Pour la prod, c’est « mergit:baseline » — lancée depuis la copie décompressée.');
        }

        // --- 4. Le relais existe-t-il réellement ? -------------------------------
        $relayDir = $this->relayPath();
        if (null !== $relayDir) {
            $this->doSomethingTitle('Dépôt relais (bare):');
            $this->startProcess();
            if ($this->isGitRepository($relayDir)) {
                $this->finishProcess("valide : {$relayDir}");
            } else {
                $this->finishProcess('');
                $problems[] = "Aucun dépôt git valide au chemin du relais : {$relayDir}. "
                    . "Soit le premier « mergit:push » n'a pas encore eu lieu, soit HOST_REMOTE_DIR diverge entre dév et prod.";
                $io->writeln("   - relais : <error>introuvable ou invalide ({$relayDir})</error>");
            }
        }

        // --- 5. Le remote est-il configuré, et aligné sur HOST_REMOTE_DIR ? ------
        $name          = $this->resolveRemoteName($input->getArgument('name'));
        $configuredUrl = null;

        if ($isRepository) {
            $this->doSomethingTitle("Remote « {$name} »:");
            $this->startProcess();
            $remote = $this->git(['remote', 'get-url', $name]);
            if (!$remote->isSuccessful()) {
                $this->finishProcess('non configuré (il sera recréé depuis HOST_REMOTE_DIR)');
            } else {
                $configuredUrl = trim($remote->getOutput());
                $this->advanceProcess();
                // Comparaison tolérante aux séparateurs Windows et au slash final.
                $normalize = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/');
                if (null !== $relayDir && $normalize($configuredUrl) !== $normalize($relayDir)) {
                    $this->finishProcess('');
                    $problems[] = "Le remote « {$name} » pointe sur « {$configuredUrl} » alors que HOST_REMOTE_DIR vaut « {$relayDir} ». "
                        . "Alignez les deux, sinon la fusion s'appliquera depuis le mauvais dépôt.";
                    $io->writeln("   - remote : <error>{$configuredUrl}</error>");
                    $io->writeln("   - .env   : <error>{$relayDir}</error>");
                } else {
                    $this->finishProcess("aligné sur HOST_REMOTE_DIR");
                }
            }
        }

        // --- 6. État du dépôt : fusion en suspens, modifications non commitées. ---
        if ($isRepository) {
            $this->doSomethingTitle('État du dépôt:');
            $this->startProcess();
            $mergeInProgress = $this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'])->isSuccessful();
            $this->advanceProcess();
            $dirty = '' !== trim($this->git(['status', '--porcelain'])->getOutput());

            if ($mergeInProgress) {
                $conflicts = $this->lines($this->git(['diff', '--name-only', '--diff-filter=U'])->getOutput());
                $this->finishProcess('');
                $problems[] = [] === $conflicts
                    ? "Une fusion est en cours mais plus aucun conflit ne subsiste : finalisez-la avec « mergit:audit », ou abandonnez-la avec « mergit:abort »."
                    : count($conflicts) . " fichier(s) encore en conflit : résolvez-les puis lancez « mergit:audit », ou abandonnez avec « mergit:abort ».";
                $io->writeln('   - fusion : <error>en cours, non finalisée</error>');
            } elseif ($dirty) {
                $this->finishProcess('modifications locales non commitées');
                $io->writeln('     Elles seront enregistrées automatiquement sous « Delta prod » au prochain « mergit:merge ».');
            } else {
                $this->finishProcess('propre, aucune fusion en suspens');
            }
        }

        // --- 7. Écart de commits avec le relais. ---------------------------------
        // On récupère dans FETCH_HEAD plutôt que via le remote : rien n'est écrit
        // dans la configuration ni dans les refs de suivi.
        $fetchFrom = $configuredUrl ?? $relayDir;
        if ($isRepository && null !== $fetchFrom && $this->isGitRepository($fetchFrom)) {
            $this->doSomethingTitle('Écart avec le relais:');
            $this->startProcess();
            $fetch = $this->git(['fetch', $fetchFrom, 'main']);
            $this->advanceProcess();

            if (!$fetch->isSuccessful()) {
                $this->finishProcess('');
                $io->writeln('   - relais : <comment>aucune branche « main » (le premier push n’a pas encore eu lieu)</comment>');
            } elseif (!$this->git(['rev-parse', '--verify', '--quiet', 'HEAD'])->isSuccessful()) {
                $this->finishProcess('dépôt courant sans commit');
            } elseif (!$this->git(['merge-base', 'HEAD', 'FETCH_HEAD'])->isSuccessful()) {
                $this->finishProcess('histoires non liées (premier déploiement)');
            } else {
                $counts = trim($this->git(['rev-list', '--left-right', '--count', 'HEAD...FETCH_HEAD'])->getOutput());
                [$ahead, $behind] = array_pad(preg_split('/\s+/', $counts) ?: [], 2, '0');
                $this->finishProcess(
                    '0' === $behind
                        ? 'à jour, rien à fusionner'
                        : "{$behind} commit(s) en attente sur le relais, {$ahead} commit(s) propres au dépôt courant",
                );
            }
        }

        // --- Récapitulatif. -------------------------------------------------------
        if ([] !== $problems) {
            $io->newLine();
            $io->warning(count($problems) . ' point(s) à corriger avant de déployer :');
            $io->listing($problems);

            return Command::FAILURE;
        }

        $io->success('Environnement conforme, le déploiement peut être lancé.');

        return Command::SUCCESS;
    }
}
