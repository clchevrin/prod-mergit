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
 * Déploiement « air-gapped » — audit et finalisation du merge côté PROD.
 *
 * À lancer après « mergit:merge » lorsqu'il y avait des conflits. Elle :
 *   1. liste les fichiers encore en conflit, chacun sous la forme
 *      « chemin/relatif/au/projet : N conflits » (N = nombre de marqueurs « <<<<<<< »
 *      restants dans le fichier) ;
 *   2. s'il ne reste plus aucun marqueur, indexe tout et crée le commit de fusion
 *      final (git add -A + git commit --no-edit), bouclant le déploiement.
 *
 * Tant qu'il reste des marqueurs, on relance l'audit après chaque résolution.
 */
#[AsCommand(
    name: 'mergit:audit',
    description: "Liste les conflits restants par fichier ; si tout est résolu, finalise le commit de fusion.",
)]
final class GitAuditCommand extends AbstractGitCommand
{
    /**
     * Audite l'état du merge en cours et le finalise si plus aucun conflit ne subsiste.
     *
     * @param InputInterface  $input  Entrée console.
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Audit des conflits');

        if (!is_dir($this->projectDir . '/.git')) {
            $io->error("La prod n'est pas un dépôt git. Donc rien n'est à auditer.");

            return Command::FAILURE;
        }

        // --- Un merge est-il réellement en cours ? (présence de MERGE_HEAD) -------
        $this->doSomethingTitle('Merge en cours ?:');
        $this->startProcess();
        if (!$this->git(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'])->isSuccessful()) {
            $this->finishProcess('aucun');
            $io->success('Aucun merge en cours — rien à finaliser.');

            return Command::SUCCESS;
        }
        $this->finishProcess('oui');

        // --- Comptage des marqueurs « <<<<<<< » restants, fichier par fichier. ----
        $this->doSomethingTitle('Conflits restants:');
        $unmerged     = $this->lines($this->git(['diff', '--name-only', '--diff-filter=U'])->getOutput());
        $totalMarkers = 0;
        $map          = [];
        foreach ($unmerged as $file) {
            $count = $this->countConflictMarkers($this->projectDir . '/' . $file);
            if ($count > 0) {
                $totalMarkers += $count;
                $map[$file]    = $count . ' conflit' . ($count > 1 ? 's' : '');
            }
        }

        // Il reste des marqueurs → on affiche la liste et on s'arrête.
        if ($totalMarkers > 0) {
            $this->ioMap($map);
            $io->warning("Il reste {$totalMarkers} marqueur(s) de conflit. Édite les fichiers ci-dessus, puis relance « mergit:audit ».");

            return Command::SUCCESS;
        }
        $this->ok('aucun marqueur restant');

        // --- Plus aucun marqueur → finalisation de la fusion. --------------------
        $this->doSomethingTitle('Finalisation:');
        $this->startProcess();
        $this->advanceProcess();
        $this->git(['add', '-A']);
        if (!$this->git(['commit', '--no-edit'])->isSuccessful()) {
            $this->finishProcess('');
            $io->error("Échec du commit de fusion final.");

            return Command::FAILURE;
        }
        $this->finishProcess('merge finalisé');

        $io->success('Merge finalisé — déploiement bouclé.');

        return Command::SUCCESS;
    }

    /**
     * Compte les marqueurs de début de conflit (« <<<<<<< ») présents dans un fichier.
     *
     * @param string $path Chemin absolu du fichier.
     *
     * @return int Nombre de blocs de conflit restants (0 si le fichier est absent).
     */
    private function countConflictMarkers(string $path): int
    {
        if (!is_file($path)) {
            return 0;
        }

        $content = (string) file_get_contents($path);

        return (int) preg_match_all('/^<<<<<<< /m', $content);
    }
}