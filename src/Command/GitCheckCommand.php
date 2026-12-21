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
use Clchevrin\ProdMergit\Model\Dependency;
use Clchevrin\ProdMergit\Model\SourceCheck;
use Clchevrin\ProdMergit\Service\DeliveryBuilder;
use Clchevrin\ProdMergit\Service\DependencyStore;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use Clchevrin\ProdMergit\Service\InstalledPackages;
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
 * Passe en revue la configuration et l'état du déploiement, sans rien appliquer.
 *
 * Depuis un projet à livrer (dossier décompressé, ou poste de dév), elle contrôle .gitignore, relais,
 * historique et garde-fou Source-HEAD, puis la prod de MERGIT_TARGET_DIR ; sans cette variable, c'est
 * un point bloquant. Depuis une prod déployée par mergit (sans MERGIT_TARGET_DIR), elle ne regarde que
 * la prod : nature, fusion en suspens, modifications non commitées, dépendances, bin/console.
 *
 * Rien n'est écrit : ni fetch, ni init, ni remote. Elle sort en échec s'il reste un point bloquant,
 * pour rester utilisable dans un script ; les points d'attention, eux, n'empêchent pas de déployer.
 */
#[AsCommand(
    name: 'mergit:check',
    description: "Contrôle la configuration et l'état du déploiement (relais, archive, prod, dépendances), sans rien appliquer.",
)]
final class GitCheckCommand extends AbstractGitCommand
{
    /** @var list<string> Points bloquants relevés au fil des contrôles. */
    private array $problems = [];

    /**
     * @param GitRunner $runner Exécution de git.
     * @param MergitContext $context Emplacements du déploiement.
     * @param DeliveryBuilder $delivery Garde-fou Source-HEAD.
     * @param ProdMerger $merger Fusion en suspens.
     * @param DependencyStore $dependencies Dossiers de dépendances de la prod.
     * @param ProdConsole $console bin/console de la prod.
     * @param IgnoreChecker $ignore Lecture du .gitignore du projet (dépendances, exclusions).
     * @param MergitSettings $settings Réglages du projet (exclusions de mergit:pack).
     */
    public function __construct(
        private readonly GitRunner $runner,
        private readonly MergitContext $context,
        private readonly DeliveryBuilder $delivery,
        private readonly ProdMerger $merger,
        private readonly DependencyStore $dependencies,
        private readonly ProdConsole $console,
        private readonly IgnoreChecker $ignore,
        private readonly MergitSettings $settings = new MergitSettings(),
    ) {
        parent::__construct($context->projectDir());
    }

    /** @return int {@see Command::SUCCESS} si rien ne bloque le déploiement, sinon {@see Command::FAILURE}. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->initIo($input, $output);
        $this->runner->useOutput($output);
        $this->io->title('Contrôle du déploiement');
        $this->problems = [];

        $this->io->stepTitle('Outils:');
        if (!$this->checkGit($this->runner, relay: true)) {
            return Command::FAILURE;
        }
        $this->io->ok('PHP ' . \PHP_VERSION . ' (' . \PHP_BINARY . ')');
        if (class_exists(\ZipArchive::class)) {
            $this->io->ok('extension zip');
        } else {
            $this->fail('extension PHP zip absente : les dépendances ne peuvent pas être archivées (activez « extension=zip » dans le php.ini).');
        }

        // Sans MERGIT_TARGET_DIR, seule une prod déployée par mergit est « la prod elle-même » ; tout autre dossier
        // (poste de dév, dossier décompressé non configuré) est un projet à livrer, à qui il manque la prod.
        $toProd   = !$this->context->targetIsProject();
        $fromProd = !$toProd && $this->merger->isProd($this->context->projectDir());
        $target   = $this->context->targetDir();
        $this->checkEnvironment($fromProd, $toProd);

        if (!$fromProd) {
            $this->attempt(fn () => $this->checkSource());
        }
        if ($fromProd || $toProd) {
            $this->attempt(fn () => $this->checkProd($target, $fromProd ? null : $this->context->projectDir()));
        }

        if ([] !== $this->problems) {
            $this->io->newLine();
            $this->io->warning(\count($this->problems) . ' point(s) bloquant(s) avant de déployer :');
            $this->io->listing($this->problems);

            return Command::FAILURE;
        }

        $this->io->success('Rien ne bloque le déploiement.');

        return Command::SUCCESS;
    }

    /**
     * Lance une série de contrôles ; ce qui l'arrête devient un point bloquant, et la série suivante a lieu quand même.
     *
     * @param \Closure(): void $checks
     */
    private function attempt(\Closure $checks): void
    {
        try {
            $checks();
        } catch (DeploymentException $e) {
            $this->fail($e->getMessage());
        }
    }

