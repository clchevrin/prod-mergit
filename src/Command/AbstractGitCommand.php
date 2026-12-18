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
use Clchevrin\ProdMergit\Exception\GitUnavailableException;
use Clchevrin\ProdMergit\Model\Dependency;
use Clchevrin\ProdMergit\Model\DependencyPlan;
use Clchevrin\ProdMergit\Service\ConfigWriter;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\Journal;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\ProdConsole;
use Composer\InstalledVersions;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Socle des commandes mergit : style de sortie, journal ({@see Journal}), et fin de déploiement partagée (dépendances, assets, cache).
 *
 * La présentation est dans {@see MergitStyle} ($this->io) ; le travail lui-même est dans les services (src/Service/).
 * Ne restent ici que les enchaînements de services communs à plusieurs commandes.
 */
abstract class AbstractGitCommand extends Command
{
    /** Arrêt d'une commande de prod lancée sans MERGIT_TARGET_DIR ailleurs que dans une prod déployée par mergit. */
    protected const NOT_A_PROD = "MERGIT_TARGET_DIR est absente, et ce dossier n'est pas une prod déployée par mergit.\n"
        . " - Dossier décompressé : renseignez MERGIT_RELAY_DIR et MERGIT_TARGET_DIR dans son .env.local.\n"
        . ' - Poste de dév : seul mergit:pack s’y lance.';

    /** Style de sortie de l'exécution courante : à créer par {@see self::initIo()} en tête d'execute(), sans quoi tout accès échoue. */
    protected MergitStyle $io;

    private ?Journal $journal = null;
    private ?GitRunner $journalGit = null;

