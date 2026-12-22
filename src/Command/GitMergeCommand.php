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
use Clchevrin\ProdMergit\Model\Delivery;
use Clchevrin\ProdMergit\Model\IgnoreGap;
use Clchevrin\ProdMergit\Model\ProdState;
use Clchevrin\ProdMergit\Model\Simulation;
use Clchevrin\ProdMergit\Model\SourceCheck;
use Clchevrin\ProdMergit\Service\ConflictInspector;
use Clchevrin\ProdMergit\Service\DeliveryBuilder;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use Clchevrin\ProdMergit\Service\InstalledPackages;
use Clchevrin\ProdMergit\Service\MergeSimulator;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\MergitSettings;
use Clchevrin\ProdMergit\Service\ProdConsole;
use Clchevrin\ProdMergit\Service\ProdIgnore;
use Clchevrin\ProdMergit\Service\ProdMerger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Livre le dossier décompressé (B) dans la prod (D), en passant par le relais (C).
 *
 * À lancer depuis B, jamais depuis la prod : toute la configuration vit dans le .env.local de B
 * (MERGIT_RELAY_DIR pour le relais, MERGIT_TARGET_DIR pour la prod).
 *
 * Déroulé
 * -------
 *   1. Contrôles : version de git, variables, B différent de la prod, aucune fusion en cours en prod, dépendances
 *      ignorées par le .gitignore et conformes à leur fichier de lock.
 *   2. Préparation de B (.git créé s'il manque), du relais (créé s'il manque) et du remote.
 *   3. Garde-fou Source-HEAD : l'archive doit contenir la dernière livraison ; sinon, « Livrer quand même ? [o/N] ».
 *   4. Fichiers que le .gitignore de la prod protège et que la livraison remplacerait : question, puis
 *      commit de livraison construit à côté de B (HEAD et index de B inchangés), déposé sur une
 *      référence temporaire du relais : « main » n'est pas touché.
 *   5. Simulation dans la prod (git merge-tree) et rapport : nature de la prod (nouvelle ou en
 *      service), ajouts, modifications, renommages, suppressions et conflits prévus.
 *      « --dry-run » s'arrête là.
 *   6. « Lancer la fusion ? [o/N] », puis « Appliquer les N suppressions ? [o/N] » s'il y en a.
 *      En mode non interactif (-n), la réponse est « non » : rien n'est appliqué.
 *   7. Livraison placée sur « main » du relais, puis, selon la prod : clone (nouvelle prod),
 *      « Baseline prod » (en service, sans historique) ou « Delta prod » (modifications non commitées).
 *   8. Fusion, suppressions refusées remises en place ; conflits → dépendances de la livraison
 *      archivées dans la prod (pour un audit lancé d'où l'on veut), liste et renvoi vers mergit:audit,
 *      sinon commit de déploiement normé.
 *   9. Dépendances (copie proposée pour chaque dossier dont la version en place diffère de celle
 *      qu'attend le code), puis cache:clear, asset-map:compile et les commandes « post_deploy »,
 *      chacun après confirmation. Quand la prod est déjà à jour, seules les dépendances restées en
 *      retard sont proposées. « [OK] » vient en dernier, si tout ce qui a été accepté a réussi.
 *
 * « --abort » abandonne une fusion restée en conflit, après confirmation.
 */
#[AsCommand(
    name: 'mergit:merge',
    description: 'Livre le dossier décompressé dans la prod via le relais (--dry-run : simulation seule ; --abort : abandonne une fusion en conflit).',
)]
final class GitMergeCommand extends AbstractGitCommand
{
    /**
     * @param GitRunner $runner Exécution de git.
     * @param MergitContext $context Emplacements du déploiement.
     * @param DeliveryBuilder $delivery Préparation de B et construction de la livraison.
     * @param MergeSimulator $simulator Simulation de la fusion en prod.
     * @param ConflictInspector $inspector État des conflits après la fusion.
     * @param ProdMerger $merger Application de la livraison en prod.
     * @param DependencyStore $dependencies Dossiers de dépendances de la prod.
     * @param ProdConsole $console bin/console de la prod (assets, cache, post_deploy).
     * @param IgnoreChecker $ignore Lecture du .gitignore de B (dépendances).
     * @param ProdIgnore $prodIgnore Fichiers que la prod protège.
     * @param MergitSettings $settings Réglages du projet (commandes post_deploy).
     */
    public function __construct(
        private readonly GitRunner $runner,
        private readonly MergitContext $context,
        private readonly DeliveryBuilder $delivery,
        private readonly MergeSimulator $simulator,
        private readonly ConflictInspector $inspector,
        private readonly ProdMerger $merger,
        private readonly DependencyStore $dependencies,
        private readonly ProdConsole $console,
        private readonly IgnoreChecker $ignore,
        private readonly ProdIgnore $prodIgnore,
        private readonly MergitSettings $settings = new MergitSettings(),
    ) {
        parent::__construct($context->projectDir());
    }

