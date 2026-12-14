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
use Clchevrin\ProdMergit\Exception\GitUnavailableException;
use Clchevrin\ProdMergit\Model\DependencyPlan;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\ProdConsole;
use Clchevrin\ProdMergit\Service\ProdMerger;
use Clchevrin\ProdMergit\Service\ProdRollback;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Ramène la prod à l'état d'avant le dernier déploiement ; « --annuler » revient sur le dernier rollback.
 *
 * Se lance depuis B (cible : MERGIT_TARGET_DIR) ou depuis la prod elle-même (sans MERGIT_TARGET_DIR).
 *
 * Déroulé
 * -------
 *   1. État visé : premier parent de la dernière fusion (ou, avec « --annuler », le dernier tag
 *      « avant-rollback-… ») ; ce qui sera retiré est listé.
 *   2. Dépendances : chaque dossier doit revenir à la version qu'attend le code visé. Si une archive
 *      manque (supprimée à la main), choix : annuler le rollback, ou ramener le code en gardant les
 *      dépendances actuelles. Par défaut, et en mode non interactif (-n) : annuler.
 *   3. Confirmation. Les fichiers suivis modifiés sur le serveur sont d'abord commités (« Delta prod ») ;
 *      un tag garde l'état quitté, puis « reset --hard » ramène la prod à l'état visé.
 *   4. Dépendances restaurées depuis leurs archives, puis asset-map:compile et cache:clear proposés.
 *
 * Les fichiers non suivis ou ignorés (uploads, var/) ne sont pas touchés.
 */
#[AsCommand(
    name: 'mergit:rollback',
    description: "Ramène la prod à l'état d'avant le dernier déploiement (--annuler : revient sur le dernier rollback).",
)]
final class GitRollbackCommand extends AbstractGitCommand
{
    /** Réponse par défaut quand une version de dépendances manque, et celle du mode non interactif. */
    private const CANCEL = 'annuler le rollback';

    /** Choix « ramener le code sans les dépendances manquantes ». */
    private const KEEP = 'ramener le code en gardant les dépendances actuelles';

    /**
     * @param GitRunner $runner Exécution de git.
     * @param MergitContext $context Emplacements du déploiement.
     * @param ProdMerger $merger Fusion en cours, Delta prod.
     * @param ProdRollback $rollback Dernière fusion, tags, retour arrière.
     * @param DependencyStore $dependencies Dossiers de dépendances de la prod.
     * @param ProdConsole $console bin/console de la prod (assets, cache).
     */
    public function __construct(
        private readonly GitRunner $runner,
        private readonly MergitContext $context,
        private readonly ProdMerger $merger,
        private readonly ProdRollback $rollback,
        private readonly DependencyStore $dependencies,
        private readonly ProdConsole $console,
    ) {
        parent::__construct($context->projectDir());
    }

    /** Déclare l'option « annuler ». */
    protected function configure(): void
    {
        $this->addOption('annuler', null, InputOption::VALUE_NONE, 'Revient sur le dernier rollback (tag « avant-rollback-… »).');
    }

