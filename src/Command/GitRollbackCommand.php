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

/**
 * Ramène la prod à l'état d'avant le dernier déploiement ; « --annuler » revient sur le dernier rollback.
 *
 * Se lance depuis B (cible : MERGIT_TARGET_DIR) ou depuis la prod elle-même (sans MERGIT_TARGET_DIR).
 *
 * Déroulé
 * -------
 *   1. État visé : premier parent de la dernière fusion (ou, avec « --annuler », le dernier tag
 *      « avant-rollback-… ») ; ce qui sera retiré est listé, puis la confirmation demandée.
 *   2. Dépendances : chaque dossier doit revenir à la version qu'attend le code visé. Si une archive
 *      manque (supprimée à la main), choix : annuler le rollback, ou ramener le code en gardant les
 *      dépendances actuelles. Par défaut : annuler.
 *   3. Les fichiers suivis modifiés sur le serveur sont commités (« Delta prod »).
 *   4. Dépendances restaurées depuis leurs archives. Elles passent avant le code : si le site garde un fichier
 *      de vendor/ ouvert, la commande s'arrête sans avoir touché au code, et il suffit de la relancer.
 *   5. Un tag garde l'état quitté, puis la prod revient à l'état visé ; cache:clear et asset-map:compile
 *      sont ensuite proposés.
 *
 * Seul le code revient en arrière : ce que le serveur a produit (documents déposés, var/) reste en place ({@see ProdRollback::resetTo()}).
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
        $this->initIo($input, $output);
        $undo = true === $input->getOption('annuler');
        $this->useGit($this->runner, $output);
        $this->io->title($undo ? 'Annulation du dernier rollback' : "Retour à l'état d'avant le dernier déploiement");

        if (!$this->checkGit($this->runner)) {
            return Command::FAILURE;
        }

        $prod = $this->context->targetDir();
        $this->io->map(['prod' => $prod]);
        $this->io->newLine();

        $damage = $this->merger->damage($prod);
        if (null !== $damage) {
            $this->io->error($damage);

            return Command::FAILURE;
        }
        if ($this->context->targetIsProject() && !$this->merger->isProd($prod)) {
            $this->io->error(self::NOT_A_PROD);

            return Command::FAILURE;
        }
        if (!file_exists("{$prod}/.git")) {
            $this->io->error("La prod n'est pas un dépôt git : il n'y a rien à ramener en arrière.\n  {$prod}");

            return Command::FAILURE;
        }
        if ($this->merger->mergeInProgress($prod)) {
            $this->io->error(
                "Une fusion est en cours dans la prod : il n'y a pas de déploiement terminé à annuler.\n"
                . "  - pour la terminer  : php bin/console mergit:audit\n"
                . '  - pour l’abandonner : php bin/console mergit:merge --abort',
            );

            return Command::FAILURE;
        }

        try {
            return $undo ? $this->undo($prod) : $this->rollBack($prod);
        } catch (DeploymentException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    /** @throws DeploymentException */
    private function rollBack(string $prod): int
    {
        $merge = $this->rollback->lastMerge($prod);
        if (null === $merge) {
            $this->io->success("Aucun déploiement à annuler : la prod n'a encore reçu aucune fusion.");

            return Command::SUCCESS;
        }

        $target = $this->runner->mustRun(['rev-parse', "{$merge}^1"], $prod, "Lecture de l'état d'avant le déploiement impossible.");
        $this->io->map(['déploiement annulé' => $this->describe($merge, $prod), 'état visé         ' => $this->describe($target, $prod)]);

        return $this->goTo($prod, $target, $merge, ProdRollback::TAG_PREFIX, "Revenir à l'état d'avant ce déploiement ?");
    }

    /** @throws DeploymentException */
    private function undo(string $prod): int
    {
        $tag = $this->rollback->lastRollbackTag($prod);
        if (null === $tag) {
            $this->io->success("Aucun rollback à annuler : la prod n'a pas de tag « " . ProdRollback::TAG_PREFIX . '… ».');

            return Command::SUCCESS;
        }

        $target = $this->runner->mustRun(['rev-parse', "{$tag}^{commit}"], $prod, "Lecture du tag « {$tag} » impossible.");
        if ($target === $this->runner->mustRun(['rev-parse', 'HEAD'], $prod, 'Lecture de la prod impossible.')) {
            $this->io->success("La prod est déjà à l'état du tag « {$tag} » : rien à annuler.");

            return Command::SUCCESS;
        }
        $this->io->map(['tag' => $tag, 'état visé' => $this->describe($target, $prod)]);

        $since = trim($this->runner->run(['merge-base', $target, 'HEAD'], $prod)->getOutput());

        return $this->goTo($prod, $target, '' === $since ? 'HEAD' : $since, ProdRollback::UNDO_TAG_PREFIX, "Revenir à l'état d'avant le rollback (« {$tag} ») ?");
    }

    /**
     * Étapes communes : ce qui sera retiré, confirmation, dépendances, retour du code, puis cache et assets.
     *
     * @param string $since Commit depuis lequel tout changement a été fait sur le serveur.
     * @param string $tagPrefix Tag posé sur l'état quitté.
     *
     * @throws DeploymentException
     */
    private function goTo(string $prod, string $target, string $since, string $tagPrefix, string $question): int
    {
        $removed = array_values(array_filter(explode("\n", $this->runner->mustRun(
            ['log', '--first-parent', '--format=%h %s', "{$target}..HEAD"],
            $prod,
            "Lecture de l'historique de la prod impossible.",
        ))));
        if ([] !== $removed) {
            $this->io->newLine();
            $this->io->stepTitle('Commits quittés (gardés par un tag, rien n’est perdu):');
            $this->io->shortListing(array_map(OutputFormatter::escape(...), $removed));
        }
        if ($this->merger->hasLocalChanges($prod, untracked: false)) {
            $this->io->note(
                "Des fichiers modifiés sur le serveur seront d'abord commités (« Delta prod ») : le tag les garde.\n"
                . 'Les fichiers non suivis (documents déposés, etc.) ne sont ni commités ni touchés.',
            );
        }

        // Les versions de dépendances qu'attend le code visé sont-elles toutes disponibles ?
        $missing = array_values(array_filter(
            $this->dependencies->plan($prod, $target, null, 'HEAD'),
            static fn (DependencyPlan $plan): bool => self::needsRestore($plan) && !$plan->archived,
        ));

        if (!$this->io->confirm($question)) {
            $this->io->note("Rien n'a été modifié.");

            return Command::SUCCESS;
        }
        if ([] !== $missing && !$this->acceptMissing($missing)) {
            $this->io->note("Rollback annulé : rien n'a été modifié.");

            return Command::SUCCESS;
        }

        $before = $this->runner->mustRun(['rev-parse', 'HEAD'], $prod, 'Lecture de la prod impossible.');
        $this->io->step(
            'Modifications faites sur le serveur:',
            fn (): ?string => $this->merger->recordLocalChanges($prod, untracked: false),
            static fn (?string $sha): string => null === $sha ? 'aucune' : 'commitées (« Delta prod » ' . substr($sha, 0, 7) . ')',
        );
        $this->restoreDependencies($prod, $target, $before, ProdRollback::TAG_PREFIX === $tagPrefix ? '« mergit:rollback »' : '« mergit:rollback --annuler »');
        ['tag' => $tag, 'kept' => $kept] = $this->io->step(
            'Retour arrière:',
            fn (): array => $this->rollback->resetTo($prod, $target, $tagPrefix, $since),
            static fn (array $done): string => "tag « {$done['tag']} » posé sur l'état quitté, prod ramenée à " . substr($target, 0, 7),
        );
        if ([] !== $kept) {
            $this->io->stepTitle('Fichiers du serveur, laissés en place:');
            $this->io->shortListing(array_map(static fn (string $path): string => OutputFormatter::escape($path) . (file_exists("{$prod}/{$path}") ? '' : ' (supprimé)'), $kept));
        }

        $failed = $this->offerAssetsAndCache($this->console, $prod, $before);
        $status = $this->conclude($this->console, $prod, "Prod ramenée à l'état visé. L'état quitté est gardé par le tag « {$tag} ».", $failed);
        $this->io->writeln(ProdRollback::TAG_PREFIX === $tagPrefix
            ? 'Pour revenir sur ce rollback : <comment>php bin/console mergit:rollback --annuler</comment>'
            : 'Pour revenir sur cette annulation : <comment>php bin/console mergit:rollback</comment>');
        $this->io->newLine();

        return $status;
    }

    /**
     * Annonce les versions de dépendances introuvables et laisse choisir.
     *
     * @param list<DependencyPlan> $missing
     *
     * @return bool True pour ramener le code quand même (dépendances actuelles gardées).
     */
    private function acceptMissing(array $missing): bool
    {
        $lines = array_map(
            static fn (DependencyPlan $plan): string => "{$plan->dependency->value}/ : la version qu'attend le code visé ({$plan->dependency->lockFile()} {$plan->wanted})"
                . ' n’est plus dans ' . DependencyStore::STORE_DIR,
            $missing,
        );
        $this->io->warning(implode("\n", $lines));

        return self::KEEP === $this->io->choice('Que faire ?', [self::CANCEL, self::KEEP], self::CANCEL);
    }

    /**
     * Remet chaque dossier de dépendances à la version qu'attend le code visé, depuis son archive.
     *
     * Cas concret : IIS garde un fichier de vendor/ ouvert. Le code ramené en premier, un rollback relancé annulait un déploiement
     * de plus, la dernière fusion n'étant déjà plus la même.
     *
     * @param string $before Commit quitté : un fichier de lock identique des deux côtés ne demande rien.
     * @param string $retry Commande à relancer si un fichier ouvert bloque la mise en place.
     *
     * @throws DeploymentException
     */
    private function restoreDependencies(string $prod, string $target, string $before, string $retry): void
    {
        foreach ($this->dependencies->plan($prod, $target, null, $before) as $plan) {
            $dir = $plan->dependency->value . '/';

            if (!self::needsRestore($plan)) {
                continue;
            }
            if (!$plan->archived) {
                $this->io->warning("{$dir} gardé dans sa version actuelle : celle qu'attend le code n'est plus archivée.");

                continue;
            }

            $this->io->step(
                "Restauration de {$dir}:",
                function () use ($prod, $plan, $retry): bool {
                    $this->dependencies->install($prod, $plan, $retry);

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
