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
 * Déploiement « air-gapped » — relecture de ce qui partirait AVANT de pousser.
 *
 * Pourquoi cette commande
 * -----------------------
 * « git:diff » se lance en prod et montre ce que la fusion apporterait. Il manquait
 * le contrôle d'un cran plus tôt : sur le serveur, dans le dossier tout juste
 * décompressé, savoir en quoi cette copie diffère du relais — avant de lancer
 * « git:push ». C'est le seul moment où l'on peut encore constater qu'on s'apprête
 * à envoyer une archive périmée, incomplète, ou déjà poussée.
 *
 * Ce qu'elle compare
 * ------------------
 * Le relais (branche « main ») d'un côté, et de l'autre le contenu réel du dossier
 * décompressé — pas seulement ce qui y est commité. C'est bien ce que « git:push »
 * enverrait, puisqu'il commence par un « git add -A » : fichiers non commités et
 * fichiers non suivis compris, `.gitignore` respecté (vendor/ et node_modules/
 * restent donc en dehors, ils passent par « git:deps »).
 *
 * L'inventaire est construit dans un index git jetable, placé dans le dossier
 * temporaire du système : l'index du dépôt n'est pas touché, aucun fichier n'est
 * modifié, rien n'est commité ni poussé.
 *
 * Verbosité
 * ---------
 *   - normal : le récapitulatif chiffré et la liste des fichiers ;
 *   - `-v`   : affiche en plus chaque commande `git` exécutée.
 */