    /**
     * Dossier de lancement et chemins du serveur, tels que lus dans le .env.local : une variable absente d'un projet à livrer bloque.
     *
     * Sont contrôlées ici leur présence, et leur séparation ; ce qu'ils désignent l'est dans les sections « Relais » et « Prod ».
     */
    private function checkEnvironment(bool $fromProd, bool $toProd): void
    {
        $relay = $this->context->relayDir();

        $this->io->stepTitle('Environnement:');
        $this->io->ok('lancé depuis ' . $this->context->projectDir() . ($fromProd ? ' (la prod elle-même)' : ' (projet à livrer)'));
        if (null !== $relay) {
            $this->io->ok("MERGIT_RELAY_DIR : {$relay}");
        } elseif (!$fromProd) {
            $this->fail('MERGIT_RELAY_DIR est absente : renseignez dans le .env.local de ce dossier le chemin du relais (dépôt bare).');
        }
        if ($toProd) {
            $this->io->ok('MERGIT_TARGET_DIR : ' . $this->context->targetDir());
        } elseif (!$fromProd) {
            $this->fail(
                "MERGIT_TARGET_DIR est absente : renseignez le chemin de la prod dans le .env.local du dossier décompressé.\n"
                . 'Sur le poste de dév, c’est attendu : seul mergit:pack s’y lance, les chemins se renseignent sur le serveur.',
            );
        }
        $overlap = MergitContext::overlap(['relais' => $relay, 'prod' => $toProd ? $this->context->targetDir() : null, 'dossier décompressé' => $fromProd ? null : $this->context->projectDir()]);
        if (null !== $overlap) {
            $this->fail($overlap);
        }
    }