    /** Déclare les options « dry-run », « abort » et « message ». */
    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, "Simule la fusion et affiche ce qu'elle changerait, sans rien appliquer.")
            ->addOption('abort', null, InputOption::VALUE_NONE, 'Abandonne la fusion restée en conflit dans la prod (après confirmation).')
            ->addOption('message', 'm', InputOption::VALUE_REQUIRED, 'Message ajouté au titre de la livraison et du déploiement.');
    }

    /**
     * Enchaîne contrôles, livraison et simulation, puis, sauf « --dry-run », la fusion après confirmation.
     *
     * @return int {@see Command::SUCCESS}, y compris quand des conflits attendent l'audit ou que la fusion
     *             n'est pas confirmée (rien n'a alors été appliqué) ; {@see Command::FAILURE} sur erreur.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->initIo($input, $output);
        $dryRun = true === $input->getOption('dry-run');
        $abort  = true === $input->getOption('abort');
        $this->useGit($this->runner, $output);
        $this->io->title($abort ? 'Abandon de la fusion en cours' : 'Livraison vers la prod' . ($dryRun ? ' — simulation' : ''));

        if (!$this->checkGit($this->runner, relay: !$abort)) {
            return Command::FAILURE;
        }

        if ($abort && $dryRun) {
            $this->io->error('« --abort » et « --dry-run » ne se combinent pas.');

            return Command::FAILURE;
        }

        try {
            return $abort ? $this->abort() : $this->deliverToProd($input, $dryRun);
        } catch (DeploymentException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    /**
     * Étapes 1 à 8 : contrôles, livraison, simulation, confirmations, puis fusion.
     *
     * @throws DeploymentException
     */
    private function deliverToProd(InputInterface $input, bool $dryRun): int
    {
        // --- Étape 1 : contrôles ------------------------------------------------
        $relay   = $this->context->relayDir();
        $source  = $this->context->projectDir();
        $target  = $this->context->targetDir();
        $remote  = $this->context->remoteName();
        $message = $input->getOption('message');
        $message = \is_string($message) ? $message : null;

        if (null === $relay) {
            $this->io->error("MERGIT_RELAY_DIR est absente : renseignez dans le .env.local de ce dossier le chemin du relais (dépôt bare).");

            return Command::FAILURE;
        }
        if ($this->context->targetIsProject()) {
            $this->io->error(
                "MERGIT_TARGET_DIR est absente ou désigne ce dossier même.\n\n"
                . "« mergit:merge » se lance depuis le dossier décompressé et livre dans la prod : renseignez\n"
                . 'MERGIT_TARGET_DIR (chemin de la prod) dans le .env.local de ce dossier.',
            );

            return Command::FAILURE;
        }
        $stop = MergitContext::overlap(['relais' => $relay, 'prod' => $target, 'dossier décompressé' => $source]) ?? $this->merger->damage($target);
        if (null !== $stop) {
            $this->io->error($stop);

            return Command::FAILURE;
        }
        if ($this->merger->mergeInProgress($target)) {
            $this->io->error(
                "Une fusion est déjà en cours dans la prod :\n  {$target}\n\n"
                . "Terminez-la (php bin/console mergit:audit) ou abandonnez-la (php bin/console mergit:merge --abort)\n"
                . "avant d'en lancer une autre.",
            );

            return Command::FAILURE;
        }
        // Le .gitignore de B décide de ce qui est livré : une dépendance non ignorée partirait dans le relais.
        $unignored = $this->ignore->unignoredDependencies($source);
        if ([] !== $unignored) {
            $this->io->error(IgnoreChecker::explain($unignored));

            return Command::FAILURE;
        }
        // Un dossier de dépendances qui ne correspond pas à son fichier de lock serait archivé sous une version qu'il n'a pas.
        $faulty = InstalledPackages::faulty(InstalledPackages::review($source));
        if ([] !== $faulty) {
            $this->io->error(
                InstalledPackages::explain($faulty) . "\n\nRien n'a été appliqué. Sur le poste de dév, lancez "
                . InstalledPackages::commands($faulty) . ", puis refaites l'archive (mergit:pack).",
            );

            return Command::FAILURE;
        }

        $this->io->map(['dossier décompressé' => $source, 'relais' => $relay, 'prod' => $target, 'remote' => $remote]);
        $this->io->newLine();

        // --- Étapes 2 à 4 : préparation, garde-fou, livraison sur la référence temporaire --
        $delivery = $this->deliver($source, $target, $relay, $remote, $message, $dryRun);
        if (null === $delivery) {
            $this->io->note("Livraison abandonnée : rien n'a été appliqué, ni sur le relais ni en prod.");

            return Command::SUCCESS;
        }

        // La référence temporaire est retirée quoi qu'il arrive : elle ne doit pas traîner sur le relais.
        try {
            // --- Étape 5 : simulation et rapport ---------------------------------
            $simulation = $this->io->step(
                'Simulation de la fusion dans la prod:',
                fn (): Simulation => $this->simulator->simulate($target, $remote, $relay, $delivery->sha),
                static fn (): string => 'terminée — aucun fichier de la prod modifié',
            );
            $this->report($simulation, $target);

            // Mêmes fichiers, mais .git de la prod supprimé : sans fusion, elle resterait sans commit, et les commandes suivantes
            // ne sauraient ni lire la version de ses dépendances, ni la reconnaître comme une prod, ni revenir en arrière.
            $relink = $simulation->isNoop() && ProdState::WithoutHistory === $simulation->prodState;
            if ($relink) {
                $this->io->note(
                    "Les fichiers de la prod sont ceux de cette livraison, mais son historique git a disparu.\n"
                    . 'La fusion ne changera aucun fichier : elle recrée cet historique, dont dépendent le rollback et les livraisons suivantes.',
                );
            }
            $missing = \count($simulation->missing);
            if ($simulation->isNoop() && !$relink && 0 !== $missing && !$dryRun && $this->io->confirm("Remettre les {$missing} fichier(s) absent(s) de la prod ?")) {
                $this->recordServerChanges($target);
                $this->restore($target, $delivery, $simulation);

                return $this->finish($target, $source, 'HEAD^1', "Prod complétée :\n{$target}");
            }
            if ($simulation->isNoop() && !$relink) {
                $noop = "La prod est déjà à l'état de cette livraison : la fusion n'aurait aucun effet.";
                if ($dryRun) {
                    $this->io->success($noop);

                    return Command::SUCCESS;
                }

                // Code à jour : seules les dépendances restées en retard sont proposées (cache et assets s'il y a eu copie).
                $this->io->ok($noop);
                $this->io->newLine();

                return $this->finish($target, $source, null, "Livraison terminée :\n{$target}", codeChanged: false);
            }
            if ($dryRun) {
                $this->io->success("Simulation terminée : rien n'a été fusionné, et la référence temporaire du relais a été retirée.");

                return Command::SUCCESS;
            }

            // --- Étape 6 : confirmations ------------------------------------------
            if (!$this->io->confirm("Lancer la fusion dans {$target} ?")) {
                $this->io->note("Fusion non lancée : rien n'a été appliqué, ni sur le relais ni en prod.");

                return Command::SUCCESS;
            }
            $deletions      = \count($simulation->deleted);
            $applyDeletions = 0 === $deletions || $this->io->confirm("Appliquer les {$deletions} suppression(s) ? Sinon, ces fichiers restent en prod.");
            $restoreMissing = 0 !== $missing && $this->io->confirm("Remettre les {$missing} fichier(s) absent(s) de la prod ?");

            // --- Étapes 7 et 8 : relais, puis prod --------------------------------
            $this->io->step(
                'Livraison sur le relais:',
                function () use ($source, $remote, $delivery): bool {
                    $this->delivery->promote($source, $remote, $delivery);

                    return $delivery->isNew();
                },
                static fn (bool $pushed): string => $pushed ? 'placée sur main' : 'déjà sur main (rien de nouveau depuis la dernière livraison)',
            );

            return $this->apply($source, $target, $remote, $relay, $delivery, $simulation, $applyDeletions, $restoreMissing, $message);
        } finally {
            $this->delivery->dropPreview($relay);
        }
    }

    /**
     * Étapes 2 à 4 : prépare B et le relais, applique le garde-fou, écarte ce que la prod garde, construit et dépose la livraison.
     *
     * @return Delivery|null Null si la livraison a été refusée, l'historique de B ne contenant pas la précédente.
     *
     * @throws DeploymentException
     */
    private function deliver(string $source, string $target, string $relay, string $remote, ?string $message, bool $dryRun): ?Delivery
    {
        $this->io->step(
            'Dépôt du dossier décompressé:',
            fn (): bool => $this->delivery->prepareSource($source),
            static fn (bool $created): string => $created ? 'créé (archive sans .git)' : 'présent',
        );
        $this->io->step(
            'Relais:',
            fn (): array => ['created' => $this->delivery->prepareRelay($relay), 'restored' => $this->merger->restoreRelay($target, $relay)],
            static fn (array $relay): string => ($relay['created'] ? 'créé (dépôt bare, branche main)' : 'présent')
                . (null === $relay['restored'] ? '' : ' — il n’avait plus de livraison, la dernière a été reprise de la prod (' . substr($relay['restored'], 0, 7) . ')'),
        );
        $tip = $this->io->step(
            'Dernière livraison:',
            fn (): ?string => $this->delivery->fetchRelayTip($source, $remote, $relay),
            fn (?string $tip): string => null === $tip ? 'aucune — premier envoi sur ce relais' : OutputFormatter::escape($this->describe($tip, $source)),
        );

        $check = $this->io->step(
            'Garde-fou Source-HEAD:',
            fn (): SourceCheck => $this->delivery->checkSource($source, $tip),
            static fn (SourceCheck $check): string => match ($check) {
                SourceCheck::Verified      => "l'archive contient bien la dernière livraison",
                SourceCheck::FirstDelivery => 'rien à vérifier (première livraison)',
                SourceCheck::NoTrailer     => 'rien à vérifier : projet livré sans historique git',
                SourceCheck::NoHistory     => 'vérification impossible',
                SourceCheck::Unknown       => 'cet historique git ne connaît pas la dernière livraison',
                SourceCheck::Diverged      => 'cet historique git connaît la dernière livraison, mais ne la contient pas',
            },
        );
        if (SourceCheck::Unknown === $check) {
            $this->io->warning(
                "L'historique git de ce dossier ne contient pas le commit de la dernière livraison. Deux explications possibles :\n"
                . " - le .git du projet a été recréé : vous pouvez livrer ;\n"
                . " - l'archive vient d'un poste qui n'a pas récupéré la dernière livraison : livrer annulerait ses changements.\n"
                . 'Dans le doute, répondez non et comparez avec « mergit:merge --dry-run ».',
            );
        }
        if (SourceCheck::Diverged === $check && null !== $tip) {
            $this->io->warning(
                'Ce dossier connaît le commit de dév de la dernière livraison (' . substr((string) $this->delivery->sourceHead($tip, $source), 0, 7)
                . "), sans l'avoir dans son historique.\nDeux explications possibles :\n"
                . " - ce commit a été réécrit (squash d'une pull request, rebase, amend) : son contenu est sans doute là ;\n"
                . " - l'archive vient d'une branche ou d'un poste qui ne l'a pas fusionné : livrer annulerait ses changements.\n"
                . 'Dans le doute, répondez non et comparez avec « mergit:merge --dry-run ».',
            );
        }
        if (\in_array($check, [SourceCheck::Unknown, SourceCheck::Diverged], true) && !$dryRun && !$this->io->confirm('Livrer quand même ?')) {
            return null;
        }
        if (SourceCheck::NoHistory === $check) {
            $this->io->warning(
                "Ce dossier n'a pas d'historique git (archive sans .git ?) : impossible de vérifier qu'il contient la\n"
                . 'dernière livraison. Relisez attentivement les suppressions et modifications ci-dessous.',
            );
        }

        ['tree' => $tree, 'gap' => $gap] = $this->io->step(
            '.gitignore de la prod:',
            function () use ($source, $target): array {
                $tree = $this->delivery->inventory($source);

                return ['tree' => $tree, 'gap' => $this->prodIgnore->review($target, $source, $tree)];
            },
            static fn (array $review): string => $review['gap']->summary(),
        );
        $replace = $this->mayReplace($gap, $dryRun);
        $without = [...$gap->kept, ...($replace ? [] : $gap->files())];

        return $this->io->step(
            'Commit de livraison:',
            function () use ($source, $remote, $tip, $message, $tree, $without, $replace, $gap): Delivery {
                $delivery = $this->delivery->build($source, $tip, $message, $tree, $without, $replace ? [] : $gap->lines());
                $this->delivery->publishPreview($source, $remote, $delivery);

                return $delivery;
            },
            static fn (Delivery $delivery): string => ($delivery->isNew()
                ? "{$delivery->shortSha()} construit à côté du dossier (HEAD et index inchangés)"
                : 'aucun changement depuis la dernière livraison')
                . ', déposé sur ' . DeliveryBuilder::PREVIEW_REF,
        );
    }

    /**
     * Montre ce que la prod protège et que la livraison n'écarte plus, et demande s'il faut remplacer ces fichiers.
     *
     * Une ligne retirée du .gitignore sans qu'aucun fichier soit en danger est seulement signalée.
     *
     * @return bool True si la livraison doit remplacer les fichiers en danger.
     */
    private function mayReplace(IgnoreGap $gap, bool $dryRun): bool
    {
        if ([] !== $gap->kept) {
            $this->io->writeln('Fichiers que la prod garde depuis un « non » précédent (.mergit/gitignore) :');
            $this->io->shortListing(array_map(OutputFormatter::escape(...), $gap->kept));
        }
        if ([] !== $gap->missing) {
            $this->io->writeln('Lignes du .gitignore de la prod absentes de la livraison :');
            $this->io->shortListing(array_map(OutputFormatter::escape(...), $gap->missing));
        }
        if ([] === $gap->endangered) {
            return false;
        }

        $this->io->writeln('<comment>La livraison remplacerait ces fichiers, sans retour arrière possible :</comment>');
        $this->io->shortListing(array_map(OutputFormatter::escape(...), $gap->files()));
        if ($dryRun) {
            $this->io->note('« mergit:merge » demandera s’il faut les remplacer. Cette simulation les laisse hors de la livraison.');

            return false;
        }
        $replace = $this->io->confirm('Est-ce volontaire ? Les remplacer ?');
        if (!$replace) {
            $this->io->ok('la prod garde les siens : ils restent hors de la livraison');
        }

        return $replace;
    }

    /**
     * Étapes 7 à 9 côté prod : la prépare selon son état, fusionne, boucle ou renvoie vers l'audit, puis
     * propose dépendances, cache et assets.
     *
     * @throws DeploymentException
     */
    private function apply(
        string $source,
        string $target,
        string $remote,
        string $relay,
        Delivery $delivery,
        Simulation $simulation,
        bool $applyDeletions,
        bool $restoreMissing,
        ?string $message,
    ): int {
        if ($simulation->prodState->isNew()) {
            $this->io->step(
                'Installation de la prod:',
                fn (): int => $this->merger->install($target, $remote, $relay),
                static fn (int $files): string => "clone du relais, {$files} fichier(s) déposé(s)",
            );

            return $this->finish($target, $source, null, "Nouvelle prod installée à partir du relais :\n{$target}");
        }

        if ([] !== $delivery->keptLines) {
            $this->prodIgnore->keep($target, $delivery->sha, $delivery->keptLines);
        }
        if (ProdState::WithoutHistory === $simulation->prodState) {
            $this->io->step(
                'Commit de référence:',
                fn (): string => $this->merger->recordBaseline($target, $remote, $relay),
                static fn (string $sha): string => '« Baseline prod » ' . substr($sha, 0, 7) . ' — l’existant est photographié, rien n’est écrasé',
            );
        } else {
            $this->recordServerChanges($target);
        }

        if ($restoreMissing) {
            $this->restore($target, $delivery, $simulation);
        }

        // Historique repris de la livraison même que l'on déploie : la prod la contient déjà, git n'aurait rien à fusionner.
        if ($this->merger->contains($target, $delivery->sha)) {
            return $this->finish($target, $source, null, "Historique de la prod rétabli, aucune autre modification :\n{$target}", codeChanged: $restoreMissing);
        }

        $this->io->step(
            'Fusion:',
            function () use ($target, $remote, $delivery, $simulation, $message): bool {
                $text = ProdMerger::deploymentMessage($message, $delivery->sha, $delivery->sourceHead);
                $this->merger->merge($target, $remote, $delivery->sha, $simulation->unrelated, $text);

                return true;
            },
            static fn (): string => 'livraison fusionnée, commit en attente',
        );

        if (!$applyDeletions) {
            $this->io->step(
                'Suppressions refusées:',
                fn (): array => $this->merger->keepDeletedFiles($target),
                static fn (array $kept): string => \count($kept) . ' fichier(s) conservé(s) en prod',
            );
        }

        $conflicts = $this->inspector->inspect($target);
        if (!$conflicts->isSettled()) {
            // L'audit lancé depuis la prod ne sait pas où est ce dossier : il trouvera les dépendances dans .mergit/deps.
            $this->io->step(
                'Dépendances de la livraison, pour l’audit:',
                fn (): array => $this->dependencies->stage($target, $delivery->sha, $source),
                static fn (array $staged): string => [] === $staged
                    ? 'rien à préparer'
                    : implode(', ', $staged) . ' archivé(s) dans ' . DependencyStore::STORE_DIR . ' — rien de remplacé en prod',
            );

            $this->io->warning("La fusion attend des arbitrages : {$conflicts->pendingCount()} fichier(s) en conflit.");
            $this->io->shortListing($this->io->conflictLines($conflicts, clickable: true));
            $this->io->writeln('Arbitrez les marqueurs dans les fichiers ci-dessus, puis lancez, depuis la prod ou depuis ce dossier :');
            $this->io->commands(['php bin/console mergit:audit' => '']);
            $this->io->writeln([
                'Si « php bin/console » ne démarre plus dans la prod (marqueur dans un fichier chargé au démarrage,',
                'comme src/Kernel.php), lancez-le depuis ce dossier.',
                "L'audit liste ce qui reste, pose les questions pour les suppressions, les renommages et les binaires, puis",
                'boucle la fusion quand tout est arbitré ; il proposera ensuite les dépendances, le cache, les assets et',
                'les commandes post_deploy.',
                'Pour tout abandonner : <comment>php bin/console mergit:merge --abort</comment>',
            ]);
            $this->io->newLine();

            return Command::SUCCESS;
        }

        $this->io->step(
            'Commit de déploiement:',
            fn (): string => $this->merger->finalize($target),
            fn (string $sha): string => OutputFormatter::escape($this->describe($sha, $target)),
        );

        return $this->finish($target, $source, 'HEAD^1', "Livraison terminée :\n{$target}");
    }

    /** @throws DeploymentException */
    private function recordServerChanges(string $target): void
    {
        $this->io->step(
            'Modifications faites sur le serveur:',
            fn (): ?string => $this->merger->recordLocalChanges($target),
            static fn (?string $sha): string => null === $sha ? 'aucune' : 'commitées (« Delta prod » ' . substr($sha, 0, 7) . ')',
        );
    }

    /** @throws DeploymentException */
    private function restore(string $target, Delivery $delivery, Simulation $simulation): void
    {
        $this->io->step(
            'Fichiers absents:',
            fn (): string => $this->merger->restoreFiles($target, $delivery->sha, $simulation->missing),
            static fn (string $sha): string => \count($simulation->missing) . ' fichier(s) remis en place (' . substr($sha, 0, 7) . ')',
        );
    }

    /**
     * Étape 9 : dépendances, puis cache, assets et commandes post_deploy, chacun après confirmation.
     *
     * @param string|null $before Code d'avant le déploiement ; null pour une nouvelle prod ou un simple rattrapage.
     * @param string $success Message de réussite, affiché une fois toutes ces étapes passées.
     * @param bool $codeChanged False quand le code était déjà à jour : cache et assets ne sont proposés que si une
     *                          dépendance vient d'être copiée.
     *
     * @throws DeploymentException
     */
    private function finish(string $target, string $source, ?string $before, string $success, bool $codeChanged = true): int
    {
        $copied = $this->offerDependencies($this->dependencies, $target, $source, $before);
        $failed = $codeChanged || $copied ? $this->offerAssetsAndCache($this->console, $target, $before, $this->settings->postDeploy) : [];

        return $this->conclude($this->console, $target, $success, $failed);
    }

    /**
     * « --abort » : abandonne la fusion restée en conflit dans la prod, après confirmation.
     *
     * Se lance depuis B (cible : MERGIT_TARGET_DIR) comme depuis la prod (sans MERGIT_TARGET_DIR).
     *
     * @throws DeploymentException
     */
    private function abort(): int
    {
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
        if (!$this->merger->mergeInProgress($target)) {
            $this->io->success('Aucune fusion en cours dans la prod : rien à abandonner.');

            return Command::SUCCESS;
        }

        $conflicts = $this->inspector->inspect($target);
        $files     = [
            ...$this->io->conflictLines($conflicts, clickable: true),
            ...array_map(static fn (string $path): string => OutputFormatter::escape($path) . ' — arbitré à la main, pas encore commité', $conflicts->resolved),
        ];
        if ([] !== $files) {
            $this->io->stepTitle("Fichiers de la fusion, qui reviendront à leur état d'avant:");
            $this->io->shortListing($files);
        }
        $this->io->writeln("Les arbitrages déjà faits dans ces fichiers seront perdus. Le commit « Delta prod » éventuel est conservé.\n");

        if (!$this->io->confirm('Abandonner la fusion en cours ?')) {
            $this->io->note("Rien n'a été abandonné : la fusion attend toujours ses arbitrages (php bin/console mergit:audit).");

            return Command::SUCCESS;
        }

        $this->io->step(
            'Abandon:',
            function () use ($target): bool {
                $this->merger->abort($target);

                return true;
            },
            static fn (): string => 'fusion abandonnée',
        );
        $this->io->success("La prod est revenue à son état d'avant la fusion.");
        $this->io->writeln('La livraison reste sur le relais : relancer <comment>php bin/console mergit:merge</comment> la proposera de nouveau.');
        $this->io->newLine();

        return Command::SUCCESS;
    }

    /** Détaille ce que la fusion changerait en prod, à commencer par la nature de la prod. */
    private function report(Simulation $simulation, string $target): void
    {
        $this->io->newLine();
        $this->io->stepTitle('Prod ciblée:');
        $this->io->detail($this->describeProd($simulation, $target));
        $this->io->newLine();

        if ($simulation->repositoryCreated) {
            $this->io->note("La prod n'avait pas de dépôt git : il vient d'être créé et relié au relais, sans aucun commit. Aucun fichier n'a été touché.");
        }
        if ($simulation->unrelated && !$simulation->isNoop()) {
            $this->io->note(
                "Premier déploiement sur cette prod, ou .git supprimé : aucun historique commun avec le relais.\n"
                . 'Chaque fichier présent des deux côtés avec un contenu différent sera en conflit, à arbitrer un par un.',
            );
        }
        if ($simulation->localChanges) {
            $this->io->note(
                "Des modifications non commitées de la prod sont prises en compte : à la fusion, elles seront\n"
                . 'd’abord commitées (« Delta prod »).',
            );
        }

        if (null !== $simulation->startingPoint) {
            $this->io->note(
                "Le .git de la prod a disparu, mais sa dernière livraison est connue : {$this->describe($simulation->startingPoint, $target)}.\n"
                . 'L’historique en repart : ce qui a été modifié sur le serveur est reconnu comme d’habitude.',
            );
        }
        if ([] !== $simulation->missing) {
            $this->io->section('Absents de la prod');
            $this->io->shortListing(array_map(OutputFormatter::escape(...), $simulation->missing));
            $this->io->warning(
                "Ces fichiers font partie de la livraison, mais ont été effacés sur le serveur. La fusion ne les remettra pas d'elle-même :\n"
                . 'une question le proposera. Répondez non s’ils ont été retirés volontairement.',
            );
        }
        if ([] !== $simulation->kept) {
            $this->io->section('Modifiés sur le serveur, gardés tels quels');
            $this->io->shortListing(array_map(OutputFormatter::escape(...), $simulation->kept));
        }
        if ($simulation->isNoop()) {
            return;
        }

        $conflicts = $simulation->conflicts;
        $this->io->stepTitle('Ce que la fusion changerait en prod:');
        $this->io->map([
            'fichiers ajoutés   ' => (string) \count($simulation->added),
            'fichiers modifiés  ' => (string) \count($simulation->modified),
            'fichiers renommés  ' => (string) \count($simulation->renamed),
            'fichiers supprimés ' => (string) \count($simulation->deleted),
            'fichiers en conflit' => (string) $conflicts->pendingCount(),
        ]);

        $renamed = [];
        foreach ($simulation->renamed as ['from' => $from, 'to' => $to]) {
            $renamed[] = "{$from} → {$to}";
        }

        $sections = ['Ajouts' => $simulation->added, 'Modifications' => $simulation->modified, 'Renommages' => $renamed];
        foreach ($sections as $title => $paths) {
            if ([] !== $paths) {
                $this->io->section($title);
                $this->io->shortListing(array_map(OutputFormatter::escape(...), $paths));
            }
        }

        if ([] !== $simulation->deleted) {
            $this->io->section('Suppressions');
            $this->io->shortListing(array_map(OutputFormatter::escape(...), $simulation->deleted));
            $this->io->warning(
                "Ces fichiers ne sont plus dans le dossier décompressé : la fusion les supprimera de la prod si vous le\n"
                . "confirmez. Vérifiez qu'ils ont bien été retirés du projet, et non oubliés par une archive incomplète.",
            );
        }

        if (0 !== $conflicts->pendingCount()) {
            $this->io->section('Conflits prévus');
            $this->io->shortListing($this->io->conflictLines($conflicts, clickable: false));
            $this->io->writeln(
                "Les marqueurs n'apparaissent que là où dév <comment>et</comment> prod ont modifié la même zone ; un fichier modifié\n"
                . 'seulement en dév est appliqué directement. La relecture complète, c’est ce rapport : avant la fusion.',
            );
            $this->io->newLine();
        }
    }

    /** @return string Nature de la prod, nouvelle ou en service : une faute de chemin ne doit pas passer inaperçue. */
    private function describeProd(Simulation $simulation, string $target): string
    {
        return match ($simulation->prodState) {
            ProdState::Absent => "<comment>nouvelle prod</comment> — le dossier n'existe pas : il sera créé, puis rempli par clone du relais.\n"
                . 'Vérifiez le chemin : une faute de frappe créerait une prod que le serveur web ne sert pas.',
            ProdState::Empty => '<comment>nouvelle prod</comment> — dossier vide, rempli par clone du relais.',
            ProdState::WithoutHistory => "<comment>prod en service</comment>, sans historique git — {$simulation->prodFiles} fichier(s), photographiés"
                . ' (« Baseline prod ») avant la fusion.',
            ProdState::Versioned => "<comment>prod en service</comment> — {$simulation->prodFiles} fichier(s) suivis"
                . (null === $simulation->prodHead ? '' : ', dernier commit ' . $this->lastCommit($simulation->prodHead, $target)),
        };
    }

    /** @return string « « Déploiement 2026-12-01 10:00 — correctif » du 01/12/2026 à 10:02 » */
    private function lastCommit(string $commit, string $repoDir): string
    {
        // Date mise en forme ici plutôt que par git : sous Windows, mieux vaut ne lui passer aucun accent.
        $fields = explode("\0", trim($this->runner->run(['show', '--no-patch', '--format=%ct%x00%s', $commit], $repoDir)->getOutput()), 2);

        return '« ' . OutputFormatter::escape($fields[1] ?? '') . ' » du ' . date('d/m/Y à H:i', (int) $fields[0]);
    }

    /**
     * @return string « abc1234 Livraison 2026-11-30 16:20 — message », brut : à échapper pour writeln(), pas pour note() ou
     *                warning(), qui échappent eux-mêmes (deux fois, un « < » s'afficherait « \< »).
     */
    private function describe(string $commit, string $repoDir): string
    {
        return trim($this->runner->run(['log', '-1', '--format=%h %s', $commit], $repoDir)->getOutput());
    }
}