    /**
     * Repère l'état visé, vérifie les dépendances, puis y ramène la prod après confirmation.
     *
     * @return int {@see Command::SUCCESS}, y compris quand rien n'est à faire ou que le retour n'est pas confirmé ;
     *             {@see Command::FAILURE} sur erreur.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = $this->initIo($input, $output);
        $undo = true === $input->getOption('annuler');
        $this->runner->useOutput($output);
        $io->title($undo ? 'Annulation du dernier rollback' : "Retour à l'état d'avant le dernier déploiement");

        try {
            $this->ok('git ' . $this->runner->ensureSupported());
        } catch (GitUnavailableException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $prod = $this->context->targetDir();
        $this->ioMap(['prod' => $prod]);
        $io->newLine();

        if ($this->context->targetIsProject() && !$this->merger->isProd($prod)) {
            $io->error(self::NOT_A_PROD);

            return Command::FAILURE;
        }
        if (!file_exists("{$prod}/.git")) {
            $io->error("La prod n'est pas un dépôt git : il n'y a rien à ramener en arrière.\n  {$prod}");

            return Command::FAILURE;
        }
        if ($this->merger->mergeInProgress($prod)) {
            $io->error(
                "Une fusion est en cours dans la prod : il n'y a pas de déploiement terminé à annuler.\n"
                . "  - pour la terminer  : php bin/console mergit:audit\n"
                . '  - pour l’abandonner : php bin/console mergit:merge --abort',
            );

            return Command::FAILURE;
        }

        try {
            return $undo ? $this->undo($input, $io, $prod) : $this->rollBack($input, $io, $prod);
        } catch (DeploymentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    /** @throws DeploymentException */
    private function rollBack(InputInterface $input, SymfonyStyle $io, string $prod): int
    {
        $merge = $this->rollback->lastMerge($prod);
        if (null === $merge) {
            $io->success("Aucun déploiement à annuler : la prod n'a encore reçu aucune fusion.");

            return Command::SUCCESS;
        }

        $target = $this->runner->mustRun(['rev-parse', "{$merge}^1"], $prod, "Lecture de l'état d'avant le déploiement impossible.");
        $this->ioMap(['déploiement annulé' => $this->describe($merge, $prod), 'état visé         ' => $this->describe($target, $prod)]);

        return $this->goTo($input, $io, $prod, $target, ProdRollback::TAG_PREFIX, "Revenir à l'état d'avant ce déploiement ?");
    }

    /** @throws DeploymentException */
    private function undo(InputInterface $input, SymfonyStyle $io, string $prod): int
    {
        $tag = $this->rollback->lastRollbackTag($prod);
        if (null === $tag) {
            $io->success("Aucun rollback à annuler : la prod n'a pas de tag « " . ProdRollback::TAG_PREFIX . '… ».');

            return Command::SUCCESS;
        }

        $target = $this->runner->mustRun(['rev-parse', "{$tag}^{commit}"], $prod, "Lecture du tag « {$tag} » impossible.");
        if ($target === $this->runner->mustRun(['rev-parse', 'HEAD'], $prod, 'Lecture de la prod impossible.')) {
            $io->success("La prod est déjà à l'état du tag « {$tag} » : rien à annuler.");

            return Command::SUCCESS;
        }
        $this->ioMap(['tag' => $tag, 'état visé' => $this->describe($target, $prod)]);

        return $this->goTo($input, $io, $prod, $target, ProdRollback::UNDO_TAG_PREFIX, "Revenir à l'état d'avant le rollback (« {$tag} ») ?");
    }