    /**
     * Projet à livrer (dossier décompressé, ou poste de dév) : .gitignore, relais, historique, garde-fou Source-HEAD.
     *
     * @throws DeploymentException
     */
    private function checkSource(): void
    {
        $source = $this->context->projectDir();
        $relay  = $this->context->relayDir();

        $this->io->stepTitle('Projet:');
        $unignored = $this->ignore->unignoredDependencies($source);
        if ([] === $unignored) {
            $this->io->ok('.gitignore : les dépendances du projet sont ignorées');
        } else {
            $this->fail(IgnoreChecker::explain($unignored));
        }
        $delivered = $this->ignore->deliveredExclusions($source, $this->settings->exclude);
        if ([] !== $delivered) {
            $this->fail(IgnoreChecker::explainExclusions($delivered));
        } elseif ([] !== $this->settings->exclude) {
            $this->io->ok('exclusions de mergit:pack : toutes ignorées par le .gitignore');
        }
        $installed = InstalledPackages::review($source);
        $faulty    = InstalledPackages::faulty($installed);
        if ([] !== $faulty) {
            $this->fail(InstalledPackages::explain($faulty) . "\nSur le poste de dév, lancez " . InstalledPackages::commands($faulty) . ", puis refaites l'archive (mergit:pack).");
        } elseif (InstalledPackages::anyVerified($installed)) {
            $this->io->ok('dépendances : ' . InstalledPackages::summary($installed));
        }

        // Variable absente : déjà signalée dans « Environnement ».
        if (null === $relay) {
            return;
        }

        $this->io->stepTitle('Relais:');
        $tip    = null;
        $damage = $this->delivery->relayDamage($relay);
        if (null !== $damage) {
            $this->fail($damage);

            return;
        }
        if (!is_dir($relay) || [] === array_diff(scandir($relay) ?: [], ['.', '..'])) {
            $this->io->ok('absent ou vide : il sera créé au premier « mergit:merge »');
        } elseif ("true\n." !== trim(str_replace("\r", '', $this->runner->run(['rev-parse', '--is-bare-repository', '--git-dir'], $relay)->getOutput()))) {
            $this->fail("MERGIT_RELAY_DIR désigne un dossier qui n'est pas un relais (dépôt git bare) : {$relay}");

            return;
        } else {
            $main = $this->runner->run(['rev-parse', '--verify', '--quiet', 'refs/heads/main'], $relay);
            $tip  = $main->isSuccessful() ? trim($main->getOutput()) : null;
            $this->io->ok(null === $tip ? 'présent, aucune livraison encore' : 'dernière livraison ' . $this->describe($tip, $relay));
        }

        $this->io->stepTitle('Historique:');
        $damage = file_exists("{$source}/.git") ? $this->runner->damage($source) : null;
        if (null !== $damage) {
            $this->fail("le .git de ce dossier est abîmé ({$damage}) : supprimez-le, « mergit:merge » en recréera un");

            return;
        }
        $head = $this->runner->run(['rev-parse', '--verify', '--quiet', 'HEAD'], $source);
        if (!file_exists("{$source}/.git") || !$head->isSuccessful()) {
            // Projet sans git : « mergit:merge » crée le dépôt ; seul un projet qui en avait un perd le garde-fou.
            $check = null === $tip ? SourceCheck::FirstDelivery : $this->delivery->checkSource($source, $tip, $relay);
            if (SourceCheck::NoHistory === $check) {
                $this->io->warn("pas d'historique git, alors que la dernière livraison en avait : le garde-fou Source-HEAD ne pourra pas vérifier l'archive");
            } else {
                $this->io->ok('projet sans historique git : « mergit:merge » créera le dépôt ; garde-fou Source-HEAD sans objet');
            }

            return;
        }
        $this->io->ok('historique présent, HEAD ' . $this->describe(trim($head->getOutput()), $source));

        $check = $this->delivery->checkSource($source, $tip, $relay);
        if (SourceCheck::Unknown === $check) {
            $this->io->warn("garde-fou Source-HEAD : cet historique git ne connaît pas la dernière livraison (.git recréé, ou poste en retard), « mergit:merge » posera la question");

            return;
        }
        if (SourceCheck::Diverged === $check) {
            $this->io->warn(
                'garde-fou Source-HEAD : cet historique git connaît la dernière livraison sans la contenir (squash, rebase, amend, ou livraison'
                . ' récupérée sans être fusionnée), « mergit:merge » posera la question',
            );

            return;
        }
        $this->io->ok(match ($check) {
            SourceCheck::Verified      => "garde-fou Source-HEAD : l'archive contient la dernière livraison",
            SourceCheck::FirstDelivery => 'garde-fou Source-HEAD : rien à vérifier (première livraison)',
            SourceCheck::NoTrailer     => 'garde-fou Source-HEAD : rien à vérifier, projet livré sans historique git',
            SourceCheck::NoHistory     => 'garde-fou Source-HEAD : vérification impossible',
        });
    }

