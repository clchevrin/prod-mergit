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
 * Déploiement « air-gapped » — journal des déploiements appliqués en prod.
 *
 * Pourquoi cette commande
 * -----------------------
 * « Quelle version tourne en prod, et depuis quand ? » est la première question posée
 * dès qu'un incident survient. Sans elle, il fallait ouvrir un terminal sur le serveur
 * et composer un « git log » à la main — exactement ce que ce paquet cherche à éviter.
 *
 * Ce qu'elle affiche
 * ------------------
 * Chaque déploiement laisse un commit de fusion dans l'historique de la prod : ce sont
 * ces commits qui sont listés, du plus récent au plus ancien, avec leur date. Le
 * dernier commit du dépôt est rappelé à part, car il peut être plus récent que la
 * dernière fusion (un « Delta prod », c'est-à-dire une modification faite directement
 * sur le serveur).
 */
#[AsCommand(
    name: 'mergit:log',
    description: "Liste les déploiements appliqués en prod, du plus récent au plus ancien.",
)]
final class GitLogCommand extends AbstractGitCommand
{
    /** Nombre de déploiements affichés lorsque l'argument est omis. */
    private const DEFAULT_LIMIT = 10;

    /** Format de date commun à toutes les lignes affichées. */
    private const DATE_FORMAT = '--date=format:%d/%m/%Y %H:%M';

    /**
     * Déclare l'argument « limit ».
     */
    protected function configure(): void
    {
        $this->addArgument(
            'limit',
            InputArgument::OPTIONAL,
            'Nombre de déploiements à afficher.',
            (string) self::DEFAULT_LIMIT,
        );
    }

    /**
     * Affiche le journal des fusions et l'état courant du dépôt.
     *
     * @param InputInterface  $input  Entrée console (argument « limit »).
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Journal des déploiements');

        if (!is_dir($this->projectDir . '/.git')) {
            $io->error("Ce dossier n'est pas un dépôt git : il n'y a aucun déploiement à lister.");

            return Command::FAILURE;
        }

        if (!$this->git(['rev-parse', '--verify', '--quiet', 'HEAD'])->isSuccessful()) {
            $io->warning("Le dépôt ne contient encore aucun commit : aucun déploiement n'a été appliqué.");

            return Command::SUCCESS;
        }

        // --- Étape 1 : validation de la limite demandée. -------------------------
        $raw = (string) $input->getArgument('limit');
        if (!ctype_digit($raw) || 0 === (int) $raw) {
            $io->error("« {$raw} » n'est pas un nombre de déploiements valide : indiquez un entier positif.");

            return Command::FAILURE;
        }
        $limit = (int) $raw;

        // --- Étape 2 : les commits de fusion = les déploiements. ----------------
        // Le séparateur « | » est sûr ici : explode avec une limite de 3 laisse le
        // sujet intact même s'il en contient lui-même.
        $lines = $this->lines(
            $this->git([
                'log',
                '--merges',
                '-n', (string) $limit,
                self::DATE_FORMAT,
                '--pretty=format:%h|%ad|%s',
            ])->getOutput(),
        );

        if ([] === $lines) {
            $io->warning("Aucune fusion dans l'historique : la prod n'a pas encore reçu de déploiement.");
        } else {
            $rows = [];
            foreach ($lines as $line) {
                $parts  = explode('|', $line, 3);
                $rows[] = [$parts[0] ?? '', $parts[1] ?? '', $parts[2] ?? ''];
            }
            $io->table(['Commit', 'Date', 'Déploiement'], $rows);

            $total = trim($this->git(['rev-list', '--merges', '--count', 'HEAD'])->getOutput());
            if ('' !== $total && (int) $total > $limit) {
                $io->writeln("   {$limit} déploiement(s) affiché(s) sur {$total}. Pour tout voir : <comment>php bin/console mergit:log {$total}</comment>");
                $io->newLine();
            }
        }

        // --- Étape 3 : état courant, qui peut être postérieur à la dernière fusion.
        $head = trim(
            $this->git(['log', '-1', self::DATE_FORMAT, '--pretty=format:%h|%ad|%s'])->getOutput(),
        );
        if ('' !== $head) {
            $parts = explode('|', $head, 3);
            $this->doSomethingTitle('État actuel du dépôt:');
            $this->ioMap([
                'dernier commit' => $parts[0] ?? '',
                'date          ' => $parts[1] ?? '',
                'message       ' => $parts[2] ?? '',
            ]);
        }

        // --- Étape 4 : une fusion laissée en suspens doit être signalée. ---------
        if ($this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'])->isSuccessful()) {
            $io->warning("Une fusion est en cours et n'a pas été finalisée : « mergit:audit » pour la terminer, « mergit:abort » pour l'abandonner.");
        }

        return Command::SUCCESS;
    }
}
