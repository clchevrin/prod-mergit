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

use Clchevrin\ProdMergit\Exception\DeploymentException;
use Clchevrin\ProdMergit\Model\ConflictSide;
use Clchevrin\ProdMergit\Model\Resolution;
use Clchevrin\ProdMergit\Service\ConflictInspector;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\MergitSettings;
use Clchevrin\ProdMergit\Service\ProdConsole;
use Clchevrin\ProdMergit\Service\ProdMerger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Boucle une fusion restée en conflit dans la prod.
 *
 * Audite toujours la prod, d'où qu'on la lance : depuis B, celle de MERGIT_TARGET_DIR ; depuis la prod
 * elle-même (sans MERGIT_TARGET_DIR), le dossier courant. Les dépendances de la livraison ont été
 * archivées dans la prod par mergit:merge au moment du conflit : l'audit les y trouve dans les deux cas.
 */
#[AsCommand(
    name: 'mergit:audit',
    description: 'Liste les conflits de la fusion en cours, fait arbitrer suppressions et binaires, puis boucle la fusion.',
)]
final class GitAuditCommand extends AbstractGitCommand
{
    /** Réponse par défaut, et celle du mode non interactif. */
    private const LATER = 'plus tard';

    /**
     * @param GitRunner $runner Exécution de git.
     * @param MergitContext $context Emplacements du déploiement.
     * @param ConflictInspector $inspector État des conflits.
     * @param ProdMerger $merger Arbitrages et commit de déploiement.
     * @param DependencyStore $dependencies Dossiers de dépendances de la prod.
     * @param ProdConsole $console bin/console de la prod (assets, cache, post_deploy).
     * @param MergitSettings $settings Réglages du projet (commandes post_deploy).
     */
    public function __construct(
        private readonly GitRunner $runner,
        private readonly MergitContext $context,
        private readonly ConflictInspector $inspector,
        private readonly ProdMerger $merger,
        private readonly DependencyStore $dependencies,
        private readonly ProdConsole $console,
        private readonly MergitSettings $settings = new MergitSettings(),
    ) {
        parent::__construct($context->projectDir());
    }