    /** @param string $projectDir Racine du projet depuis lequel la commande est lancée. */
    public function __construct(#[Autowire('%kernel.project_dir%')] protected readonly string $projectDir)
    {
        parent::__construct();
    }

    /** Branche le journal, par le conteneur : les constructeurs des commandes n'ont pas à le connaître. Sans cet appel, rien n'est noté. */
    #[Required]
    public function useJournal(Journal $journal, GitRunner $git): void
    {
        $this->journal    = $journal;
        $this->journalGit = $git;
    }

    /**
     * Lance la commande en tenant son journal, et annonce en fin de course son code et son fichier.
     *
     * Le code retour et les erreurs ne sont pas modifiés. Après un échec, l'état des dépôts est noté en plus.
     */
    public function run(InputInterface $input, OutputInterface $output): int
    {
        if (null === $this->journal) {
            return $this->runAndReport($input, $output);
        }

        $this->journal->start((string) $this->getName(), $this->journalContext($input));
        try {
            $status = $this->runAndReport($input, $output);
        } catch (\Throwable $e) {
            $this->journal->exception($e);
            $this->endJournal($this->journal, $output, Command::FAILURE);

            throw $e;
        }
        $this->endJournal($this->journal, $output, $status);

        return $status;
    }

    /** Lance la commande ; l'arrêt qu'elle n'a pas affiché elle-même l'est ici, git pouvant refuser un dossier dès ses premiers contrôles. */
    private function runAndReport(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (\Throwable $e) {
            if (!$e instanceof DeploymentException) {
                throw $e;
            }
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    /** Crée le style de sortie de l'exécution courante ({@see self::$io}). */
    protected function initIo(InputInterface $input, OutputInterface $output): void { $this->io = new MergitStyle($input, $output, $this->journal); }

    /**
     * Branche git sur la commande en cours : sa verbosité, et la question à poser si un dossier appartient à un autre compte.
     *
     * mergit:check n'en a pas l'usage : il ne modifie rien, pas même la configuration git, et se contente de signaler le dossier.
     */
    protected function useGit(GitRunner $git, OutputInterface $output): void
    {
        $git->useOutput($output);
        $git->askBeforeAllowing(function (string $explanation): bool {
            $this->io->warning("{$explanation}\n\nRien n'est abîmé, c'est une sécurité de git. Si vous êtes d'accord, mergit le note dans la configuration git de votre compte, pour ce seul dossier.");

            return $this->io->confirm('Autoriser git à travailler dans ce dossier avec votre compte ?');
        });
    }

    /**
     * Contrôle git et annonce sa version.
     *
     * @param bool $relay True si la commande passe par le relais ({@see GitRunner::ensureSupported()}).
     *
     * @return bool False si git ne convient pas : l'erreur est affichée, la commande doit s'arrêter.
     */
    protected function checkGit(GitRunner $git, bool $relay = false): bool
    {
        try {
            $version = $git->ensureSupported($relay);
        } catch (GitUnavailableException $e) {
            $this->io->error($e->getMessage());

            return false;
        }
        GitRunner::covers($version) ? $this->io->ok("git {$version}") : $this->io->warn("git {$version} : cette version de mergit couvre git " . GitRunner::COVERED);

        return true;
    }

    /** Note dans le journal un détail qui n'a pas sa place à l'écran. Git, la console de la prod, l'affichage et les réponses y sont déjà. */
    protected function log(string $message): void { $this->journal?->log('info', $message); }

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
    protected function offerDependencies(DependencyStore $store, string $prodDir, ?string $sourceDir, ?string $before): bool
    {
        $plans  = $store->plan($prodDir, 'HEAD', $sourceDir, $before);
        $copied = false;
        $this->io->stepTitle('Dépendances:');
        if ([] === $plans) {
            $this->io->ok('aucun dossier de dépendances (' . Dependency::folders() . ')');
        }

        foreach ($plans as $plan) {
            $dir  = $plan->dependency->value . '/';
            $lock = $plan->dependency->lockFile();
            $this->log(sprintf(
                '%s attendu %s, en place %s (dossier %s), avant %s, source %s, archive %s',
                $dir,
                $plan->wanted ?? '—',
                $plan->installed ?? 'inconnu',
                $plan->presentInProd ? 'présent' : 'absent',
                $plan->previous ?? '—',
                $plan->source ?? 'aucune',
                $plan->archived ? 'présente' : 'absente',
            ));

            if (null === $plan->wanted) {
                $this->io->ok("{$dir} : {$lock} n'est pas versionné, rien à suivre");
            } elseif ($plan->isUpToDate()) {
                $this->io->ok("{$dir} : à jour ({$lock} {$plan->wanted})");
            } elseif (!$plan->isAvailable()) {
                $this->io->warning(
                    "{$dir} : la version qu'attend le code ({$lock} {$plan->wanted}) n'est ni dans le dossier décompressé,\n"
                    . 'ni dans ' . DependencyStore::STORE_DIR . '. '
                    . (null === $sourceDir
                        ? 'Relancez « mergit:merge » depuis le dossier décompressé : la prod étant à jour, il ne proposera que les dépendances.'
                        : "Le dossier décompressé n'a pas cette version : refaites l'archive (« mergit:pack ») après « composer install »."),
                );
            } else {
                $this->io->detail("{$dir} — " . self::dependencyReason($plan));
                if ($this->io->confirm("Copier {$dir} dans la prod ?")) {
                    $archive = $plan->dependency->archiveName($plan->wanted);
                    $this->io->step(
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
     * Propose cache:clear, asset-map:compile (si la prod utilise AssetMapper), puis les commandes « post_deploy »,
     * avec le bin/console de la prod.
     *
     * Le cache d'abord : asset-map:compile lit la configuration qu'il contient. Cas concret : une livraison ajoute le dossier
     * theme/ à asset_mapper.yaml ; compilés sur l'ancien cache, les assets de theme/ manqueraient.
     *
     * Chaque commande tourne dans son propre processus : lancée depuis la prod juste après le remplacement
     * de vendor/, elle démarre sur le nouveau. Une commande « post_deploy » qui échoue arrête les suivantes :
     * une migration ratée ne doit pas être suivie d'un traitement qui compte sur elle.
     *
     * @param string|null $before Code d'avant ; null pour une nouvelle prod, où la compilation est recommandée.
     * @param list<string> $postDeploy Commandes du projet à proposer ensuite (jamais au rollback : il ne ramène pas la base).
     *
     * @return list<string> Commandes acceptées qui ont échoué, leur cause déjà affichée : à donner à {@see self::conclude()}.
     */
    protected function offerAssetsAndCache(ProdConsole $console, string $prodDir, ?string $before, array $postDeploy = []): array
    {
        if (!$console->isAvailable($prodDir)) {
            // Sans vendor/, conclude() en fait une erreur : inutile de le dire deux fois.
            if (!$console->lacksVendor($prodDir)) {
                $this->io->note('bin/console absent de la prod : cache:clear, asset-map:compile et les commandes post_deploy ne peuvent pas y être lancés.');
            }

            return [];
        }

        $failed = [];
        if (!$this->offerCommand($console, $prodDir, 'cache:clear', 'Vider le cache de la prod (cache:clear) ?')) {
            $failed[] = 'cache:clear';
        }
        if ($console->usesAssetMapper($prodDir)) {
            $hint = $console->assetsChanged($prodDir, $before) ? ' (recommandé : importmap.php ou assets/ ont changé)' : '';
            if (!$this->offerCommand($console, $prodDir, 'asset-map:compile', "Recompiler les assets dans public/ (asset-map:compile) ?{$hint}")) {
                $failed[] = 'asset-map:compile';
            }
        }

        foreach ($postDeploy as $index => $command) {
            if ($this->offerCommand($console, $prodDir, $command, "Lancer « php bin/console {$command} » dans la prod ?")) {
                continue;
            }
            $failed[] = $command;
            $left     = \array_slice($postDeploy, $index + 1);
            if ([] !== $left) {
                $this->io->note('Commandes post_deploy non proposées après cet échec : ' . implode(', ', $left));
            }

            break;
        }

        return $failed;
    }

    /**
     * Termine un déploiement ou un rollback : « [OK] » seulement si tout ce qui a été accepté a réussi.
     *
     * Une prod sans vendor/ est une erreur, même si la copie a été refusée : le site ne peut pas démarrer. Un vendor/ présent mais
     * pas à la version attendue n'en est pas une : c'est un choix, et le site peut très bien fonctionner.
     *
     * @param string $success Message de réussite.
     * @param list<string> $failed Commandes de la prod qui ont échoué.
     *
     * @return int Code retour de la commande.
     */
    protected function conclude(ProdConsole $console, string $prodDir, string $success, array $failed): int
    {
        if ($console->lacksVendor($prodDir)) {
            $this->io->error(
                "Le code est en place, mais vendor/ est absent de la prod, ou vide : le site ne peut pas démarrer.\n"
                . 'Pour le copier, lancez « mergit:merge » depuis le dossier décompressé.',
            );

            return Command::FAILURE;
        }
        if ([] !== $failed) {
            $this->io->error("Le code est en place, mais tout n'a pas réussi. En échec :\n - php bin/console " . implode("\n - php bin/console ", $failed));

            return Command::FAILURE;
        }
        $this->io->success($success);

        return Command::SUCCESS;
    }

    /**
     * Propose une commande de la prod et la lance si la réponse est oui.
     *
     * Si elle échoue, sa cause s'affiche en une ou deux lignes ; sa sortie complète est dans le journal.
     *
     * @param string $command Commande et ses arguments, séparés par des espaces (« doctrine:migrations:migrate --allow-no-migration »).
     *
     * @return bool False si la commande a été acceptée et a échoué.
     */
    private function offerCommand(ProdConsole $console, string $prodDir, string $command, string $question): bool
    {
        if (!$this->io->confirm($question)) {
            return true;
        }

        $args    = preg_split('/\s+/', trim($command), -1, \PREG_SPLIT_NO_EMPTY) ?: [$command];
        $process = $this->io->step(
            "php bin/console {$command}:",
            fn (): Process => $console->run($prodDir, $args),
            static fn (Process $process): string => $process->isSuccessful() ? 'fait' : 'échec',
        );

        // Sans journal (dossier var/log en lecture seule), l'écran est le seul endroit où lire le détail d'un échec.
        $detail = trim($process->getErrorOutput() . "\n" . $process->getOutput());
        if ('' !== $detail && ($this->io->isVeryVerbose() || (!$process->isSuccessful() && true !== $this->journal?->isOpen()))) {
            $this->io->detail(OutputFormatter::escape($detail));
        }
        if (!$process->isSuccessful()) {
            $this->io->failure(OutputFormatter::escape(ProdConsole::cause($process)));
            $this->io->newLine();
        }

        return $process->isSuccessful();
    }

    /** Clôt le journal et l'annonce ; s'il n'a pas pu être écrit, n'affiche rien. */
    private function endJournal(Journal $journal, OutputInterface $output, int $status): void
    {
        if (Command::SUCCESS !== $status) {
            $this->journalGit?->journalState();
        }
        $journal->finish($status);

        if (null !== $journal->path()) {
            $line = 'Journal ' . $journal->code() . ' : ' . OutputFormatter::escape($journal->path());
            $output->writeln(Command::SUCCESS === $status ? "<fg=gray>{$line}</>" : "<comment>{$line}</comment>");
        }
    }

    /** @return array<string, string> Ce qui change d'un poste ou d'un lancement à l'autre. */
    private function journalContext(InputInterface $input): array
    {
        $package  = 'clchevrin/prod-mergit';
        $settings = "{$this->projectDir}/" . ConfigWriter::SETTINGS_FILE;
        $free     = @disk_free_space($this->projectDir);

        return [
            'commande'          => (string) $input,
            'mergit'            => InstalledVersions::isInstalled($package) ? InstalledVersions::getPrettyVersion($package) . ' ' . InstalledVersions::getReference($package) : '?',
            'php'               => \PHP_VERSION . ' (' . \PHP_BINARY . ', ' . (php_ini_loaded_file() ?: 'sans php.ini') . ', mémoire ' . \ini_get('memory_limit') . ')',
            'système'           => php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('v') . ', utilisateur ' . get_current_user(),
            'dossier du projet' => $this->projectDir,
            'dossier courant'   => getcwd() ?: '?',
            'place libre'       => false === $free ? '?' : round($free / 1024 ** 3, 1) . ' Go',
            'interactif'        => $input->isInteractive() ? 'oui' : 'non',
            'MERGIT_RELAY_DIR'  => self::variable('MERGIT_RELAY_DIR'),
            'MERGIT_TARGET_DIR' => self::variable('MERGIT_TARGET_DIR'),
            'APP_ENV'           => self::variable('APP_ENV'),
            'réglages'          => is_file($settings) ? "\n" . file_get_contents($settings) : 'pas de ' . ConfigWriter::SETTINGS_FILE,
        ];
    }

    /** @return string Valeur d'une variable d'environnement, telle que la lit {@see MergitContext}. */
    private static function variable(string $name): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return \is_string($value) && '' !== $value ? $value : '(absente)';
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
