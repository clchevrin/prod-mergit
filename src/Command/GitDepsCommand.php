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
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Déploiement « air-gapped » — copie des DÉPENDANCES (complément de app:git:push).
 *
 * Le code part par git (app:git:push, qui respecte le .gitignore). Les gros dossiers
 * de dépendances, eux, ne sont PAS versionnés : ils gonfleraient l'historique et n'ont
 * pas vocation à être fusionnés fichier par fichier. Cette commande les copie tels
 * quels depuis le projet vers la prod.
 *
 * Par défaut elle traite `vendor/` (dépendances PHP) et `node_modules/` (dépendances
 * JS), indispensables sur une prod sans Internet qui ne peut faire ni `composer
 * install` ni `npm install`. D'autres dossiers peuvent être passés en argument.
 *
 * La copie est un MIROIR : la prod est alignée sur la source (fichiers ajoutés ou
 * modifiés copiés, fichiers disparus supprimés), pour refléter exactement l'état des
 * dépendances de la source — ce qui est le bon comportement (on ne « fusionne » pas
 * un vendor, on le remplace).
 *
 * Verbosité
 * ---------
 *   - normal : un récapitulatif par dossier traité ;
 *   - `-v`   : affiche en plus le chemin source → destination de chaque copie.
 *
 * Variable d'environnement (.env / .env.local)
 * --------------------------------------------
 *   HOST_TARGET_DIR : emplacement de la prod (destination de la copie).
 */
#[AsCommand(
    name: 'git:deps',
    description: "Copie les dossiers de dépendances (vendor, node_modules) vers la prod, hors git.",
)]
final class GitDepsCommand extends AbstractGitCommand
{
    /** Dossiers de dépendances copiés par défaut (relatifs à la racine du projet). */
    private const DEFAULT_DIRS = ['vendor', 'node_modules'];

    /**
     * Déclare l'argument variadique « dirs ».
     */
    protected function configure(): void
    {
        $this->addArgument(
            'dirs',
            InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
            'Dossiers à copier (par défaut : vendor node_modules).',
        );
    }

    /**
     * Copie en miroir chaque dossier de dépendances de la source vers la prod.
     *
     * @param InputInterface  $input  Entrée console (argument « dirs »).
     * @param OutputInterface $output Sortie console (verbosité incluse).
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io         = $this->initIo($input, $output);
        $filesystem = new Filesystem();

        $io->title('Copie des dépendances vers la prod');

        // --- 1. La destination est-elle définie et existante ? -------------------
        $this->doSomethingTitle('Vérification de HOST_TARGET_DIR:');
        $this->startProcess();
        $targetDir = $this->env('HOST_TARGET_DIR');
        if (null === $targetDir) {
            $this->finishProcess('');
            $io->error("HOST_TARGET_DIR est absente ou vide. Définissez-la dans .env (chemin de la prod).");

            return Command::FAILURE;
        }
        if (!is_dir($targetDir)) {
            $this->finishProcess('');
            $io->error("Le dossier de destination n'existe pas : {$targetDir}");

            return Command::FAILURE;
        }
        $this->finishProcess("destination : {$targetDir}");

        // --- 2. Liste des dossiers à copier : argument, sinon valeurs par défaut. -
        /** @var list<string> $dirs */
        $dirs = $input->getArgument('dirs') ?: self::DEFAULT_DIRS;

        // --- 3. Copie miroir, dossier par dossier. -------------------------------
        foreach ($dirs as $dir) {
            $source = rtrim($this->projectDir, "/\\") . '/' . $dir;
            $target = rtrim($targetDir, "/\\") . '/' . $dir;

            $this->doSomethingTitle("Dossier « {$dir} »:");
            $this->startProcess();

            if (!is_dir($source)) {
                $this->finishProcess('introuvable dans le projet, ignoré');
                continue;
            }

            if ($io->isVerbose()) {
                $io->writeln("    <comment>{$source} → {$target}</comment>");
            }

            try {
                // Miroir : aligne la destination sur la source (copie + suppression).
                $this->advanceProcess();
                $filesystem->mirror($source, $target, null, [
                    'override' => true,
                    'delete'   => true,
                ]);
            } catch (IOExceptionInterface $e) {
                $this->finishProcess('');
                $io->error("Échec de la copie de « {$dir} » : " . $e->getMessage());

                return Command::FAILURE;
            }

            $this->finishProcess('copié vers la prod');
        }

        $io->success('Dépendances copiées.');

        return Command::SUCCESS;
    }
}