    /**
     * Étapes communes : ce qui sera retiré, dépendances, confirmation, retour, puis dépendances, assets et cache.
     *
     * @param string $tagPrefix Tag posé sur l'état quitté.
     *
     * @throws DeploymentException
     */
    private function goTo(InputInterface $input, SymfonyStyle $io, string $prod, string $target, string $tagPrefix, string $question): int
    {
        $removed = array_values(array_filter(explode("\n", $this->runner->mustRun(
            ['log', '--first-parent', '--format=%h %s', "{$target}..HEAD"],
            $prod,
            "Lecture de l'historique de la prod impossible.",
        ))));
        if ([] !== $removed) {
            $io->newLine();
            $this->doSomethingTitle('Commits quittés (gardés par un tag, rien n’est perdu):');
            $io->listing($this->truncate(array_map(OutputFormatter::escape(...), $removed)));
        }
        if ('' !== $this->runner->mustRun(['status', '--porcelain', '--untracked-files=no'], $prod, 'Lecture de la prod impossible.')) {
            $io->note(
                "Des fichiers modifiés sur le serveur seront d'abord commités (« Delta prod ») : le tag les garde.\n"
                . 'Les fichiers non suivis (documents déposés, etc.) ne sont ni commités ni touchés.',
            );
        }

        // Les versions de dépendances qu'attend le code visé sont-elles toutes disponibles ?
        $missing = array_values(array_filter(
            $this->dependencies->plan($prod, $target, null, 'HEAD'),
            static fn (DependencyPlan $plan): bool => self::needsRestore($plan) && !$plan->archived,
        ));

        if (!$this->confirm($input, $question)) {
            $io->note("Rien n'a été modifié.");

            return Command::SUCCESS;
        }
        if ([] !== $missing && !$this->acceptMissing($io, $missing)) {
            $io->note("Rollback annulé : rien n'a été modifié.");

            return Command::SUCCESS;
        }

        $before = $this->runner->mustRun(['rev-parse', 'HEAD'], $prod, 'Lecture de la prod impossible.');
        $this->step(
            'Modifications faites sur le serveur:',
            fn (): ?string => $this->merger->recordLocalChanges($prod, untracked: false),
            static fn (?string $sha): string => null === $sha ? 'aucune' : 'commitées (« Delta prod » ' . substr($sha, 0, 7) . ')',
        );
        $tag = $this->step(
            'Retour arrière:',
            fn (): string => $this->rollback->resetTo($prod, $target, $tagPrefix),
            static fn (string $tag): string => "tag « {$tag} » posé sur l'état quitté, prod ramenée à " . substr($target, 0, 7),
        );

        $this->restoreDependencies($prod, $before);
        $ok = $this->offerAssetsAndCache($input, $this->console, $prod, $before);

        $io->success("Prod ramenée à l'état visé. L'état quitté est gardé par le tag « {$tag} ».");
        $io->writeln(ProdRollback::TAG_PREFIX === $tagPrefix
            ? 'Pour revenir sur ce rollback : <comment>php bin/console mergit:rollback --annuler</comment>'
            : "Pour revenir sur cette annulation : <comment>git reset --hard {$tag}</comment> dans la prod.");
        $io->newLine();

        return $ok ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Annonce les versions de dépendances introuvables et laisse choisir.
     *
     * @param list<DependencyPlan> $missing
     *
     * @return bool True pour ramener le code quand même (dépendances actuelles gardées).
     */
    private function acceptMissing(SymfonyStyle $io, array $missing): bool
    {
        $lines = array_map(
            static fn (DependencyPlan $plan): string => "{$plan->dependency->value}/ : la version qu'attend le code visé ({$plan->dependency->lockFile()} {$plan->wanted})"
                . ' n’est plus dans ' . DependencyStore::STORE_DIR,
            $missing,
        );
        $io->warning(implode("\n", $lines));

        return self::KEEP === $io->choice('Que faire ?', [self::CANCEL, self::KEEP], self::CANCEL);
    }

    /**
     * Remet chaque dossier de dépendances à la version qu'attend le code, depuis son archive.
     *
     * @param string $before Commit quitté : un fichier de lock identique des deux côtés ne demande rien.
     *
     * @throws DeploymentException
     */
    private function restoreDependencies(string $prod, string $before): void
    {
        foreach ($this->dependencies->plan($prod, 'HEAD', null, $before) as $plan) {
            $dir = $plan->dependency->value . '/';

            if (!self::needsRestore($plan)) {
                continue;
            }
            if (!$plan->archived) {
                $this->io?->warning("{$dir} gardé dans sa version actuelle : celle qu'attend le code n'est plus archivée.");

                continue;
            }

            $this->step(
                "Restauration de {$dir}:",
                function () use ($prod, $plan): bool {
                    $this->dependencies->install($prod, $plan);

                    return true;
                },
                static fn (): string => "version {$plan->wanted} remise en place",
            );
        }
    }

    /**
     * Un dossier doit-il changer de version avec le code ?
     *
     * Oui s'il n'est pas déjà à la version attendue, sauf quand le fichier de lock est le même dans le code
     * quitté et dans le code visé alors que le registre ne connaît pas la version en place : cas d'un vendor/
     * copié avant la v1 (« mergit:deps »), qu'aucun rollback n'a de raison de toucher.
     */
    private static function needsRestore(DependencyPlan $plan): bool
    {
        if (null === $plan->wanted || $plan->isUpToDate()) {
            return false;
        }

        return !$plan->presentInProd || null !== $plan->installed || $plan->wanted !== $plan->previous;
    }

    /** @return string « abc1234 Déploiement 2026-12-08 09:10 — correctif » */
    private function describe(string $commit, string $repoDir): string
    {
        return OutputFormatter::escape(trim($this->runner->run(['log', '-1', '--format=%h %s', $commit], $repoDir)->getOutput()));
    }
}