    /**
     * Liste ce qui reste, fait arbitrer ce qui n'a pas de marqueur, puis boucle la fusion si plus rien n'attend.
     *
     * @return int {@see Command::SUCCESS}, que la fusion soit bouclée ou attende encore ; {@see Command::FAILURE} sur erreur.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->initIo($input, $output);
        $this->useGit($this->runner, $output);
        $this->io->title('Audit de la fusion en cours');

        if (!$this->checkGit($this->runner)) {
            return Command::FAILURE;
        }

        $target = $this->context->targetDir();
        $this->io->map(['prod' => $target]);
        $this->io->newLine();

        $damage = $this->merger->damage($target);
        if (null !== $damage) {
            $this->io->error($damage);

            return Command::FAILURE;
        }
        if ($this->context->targetIsProject() && !$this->merger->isProd($target)) {
            $this->io->error(self::NOT_A_PROD);

            return Command::FAILURE;
        }
        if (!file_exists("{$target}/.git")) {
            $this->io->error("La prod n'est pas un dépôt git : il n'y a aucune fusion à auditer.\n  {$target}");

            return Command::FAILURE;
        }
        if (!$this->merger->mergeInProgress($target)) {
            $this->io->success('Aucune fusion en cours — rien à finaliser.');

            return Command::SUCCESS;
        }

        try {
            return $this->audit($target);
        } catch (DeploymentException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    /** @throws DeploymentException */
    private function audit(string $target): int
    {
        $report = $this->inspector->inspect($target);

        // --- Conflits sans marqueur : une question par fichier ------------------
        foreach ($report->renames as $conflict) {
            $this->settle(
                $conflict->from,
                '« ' . OutputFormatter::escape($conflict->from) . ' » a été renommé des deux côtés, sous deux noms :',
                'garder ' . OutputFormatter::escape($conflict->inProd) . ', comme en prod',
                'prendre ' . OutputFormatter::escape($conflict->inDev) . ', comme en dév',
                fn (Resolution $choice) => $this->merger->settleRename($target, $conflict, $choice),
            );
        }
        if ([] !== $report->renames) {
            // Un nom choisi, le fichier devient un conflit comme un autre.
            $report = $this->inspector->inspect($target);
        }
        foreach ($report->deletions as $conflict) {
            $path = OutputFormatter::escape($conflict->path);
            [$question, $keepProd, $takeDev] = ConflictSide::Dev === $conflict->deletedIn
                ? ["« {$path} » a été supprimé en dév, mais modifié en prod :", 'garder la version prod', 'le supprimer, comme en dév']
                : ["« {$path} » a été supprimé en prod, mais modifié en dév :", 'le laisser supprimé, comme en prod', 'reprendre la version dév'];

            $this->settle($conflict->path, $question, $keepProd, $takeDev, fn (Resolution $choice) => $this->merger->settle($target, $conflict->path, $choice, $conflict->deletedIn));
        }
        foreach ($report->binaries as $path) {
            $question = '« ' . OutputFormatter::escape($path) . ' » (binaire) a été modifié des deux côtés :';
            $this->settle($path, $question, 'garder la version prod', 'prendre la version dév', fn (Resolution $choice) => $this->merger->settle($target, $path, $choice));
        }
        if ([] !== $report->deletions || [] !== $report->binaries) {
            $report = $this->inspector->inspect($target);
        }

        // --- Ce qui attend encore --------------------------------------------------
        if (!$report->isSettled()) {
            $this->io->warning("{$report->pendingCount()} fichier(s) attendent encore un arbitrage.");
            $this->io->shortListing($this->io->conflictLines($report, clickable: true));
            $this->io->writeln([
                'Arbitrez les marqueurs dans les fichiers ci-dessus, puis relancez <comment>php bin/console mergit:audit</comment> :',
                'les questions reviendront pour les fichiers laissés « plus tard ».',
                'Pour tout abandonner : <comment>php bin/console mergit:merge --abort</comment>',
            ]);
            $this->io->newLine();

            return Command::SUCCESS;
        }

        // --- Plus rien n'attend : commit de déploiement ---------------------------
        if ([] !== $report->resolved) {
            $this->io->stepTitle('Fichiers arbitrés:');
            $this->io->shortListing(array_map(OutputFormatter::escape(...), $report->resolved));
        }

        $this->io->step(
            'Commit de déploiement:',
            fn (): string => $this->merger->finalize($target, $report->resolved),
            fn (string $sha): string => OutputFormatter::escape(trim($this->runner->run(['log', '-1', '--format=%h %s', $sha], $target)->getOutput())),
        );

        // Les archives préparées par mergit:merge suffisent ; lancé depuis B, l'audit peut aussi y prendre ce qui manquerait.
        $source = $this->context->targetIsProject() ? null : $this->context->projectDir();
        $this->offerDependencies($this->dependencies, $target, $source, 'HEAD^1');
        $failed = $this->offerAssetsAndCache($this->console, $target, 'HEAD^1', $this->settings->postDeploy);

        return $this->conclude($this->console, $target, 'Fusion bouclée.', $failed);
    }

    /**
     * Pose la question d'un conflit sans marqueur et applique la réponse.
     *
     * @param string $keepProd Libellé du choix « garder ce qu'a la prod ».
     * @param string $takeDev Libellé du choix « prendre ce qu'apporte la livraison ».
     * @param \Closure(Resolution): void $apply Applique la décision ; n'est pas appelée pour « plus tard ».
     *
     * @throws DeploymentException
     */
    private function settle(string $path, string $question, string $keepProd, string $takeDev, \Closure $apply): void
    {
        $choices = [$keepProd, $takeDev, self::LATER];
        $answer  = $this->io->choice($question, $choices, self::LATER);
        $choice  = match (array_search($answer, $choices, true)) {
            0       => Resolution::KeepProd,
            1       => Resolution::TakeDev,
            default => Resolution::Later,
        };

        if (Resolution::Later !== $choice) {
            $apply($choice);
            $this->io->ok(OutputFormatter::escape($path) . ' : ' . (Resolution::KeepProd === $choice ? $keepProd : $takeDev));
        }
    }
}