    /**
     * Prod : nature, fusion en suspens, modifications, remote, dépendances, bin/console.
     *
     * @param string|null $source Dossier décompressé, d'où les dépendances seraient copiées ; null depuis la prod.
     *
     * @throws DeploymentException
     */
    private function checkProd(string $prod, ?string $source): void
    {
        $this->io->stepTitle('Prod:');
        if (!is_dir($prod)) {
            $this->io->warn("nouvelle prod : le dossier n'existe pas, « mergit:merge » le créera après confirmation. Vérifiez le chemin.");

            return;
        }
        if ([] === array_diff(scandir($prod) ?: [], ['.', '..'])) {
            $this->io->ok('nouvelle prod : dossier vide, rempli par clone au premier « mergit:merge »');

            return;
        }
        $damage = $this->merger->damage($prod);
        if (null !== $damage) {
            $this->fail($damage);

            return;
        }
        $head = $this->runner->run(['rev-parse', '--verify', '--quiet', 'HEAD'], $prod);
        if (!file_exists("{$prod}/.git") || !$head->isSuccessful()) {
            $this->io->ok('prod en service sans historique git : son état sera photographié (« Baseline prod ») au premier « mergit:merge »');

            return;
        }

        $this->io->ok('prod en service, dernier commit ' . $this->describe(trim($head->getOutput()), $prod));
        if (file_exists("{$prod}/.git/index.lock")) {
            $this->fail("une commande git interrompue a laissé un verrou. Si aucune autre commande n'est en cours, supprimez :\n{$prod}/.git/index.lock");
        }
        if ($this->merger->mergeInProgress($prod)) {
            $this->fail('une fusion attend ses arbitrages dans la prod : bouclez-la (mergit:audit) ou abandonnez-la (mergit:merge --abort).');
        } elseif ($this->merger->hasLocalChanges($prod)) {
            $this->io->warn('modifications non commitées : elles seront commitées (« Delta prod ») au prochain « mergit:merge »');
        }

        $missing = $this->merger->missingFiles($prod);
        if ([] !== $missing) {
            $this->io->warn(\count($missing) . ' fichier(s) de la dernière livraison effacé(s) sur le serveur, « mergit:merge » proposera de les remettre :');
            $this->io->shortListing(array_map(OutputFormatter::escape(...), $missing));
        }

        $relay = $this->context->relayDir();
        $url   = $this->runner->run(['remote', 'get-url', $this->context->remoteName()], $prod);
        if (null !== $source && null !== $relay && $url->isSuccessful() && self::samePath(trim($url->getOutput()), $relay)) {
            $this->io->ok('remote « ' . $this->context->remoteName() . ' » aligné sur MERGIT_RELAY_DIR');
        } elseif (null !== $source && null !== $relay) {
            $this->io->warn('remote « ' . $this->context->remoteName() . ' » absent ou différent de MERGIT_RELAY_DIR : il sera réaligné au prochain « mergit:merge »');
        }

        $this->io->stepTitle('Dépendances:');
        $plans = $this->dependencies->plan($prod, 'HEAD', $source);
        if ([] === $plans) {
            $this->io->ok('aucun dossier de dépendances (' . Dependency::folders() . ')');
        }
        foreach ($plans as $plan) {
            $dir = $plan->dependency->value . '/';
            if (null === $plan->wanted) {
                $this->io->ok("{$dir} : {$plan->dependency->lockFile()} n'est pas versionné, rien à suivre");
            } elseif ($plan->isUpToDate()) {
                $this->io->ok("{$dir} : à jour");
            } elseif ($plan->isAvailable()) {
                $this->io->warn("{$dir} : pas à la version qu'attend le code, la copie sera proposée au prochain « mergit:merge »");
            } else {
                $this->io->warn("{$dir} : pas à la version qu'attend le code, et aucune copie disponible (ni dans le dossier décompressé, ni dans les archives)");
            }
        }
        $archives = glob("{$prod}/" . DependencyStore::STORE_DIR . '/*.zip') ?: [];
        if ([] !== $archives) {
            $size = array_sum(array_map(static fn (string $file): int => (int) filesize($file), $archives));
            $this->io->ok(\count($archives) . ' archive(s) dans ' . DependencyStore::STORE_DIR . ', ' . round($size / 1048576, 1) . ' Mo');
        }

        if ($this->console->isAvailable($prod)) {
            $this->io->ok('bin/console de la prod utilisable (asset-map:compile, cache:clear)');
        } else {
            $this->io->warn('bin/console ou vendor/ absent de la prod : asset-map:compile et cache:clear ne pourront pas y être lancés');
        }
    }

    /** Signale un point bloquant et le retient pour le récapitulatif. */
    private function fail(string $message): void
    {
        $this->io->failure($message);
        $this->problems[] = $message;
    }

    /** @return string « abc1234 « Livraison 2026-12-08 09:10 — correctif » du 08/12/2026 à 09:10 » */
    private function describe(string $commit, string $repoDir): string
    {
        // Date mise en forme ici plutôt que par git : sous Windows, mieux vaut ne lui passer aucun accent.
        $fields = explode("\0", trim($this->runner->run(['show', '--no-patch', '--format=%h%x00%ct%x00%s', $commit], $repoDir)->getOutput()), 3);

        return $fields[0] . ' « ' . OutputFormatter::escape($fields[2] ?? '') . ' » du ' . date('d/m/Y à H:i', (int) ($fields[1] ?? 0));
    }

    /** @return bool True si deux chemins désignent le même dossier (séparateurs, séparateur final, casse sous Windows). */
    private static function samePath(string $a, string $b): bool
    {
        $normalize = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/');

        return '\\' === \DIRECTORY_SEPARATOR ? 0 === strcasecmp($normalize($a), $normalize($b)) : $normalize($a) === $normalize($b);
    }
}