#[AsCommand(
    name: 'git:preview',
    description: "Compare le dossier décompressé au relais et détaille ce que « git:push » enverrait.",
)]
final class GitPreviewCommand extends AbstractGitCommand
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
     * Localise le relais, le lit, et détaille l'écart avec le dossier courant.
     *
     * @param InputInterface  $input  Entrée console (argument « name »).
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Aperçu de ce que le push enverrait');

        if (!is_dir($this->projectDir . '/.git')) {
            $io->error(
                "Ce dossier n'est pas un dépôt git : il n'y a rien à comparer.\n\n"
                . "L'archive de « git:pack » embarque le .git du poste de dév ; s'il manque ici, "
                . "c'est que la décompression est incomplète. « git:push » créerait alors un "
                . "historique neuf, et la prod se retrouverait avec des histoires non liées.",
            );

            return Command::FAILURE;
        }

        $name = $this->resolveRemoteName($input->getArgument('name'));

        // --- Étape 1 : où est le relais ? Remote configuré, sinon HOST_REMOTE_DIR.
        $this->doSomethingTitle('Localisation du relais:');
        $this->startProcess();
        $remote = $this->git(['remote', 'get-url', $name]);
        $source = $remote->isSuccessful() ? trim($remote->getOutput()) : $this->relayPath();

        if (null === $source) {
            $this->finishProcess('');
            $io->error(
                "Remote « {$name} » absent et HOST_REMOTE_DIR introuvable : impossible de savoir où chercher le relais.\n\n"
                . "Renseignez HOST_REMOTE_DIR dans le .env.local, puis lancez « git:remote ».",
            );

            return Command::FAILURE;
        }
        if (!$this->isGitRepository($source)) {
            $this->finishProcess('');
            $io->error(
                "Aucun dépôt valide au chemin du relais :\n  {$source}\n\n"
                . "Le remote est peut-être celui hérité du poste de dév : « git:remote » dira ce que\n"
                . "vaut HOST_REMOTE_DIR, et « git:push » réalignera l'URL au moment d'envoyer.",
            );

            return Command::FAILURE;
        }
        $this->finishProcess($source);

        // --- Étape 2 : lecture du relais dans FETCH_HEAD (rien n'est modifié). ---
        // Un échec n'est pas forcément une anomalie : un relais tout juste créé n'a
        // pas encore de branche « main ».
        $this->doSomethingTitle('Lecture du relais:');
        $this->startProcess();
        $fetched = $this->git(['fetch', $source, 'main'])->isSuccessful();
        $this->finishProcess($fetched ? 'relais lu (aucune modification appliquée)' : 'relais sans branche « main »');

        // --- Étape 3 : inventaire du dossier, dans un index jetable. -------------
        // « git add -A » sur un index neuf reconstruit l'image exacte de ce que
        // « git:push » commiterait, sans toucher à l'index du dépôt.
        $index = sys_get_temp_dir() . '/' . uniqid('prod-mergit-index-', true);
        $env   = ['GIT_INDEX_FILE' => $index];

        try {
            $this->doSomethingTitle('Inventaire du dossier décompressé:');
            $this->startProcess();
            if (!$this->git(['add', '-A'], null, $env)->isSuccessful()) {
                $this->finishProcess('');
                $io->error("Échec de l'inventaire du dossier (« git add -A » sur un index temporaire).");

                return Command::FAILURE;
            }
            $tracked = $this->lines($this->git(['ls-files'], null, $env)->getOutput());
            $this->finishProcess(count($tracked) . ' fichier(s) versionnables (.gitignore respecté)');

            // --- Cas du relais vide : tout part, il n'y a rien à comparer. -------
            if (!$fetched) {
                $io->warning(
                    "Le relais ne contient encore aucune branche « main » : ce sera le premier envoi.\n"
                    . count($tracked) . " fichier(s) y seront déposés.",
                );
                $io->writeln('Pour envoyer : <comment>php bin/console git:push</comment>');
                $io->newLine();

                return Command::SUCCESS;
            }

            // --- Étape 4 : commits, dans les deux sens. --------------------------
            $this->reportCommits();

            // --- Étape 5 : fichiers, classés par nature de changement. -----------
            // « diff --cached <commit> » compare le commit à l'index : ici, le relais
            // à l'image du dossier. Le sens est donc « relais → ce qu'on enverrait ».
            $status = $this->lines(
                $this->git(['diff', '--cached', '--name-status', 'FETCH_HEAD'], null, $env)->getOutput(),
            );
        } finally {
            if (is_file($index)) {
                @unlink($index);
            }
        }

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
            $io->success('Ce dossier est identique au relais : « git:push » n’enverrait rien de nouveau.');

            return Command::SUCCESS;
        }

        $io->newLine();
        $this->doSomethingTitle('Ce que le push déposerait sur le relais:');
        $this->ioMap([
            'fichiers ajoutés   ' => (string) count($changes['A']),
            'fichiers modifiés  ' => (string) count($changes['M']),
            'fichiers renommés  ' => (string) count($changes['R']),
            'fichiers supprimés ' => (string) count($changes['D']),
        ]);

        foreach (['A' => 'Nouveaux fichiers', 'M' => 'Modifications', 'R' => 'Renommages'] as $code => $label) {
            if ([] !== $changes[$code]) {
                $io->section($label);
                $io->listing($this->truncate($changes[$code]));
            }
        }

        // --- Étape 6 : les suppressions méritent un avertissement explicite. -----
        if ([] !== $changes['D']) {
            $io->section('Absents de ce dossier, présents sur le relais');
            $io->listing($this->truncate($changes['D']));
            $io->warning(
                "Ces fichiers partiront comme des suppressions.\n"
                . "Vérifiez qu'ils ont bien été supprimés volontairement, et non oubliés par une archive incomplète.\n"
                . "En prod, « git:merge » les restaure par défaut : il faut « git:merge --delete » pour les retirer réellement.",
            );
        }

        $io->writeln('Pour envoyer : <comment>php bin/console git:push</comment>');
        $io->newLine();

        return Command::SUCCESS;
    }

    /**
     * Affiche les commits qui séparent le dossier courant du relais.
     *
     * Le cas important est celui du retard : si le relais a des commits absents
     * d'ici, l'archive est périmée et « git:push » sera refusé (non fast-forward).
     */
    private function reportCommits(): void
    {
        $io = $this->io;
        if (null === $io) {
            return;
        }

        if (!$this->git(['rev-parse', '--verify', '--quiet', 'HEAD'])->isSuccessful()) {
            $io->warning("Ce dossier n'a encore aucun commit : « git:push » créera le premier.");

            return;
        }

        if (!$this->git(['merge-base', 'HEAD', 'FETCH_HEAD'])->isSuccessful()) {
            $io->warning(
                "Aucun ancêtre commun avec le relais : ce dossier et le relais viennent d'historiques différents.\n"
                . "C'est normal au tout premier déploiement ; sinon, c'est le signe d'un .git recréé en cours de route.",
            );

            return;
        }

        $outgoing = $this->lines($this->git(['log', '--oneline', 'FETCH_HEAD..HEAD'])->getOutput());
        $incoming = $this->lines($this->git(['log', '--oneline', 'HEAD..FETCH_HEAD'])->getOutput());

        $this->doSomethingTitle('Commits déjà présents ici et absents du relais:');
        if ([] === $outgoing) {
            $this->ok('aucun — les changements en attente ne sont pas encore commités');
        } else {
            $io->listing($this->truncate($outgoing));
        }

        if ([] !== $incoming) {
            $io->warning(
                count($incoming) . " commit(s) présents sur le relais et absents de ce dossier.\n"
                . "L'archive décompressée est donc en retard : « git:push » sera refusé (non fast-forward).\n"
                . "Repartez d'une archive à jour plutôt que de forcer l'envoi.",
            );
            $io->listing($this->truncate($incoming));
        }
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
