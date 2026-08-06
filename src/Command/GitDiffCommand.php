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
 * Déploiement « air-gapped » — relecture des changements AVANT de fusionner.
 *
 * Pourquoi cette commande
 * -----------------------
 * Tout l'intérêt de passer par git plutôt que par un copier-coller est de pouvoir
 * relire ce qui va changer. Encore faut-il pouvoir le faire sans avoir déjà appliqué
 * la fusion : « git:diff » répond à ce besoin. Elle se lance en prod, avant
 * « git:merge », et n'écrit rien dans le projet.
 *
 * Ce qu'elle montre
 * -----------------
 *   - les commits présents sur le relais et absents de la prod ;
 *   - les fichiers qui seraient ajoutés, modifiés ou renommés ;
 *   - les fichiers que le dév a supprimés, en rappelant que « git:merge » les
 *     restaure par défaut (il faut « git:merge --delete » pour les laisser partir).
 *
 * La récupération se fait vers FETCH_HEAD : ni la configuration du dépôt ni les
 * refs de suivi ne sont modifiées, et aucune fusion n'est amorcée.
 *
 * Verbosité
 * ---------
 *   - normal : le récapitulatif chiffré et la liste des fichiers ;
 *   - `-v`   : affiche en plus chaque commande `git` exécutée.
 */
#[AsCommand(
    name: 'git:diff',
    description: "Affiche les commits et les fichiers que la prochaine fusion apporterait en prod.",
)]
final class GitDiffCommand extends AbstractGitCommand
{
    /** Nombre maximum de chemins affichés par catégorie avant troncature. */
    private const MAX_LISTED = 40;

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
     * Récupère le relais et détaille l'écart avec l'état courant.
     *
     * @param InputInterface  $input  Entrée console (argument « name »).
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Aperçu de la prochaine fusion');

        if (!is_dir($this->projectDir . '/.git')) {
            $io->error("Ce dossier n'est pas un dépôt git : il n'y a rien à comparer. Côté prod, lancez d'abord « git:baseline ».");

            return Command::FAILURE;
        }

        $name = $this->resolveRemoteName($input->getArgument('name'));

        // --- Étape 1 : d'où récupère-t-on ? Remote configuré, sinon HOST_REMOTE_DIR.
        $this->doSomethingTitle('Localisation du relais:');
        $this->startProcess();
        $remote = $this->git(['remote', 'get-url', $name]);
        $source = $remote->isSuccessful() ? trim($remote->getOutput()) : $this->relayPath();

        if (null === $source) {
            $this->finishProcess('');
            $io->error("Remote « {$name} » absent et HOST_REMOTE_DIR introuvable : impossible de savoir où chercher le relais.");

            return Command::FAILURE;
        }
        if (!$this->isGitRepository($source)) {
            $this->finishProcess('');
            $io->error(
                "Aucun dépôt valide au chemin du relais :\n  {$source}\n\n"
                . "Vérifiez que HOST_REMOTE_DIR a la même valeur côté dév et côté prod.",
            );

            return Command::FAILURE;
        }
        $this->finishProcess($source);

        // --- Étape 2 : récupération dans FETCH_HEAD (rien n'est modifié). --------
        $this->doSomethingTitle('Récupération du relais:');
        $this->startProcess();
        $fetch = $this->git(['fetch', $source, 'main']);
        if (!$fetch->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Échec de la récupération :\n" . trim($fetch->getErrorOutput()));

            return Command::FAILURE;
        }
        $this->finishProcess('relais lu (aucune modification appliquée)');

        // --- Étape 3 : y a-t-il un ancêtre commun ? -------------------------------
        // Sans ancêtre commun (premier déploiement), la comparaison à trois points
        // n'a pas de sens : on compare alors directement les deux arbres.
        $hasHead      = $this->git(['rev-parse', '--verify', '--quiet', 'HEAD'])->isSuccessful();
        $hasMergeBase = $hasHead && $this->git(['merge-base', 'HEAD', 'FETCH_HEAD'])->isSuccessful();

