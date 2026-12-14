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

use Clchevrin\ProdMergit\Console\MergitStyle;
use Clchevrin\ProdMergit\Exception\DeploymentException;
use Clchevrin\ProdMergit\Model\ConflictReport;
use Clchevrin\ProdMergit\Model\ConflictSide;
use Clchevrin\ProdMergit\Model\Dependency;
use Clchevrin\ProdMergit\Model\DependencyPlan;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\ProdConsole;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\ProgressIndicator;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * Socle des commandes mergit : affichage des étapes, questions, conflits, fin de déploiement.
 *
 * Les commandes partagent une même présentation (titre d'étape en vert, indicateur de progression,
 * résultat sur la même ligne) et les mêmes questions « [o/N] », où « non » est la réponse par défaut
 * et celle du mode non interactif (-n). Le travail lui-même est dans les services (src/Service/).
 */
abstract class AbstractGitCommand extends Command
{
    /** Nombre maximum de lignes affichées par liste avant troncature. */
    protected const MAX_LISTED = 40;

    /** Arrêt d'une commande de prod lancée sans MERGIT_TARGET_DIR ailleurs que dans une prod déployée par mergit. */
    protected const NOT_A_PROD = "MERGIT_TARGET_DIR est absente, et ce dossier n'est pas une prod déployée par mergit.\n"
        . " - Dossier décompressé : renseignez MERGIT_RELAY_DIR et MERGIT_TARGET_DIR dans son .env.local.\n"
        . ' - Poste de dév : seul mergit:pack s’y lance.';

    /** Style de sortie de l'exécution courante (initialisé via {@see self::initIo()}). */
    protected ?SymfonyStyle $io = null;

    /** Indicateur de progression (spinner) de l'exécution courante. */
    private ?ProgressIndicator $progressIndicator = null;