        if (!$hasHead) {
            $io->warning("Le dépôt courant n'a encore aucun commit : la fusion apportera l'intégralité du relais.");
        } elseif (!$hasMergeBase) {
            $io->warning("Aucun ancêtre commun avec le relais : il s'agit du premier déploiement, la fusion portera sur des histoires non liées.");
        }

        // --- Étape 4 : commits entrants. -----------------------------------------
        if ($hasHead) {
            $incoming = $this->lines($this->git(['log', '--oneline', 'HEAD..FETCH_HEAD'])->getOutput());
            $this->doSomethingTitle('Commits en attente sur le relais:');
            if ([] === $incoming) {
                $this->ok('aucun — la prod a déjà tout le contenu du relais');
            } else {
                $io->listing($this->truncate($incoming));
            }
        }

        // --- Étape 5 : fichiers concernés, classés par nature de changement. -----
        $range  = $hasMergeBase ? ['HEAD...FETCH_HEAD'] : ($hasHead ? ['HEAD', 'FETCH_HEAD'] : ['FETCH_HEAD']);
        $args   = $hasHead
            ? ['diff', '--name-status', ...$range]
            : ['show', '--name-status', '--pretty=format:', 'FETCH_HEAD'];
        $status = $this->lines($this->git($args)->getOutput());

        /** @var array{A: list<string>, M: list<string>, D: list<string>, R: list<string>} $changes */
        $changes = ['A' => [], 'M' => [], 'D' => [], 'R' => []];
        foreach ($status as $line) {
            $parts = preg_split('/\t/', $line) ?: [];
            $code  = substr((string) ($parts[0] ?? ''), 0, 1);
            $path  = $parts[1] ?? null;
            if (null === $path || !isset($changes[$code])) {
                continue;
            }
            // Un renommage porte l'ancien ET le nouveau chemin.
            $changes[$code][] = 'R' === $code && isset($parts[2])
                ? "{$path} → {$parts[2]}"
                : $path;
        }

        $total = array_sum(array_map('count', $changes));
        if (0 === $total) {
            $io->success('Prod déjà alignée sur le relais : la fusion n’aurait aucun effet.');

            return Command::SUCCESS;
        }

        $io->newLine();
        $this->doSomethingTitle('Ce que la fusion changerait:');
        $this->ioMap([
            'fichiers ajoutés   ' => (string) count($changes['A']),
            'fichiers modifiés  ' => (string) count($changes['M']),
            'fichiers renommés  ' => (string) count($changes['R']),
            'fichiers supprimés ' => (string) count($changes['D']),
        ]);

        foreach (['A' => 'Ajouts', 'M' => 'Modifications', 'R' => 'Renommages'] as $code => $label) {
            if ([] !== $changes[$code]) {
                $io->section($label);
                $io->listing($this->truncate($changes[$code]));
            }
        }

        // --- Étape 6 : les suppressions méritent un avertissement explicite. -----
        if ([] !== $changes['D']) {
            $io->section('Suppressions demandées par le dév');
            $io->listing($this->truncate($changes['D']));
            $io->warning(
                "Ces fichiers ne seront PAS supprimés : « git:merge » les restaure par défaut.\n"
                . "Utilisez « git:merge --delete » pour laisser les suppressions se propager.",
            );
        }

        $io->writeln('Pour appliquer : <comment>php bin/console git:merge</comment>');
        $io->newLine();

        return Command::SUCCESS;
    }

    /**
     * Tronque une liste trop longue pour rester lisible en console.
     *
     * @param list<string> $items
     *
     * @return list<string> La liste, éventuellement écourtée d'une ligne de résumé.
     */
    private function truncate(array $items): array
    {
        if (count($items) <= self::MAX_LISTED) {
            return $items;
        }

        $shown     = array_slice($items, 0, self::MAX_LISTED);
        $remaining = count($items) - self::MAX_LISTED;
        $shown[]   = "… et {$remaining} autre(s)";

        return $shown;
    }
}