    /** @param string $projectDir Racine du projet depuis lequel la commande est lancée. */
    public function __construct(#[Autowire('%kernel.project_dir%')] protected readonly string $projectDir)
    {
        parent::__construct();
    }

    /** @return SymfonyStyle Style de sortie de l'exécution courante, aussi mémorisé dans {@see self::$io} ; ses erreurs passent en -q ({@see MergitStyle}). */
    protected function initIo(InputInterface $input, OutputInterface $output): SymfonyStyle
    {
        $this->progressIndicator = new ProgressIndicator($output);

        return $this->io = new MergitStyle($input, $output);
    }

    /** Affiche un message de validation d'étape (« ✓ … »). */
    protected function ok(string $message): void { $this->io?->writeln("  <info>✓</info> {$message}"); }

    /** Affiche en vert le titre d'une étape. */
    protected function doSomethingTitle(string $message): void { $this->io?->writeln("<info>{$message}</info>"); }

    /** Démarre l'indicateur de progression. */
    protected function startProcess(): void { $this->progressIndicator?->start('Tâche en cours...'); }

    /** Fait avancer l'indicateur de progression d'un cran. */
    protected function advanceProcess(): void { $this->progressIndicator?->advance(); }

    /** Arrête l'indicateur de progression sur un message de fin (« échec » en cas d'erreur). */
    protected function finishProcess(string $message): void { $this->progressIndicator?->finish($message); }

    /**
     * Annonce une étape, l'exécute sous l'indicateur de progression, puis affiche son résultat.
     *
     * En cas d'exception, l'indicateur est clos sur « échec » avant qu'elle ne remonte : le message
     * d'erreur s'affiche alors sous l'étape qui l'a produit.
     *
     * @template T
     *
     * @param string $title Titre de l'étape.
     * @param callable(): T $task Travail à effectuer.
     * @param callable(T): string $done Message de fin, construit à partir du résultat.
     *
     * @return T Résultat de $task.
     */
    protected function step(string $title, callable $task, callable $done): mixed
    {
        $this->doSomethingTitle($title);
        $this->startProcess();

        try {
            $result = $task();
        } catch (\Throwable $e) {
            $this->finishProcess('échec');

            throw $e;
        }

        $this->finishProcess($done($result));

        return $result;
    }

    /**
     * Pose une question oui/non, « [o/N] » : « non » par défaut, et d'office en mode non interactif (-n).
     *
     * « o » comme « y » valent oui. Rien de ce qui modifie le relais ou la prod n'est appliqué sans cette réponse.
     */
    protected function confirm(InputInterface $input, string $question): bool
    {
        $io = $this->io;
        if (null === $io) {
            return false;
        }

        $answer = (new QuestionHelper())->ask($input, $io, new ConfirmationQuestion(" <info>{$question}</info> [o/N] ", false, '/^[oy]/i'));
        $io->newLine();

        return true === $answer;
    }

    /**
     * Affiche une liste de paires « clé : valeur » (valeurs en vert).
     *
     * @param array<string, string> $map
     */
    protected function ioMap(array $map): void
    {
        foreach ($map as $key => $value) {
            $this->io?->writeln("   - {$key} : <info>{$value}</info>");
        }
    }

    /**
     * Tronque une liste trop longue pour rester lisible en console.
     *
     * @param list<string> $items Liste à afficher.
     *
     * @return list<string> La liste, éventuellement écourtée d'une ligne de résumé.
     */
    protected function truncate(array $items): array
    {
        if (\count($items) <= self::MAX_LISTED) {
            return $items;
        }

        return [...\array_slice($items, 0, self::MAX_LISTED), '… et ' . (\count($items) - self::MAX_LISTED) . ' autre(s)'];
    }

    /**
     * Une ligne par fichier en conflit, avec ce qu'il demande.
     *
     * @param bool $clickable True pour une fusion réelle : chaque marqueur est désigné par « chemin absolu:ligne »,
     *                        lien vers le fichier ; false pour une simulation, où rien n'est encore écrit sur le disque.
     *
     * @return list<string>
     */
    protected function conflictLines(ConflictReport $report, bool $clickable): array
    {
        $lines = [];

        foreach ($report->markers as $conflict) {
            $where   = $clickable ? $this->fileLink($conflict->absolutePath, $conflict->location()) : OutputFormatter::escape($conflict->path);
            $lines[] = "{$where} — {$conflict->count} bloc(s) à arbitrer";
        }
        foreach ($report->deletions as $conflict) {
            $lines[] = OutputFormatter::escape($conflict->path) . (ConflictSide::Dev === $conflict->deletedIn
                ? ' — supprimé en dév, modifié en prod'
                : ' — supprimé en prod, modifié en dév');
        }
        foreach ($report->binaries as $path) {
            $lines[] = OutputFormatter::escape($path) . ' — modifié des deux côtés, sans fusion ligne à ligne possible : une version à choisir';
        }

        return $lines;
    }

    /**
     * Libellé cliquable vers un fichier local.
     *
     * Symfony n'émet pas le lien dans le terminal de PhpStorm, qui rend de lui-même cliquable un texte
     * « chemin:ligne » : le libellé est donc toujours le chemin absolu, suivi de la ligne.
     */
    protected function fileLink(string $absolutePath, string $label): string
    {
        // Chaque segment est encodé (espaces, accents), sauf la lettre de lecteur « C: ».
        $segments = array_map(
            static fn (string $segment): string => 1 === preg_match('/^[A-Za-z]:$/', $segment) ? $segment : rawurlencode($segment),
            explode('/', str_replace('\\', '/', $absolutePath)),
        );

        return '<href=file:///' . ltrim(implode('/', $segments), '/') . '>' . OutputFormatter::escape($label) . '</>';
    }

    /**
     * Propose de mettre en place les dossiers de dépendances qu'attend le code de la prod.
     *
     * Rien n'est demandé pour un dossier déjà à jour ; chaque copie est confirmée ([o/N]).
     *
     * @param string|null $sourceDir Dossier décompressé (B) ; null si la commande est lancée depuis la prod.
     * @param string|null $before Code d'avant le déploiement ; null pour une nouvelle prod.
     *
     * @return bool True si au moins un dossier a été mis en place.
     *
     * @throws DeploymentException
     */
    protected function offerDependencies(InputInterface $input, DependencyStore $store, string $prodDir, ?string $sourceDir, ?string $before): bool
    {
        $io = $this->io;
        if (null === $io) {
            return false;
        }

        $plans  = $store->plan($prodDir, 'HEAD', $sourceDir, $before);
        $copied = false;
        $this->doSomethingTitle('Dépendances:');
        if ([] === $plans) {
            $this->ok('aucun dossier de dépendances (' . Dependency::folders() . ')');
        }

        foreach ($plans as $plan) {
            $dir  = $plan->dependency->value . '/';
            $lock = $plan->dependency->lockFile();

            if (null === $plan->wanted) {
                $this->ok("{$dir} : {$lock} n'est pas versionné, rien à suivre");
            } elseif ($plan->isUpToDate()) {
                $this->ok("{$dir} : à jour ({$lock} {$plan->wanted})");
            } elseif (!$plan->isAvailable()) {
                $io->warning(
                    "{$dir} : la version qu'attend le code ({$lock} {$plan->wanted}) n'est ni dans le dossier décompressé,\n"
                    . 'ni dans ' . DependencyStore::STORE_DIR . '. '
                    . (null === $sourceDir
                        ? 'Relancez « mergit:merge » depuis le dossier décompressé : la prod étant à jour, il ne proposera que les dépendances.'
                        : "Le dossier décompressé n'a pas cette version : refaites l'archive (« mergit:pack ») après « composer install »."),
                );
            } else {
                $io->writeln("   {$dir} — " . self::dependencyReason($plan));
                if ($this->confirm($input, "Copier {$dir} dans la prod ?")) {
                    $archive = $plan->dependency->archiveName($plan->wanted);
                    $this->step(
                        "Mise en place de {$dir}:",
                        static fn (): array => $store->install($prodDir, $plan),
                        static fn (array $pruned): string => "en place (archive {$archive})"
                            . ([] === $pruned ? '' : ' ; ' . \count($pruned) . ' ancienne(s) archive(s) supprimée(s) (dependencies.keep)'),
                    );
                    $copied = true;
                }
            }
        }

        return $copied;
    }

    /**
     * Propose asset-map:compile (si la prod utilise AssetMapper), cache:clear, puis les commandes « post_deploy »,
     * avec le bin/console de la prod.
     *
     * Chaque commande tourne dans son propre processus : lancée depuis la prod juste après le remplacement
     * de vendor/, elle démarre sur le nouveau. Une commande « post_deploy » qui échoue arrête les suivantes :
     * une migration ratée ne doit pas être suivie d'un traitement qui compte sur elle.
     *
     * @param string|null $before Code d'avant ; null pour une nouvelle prod, où la compilation est recommandée.
     * @param list<string> $postDeploy Commandes du projet à proposer ensuite (jamais au rollback : il ne ramène pas la base).
     *
     * @return bool False si une commande de la prod a échoué (l'erreur est affichée).
     */
    protected function offerAssetsAndCache(InputInterface $input, ProdConsole $console, string $prodDir, ?string $before, array $postDeploy = []): bool
    {
        $io = $this->io;
        if (null === $io) {
            return true;
        }

        if (!$console->isAvailable($prodDir)) {
            $io->note('bin/console ou vendor/ absent de la prod : asset-map:compile, cache:clear et les commandes post_deploy ne peuvent pas y être lancés.');

            return true;
        }

        $ok = true;
        if ($console->usesAssetMapper($prodDir)) {
            $hint = $console->assetsChanged($prodDir, $before) ? ' (recommandé : importmap.php ou assets/ ont changé)' : '';
            if ($this->confirm($input, "Recompiler les assets dans public/ (asset-map:compile) ?{$hint}")) {
                $ok = $this->runProdConsole($console, $prodDir, 'asset-map:compile');
            }
        }
        if ($this->confirm($input, 'Vider le cache de la prod (cache:clear) ?')) {
            $ok = $this->runProdConsole($console, $prodDir, 'cache:clear') && $ok;
        }

        foreach ($postDeploy as $index => $command) {
            if (!$this->confirm($input, "Lancer « php bin/console {$command} » dans la prod ?")) {
                continue;
            }
            if (!$this->runProdConsole($console, $prodDir, $command)) {
                $left = \array_slice($postDeploy, $index + 1);
                if ([] !== $left) {
                    $io->note("Commandes post_deploy non proposées après cet échec : " . implode(', ', $left));
                }

                return false;
            }
        }

        return $ok;
    }

    /**
     * @param string $command Commande et ses arguments, séparés par des espaces (« doctrine:migrations:migrate --allow-no-migration »).
     *
     * @return bool True si la commande de la prod a réussi ; sinon son erreur est affichée.
     */
    private function runProdConsole(ProdConsole $console, string $prodDir, string $command): bool
    {
        $args    = preg_split('/\s+/', trim($command), -1, \PREG_SPLIT_NO_EMPTY) ?: [$command];
        $process = $this->step(
            "php bin/console {$command}:",
            fn (): Process => $console->run($prodDir, $args),
            static fn (Process $process): string => $process->isSuccessful() ? 'fait' : 'échec',
        );
        $detail = OutputFormatter::escape(trim($process->getErrorOutput() ?: $process->getOutput()));

        if (!$process->isSuccessful()) {
            $this->io?->error("« php bin/console {$command} » a échoué dans la prod :\n{$detail}");

            return false;
        }
        if ($this->io?->isVeryVerbose() && '' !== $detail) {
            $this->io->writeln('    ' . str_replace("\n", "\n    ", $detail));
        }

        return true;
    }

    /** @return string Pourquoi une copie est proposée. */
    private static function dependencyReason(DependencyPlan $plan): string
    {
        return match (true) {
            !$plan->presentInProd     => 'absent de la prod → copie indispensable',
            null === $plan->installed => 'version en place inconnue → copie recommandée',
            default                   => "{$plan->dependency->lockFile()} modifié → copie recommandée",
        };
    }
}
