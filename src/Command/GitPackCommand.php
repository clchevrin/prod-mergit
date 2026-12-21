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
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use Clchevrin\ProdMergit\Service\InstalledPackages;
use Clchevrin\ProdMergit\Service\LineEndings;
use Clchevrin\ProdMergit\Service\MergitSettings;
use Clchevrin\ProdMergit\Service\PathPackages;
use Clchevrin\ProdMergit\Service\UnsharedWork;
use FilesystemIterator;
use InvalidArgumentException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

/**
 * Déploiement « air-gapped » — fabrication de l'archive de transfert.
 */
#[AsCommand(
    name: 'mergit:pack',
    description: "Archive le projet entier dans un zip prêt à être transporté sur le serveur.",
)]
final class GitPackCommand extends AbstractGitCommand
{
    /**
     * Nombre de fichiers ajoutés entre deux écritures sur disque.
     *
     * ZipArchive garde un descripteur ouvert par fichier ajouté jusqu'à la fermeture
     * de l'archive : sur un projet contenant « node_modules/ », on dépasserait très
     * vite la limite du système. On ferme donc l'archive périodiquement pour libérer
     * les descripteurs, puis on la rouvre en ajout.
     */
    private const FLUSH_EVERY = 2000;

    /** Fin du nom de l'archive tant qu'elle n'est pas complète. */
    private const PARTIAL = '.partiel';

    /** Nombre maximum d'éléments écartés affichés avant troncature. */
    private const MAX_SKIPPED = 20;

    /** Nombre de dossiers les plus lourds listés quand l'archive dépasse la taille maximale. */
    private const HEAVIEST_SHOWN = 5;

    /** Nombre de changements non commités nommés avant troncature. */
    private const MAX_UNSHARED = 10;

    /**
     * @param string $projectDir Racine du projet à archiver.
     * @param GitRunner $runner Exécution de git, qui suit la verbosité de la commande (-v, -vv).
     * @param IgnoreChecker $ignore Lecture du .gitignore (dépendances, exclusions).
     * @param MergitSettings $settings Réglages du projet (taille maximale, exclusions).
     */
    public function __construct(
        #[Autowire('%kernel.project_dir%')] string $projectDir,
        private readonly GitRunner $runner,
        private readonly IgnoreChecker $ignore,
        private readonly MergitSettings $settings = new MergitSettings(),
    ) {
        parent::__construct($projectDir);
    }

    /** Déclare l'argument « destination » et les options « max-size », « exclude » et « no-config ». */
    protected function configure(): void
    {
        $this
            ->addArgument('destination', InputArgument::OPTIONAL, 'Dossier de sortie, ou chemin complet du .zip (par défaut : la racine du projet).')
            ->addOption('max-size', null, InputOption::VALUE_OPTIONAL, 'Taille maximale du zip (500M, 2G…), à la place de pack.max_size ; 0 : pas de limite ; sans valeur : celle du YAML.')
            ->addOption('exclude', null, InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY, 'Chemin à laisser hors du zip, en plus de pack.exclude (répétable) ; sans valeur : ignorée.')
            ->addOption('no-config', null, InputOption::VALUE_NONE, 'Ignore config/packages/prod_mergit.yaml : seules les options comptent.');
    }

    /**
     * Construit l'archive de transfert du projet.
     *
     * @param InputInterface $input Entrée console (argument « destination »).
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->initIo($input, $output);
        $this->runner->useOutput($output);
        $this->io->title('Archive de transfert du projet');

        if (!class_exists(ZipArchive::class)) {
            $this->io->error("L'extension PHP « zip » est requise pour créer l'archive. Activez « extension=zip » dans le php.ini, puis relancez.");

            return Command::FAILURE;
        }

        $root = rtrim(str_replace('\\', '/', $this->projectDir), '/');
        $rootName = basename($root);

        try {
            $settings = $this->resolveSettings($input);
        } catch (InvalidArgumentException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }
        $exclusions = [...$settings['config'], ...$settings['options']];

        $this->io->stepTitle('Réglages:');
        $this->io->map([
            'taille maximale' => null === $settings['maxSize'] ? 'aucune' : $this->humanSize($settings['maxSize']) . " ({$settings['sizeOrigin']})",
            'exclusions     ' => self::describeExclusions($settings['config'], $settings['options']),
            ...(true === $input->getOption('no-config') ? ['configuration  ' => 'config/packages/prod_mergit.yaml ignoré (--no-config)'] : []),
        ]);

        // Dépendances et exclusions doivent être ignorées par le .gitignore (-v : commandes git, -vv : chemin par chemin).
        try {
            $review = $this->io->step('Contrôle du .gitignore:', fn (): array => $this->reviewIgnore($root, $exclusions), self::describeReview(...));
        } catch (DeploymentException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($this->io->isVeryVerbose()) {
            foreach ([...$review['dependencies'], ...$review['exclusions']] as $status) {
                $this->io->detail("{$status['path']} : " . ($status['ignored'] ? '<info>ignoré</info>' : '<comment>non ignoré, donc livré</comment>'));
            }
        }
        $dependencies = [];
        foreach ($review['dependencies'] as $status) {
            if (!$status['ignored']) {
                $dependencies[] = Dependency::from(rtrim($status['path'], '/'));
            }
        }
        $delivered = array_values(array_map(
            static fn (array $status): string => $status['path'],
            array_filter($review['exclusions'], static fn (array $status): bool => !$status['ignored']),
        ));
        if ([] !== $dependencies) {
            $this->io->error(IgnoreChecker::explain($dependencies));

            return Command::FAILURE;
        }
        if ([] !== $delivered) {
            $this->io->error(IgnoreChecker::explainExclusions($delivered));

            return Command::FAILURE;
        }

        // Chaque dossier de dépendances doit contenir ce qu'attend son fichier de lock : la prod l'archivera sous cette version.
        $installed = $this->io->step('Dépendances installées:', static fn (): array => InstalledPackages::review($root), InstalledPackages::summary(...));
        $faulty    = InstalledPackages::faulty($installed);
        if ([] !== $faulty) {
            $this->io->error(InstalledPackages::explain($faulty) . "\nLancez " . InstalledPackages::commands($faulty) . ', puis relancez mergit:pack.');

            return Command::FAILURE;
        }

        // Règle de fin de ligne : proposée ici, d'où partent les commits ; écrite, elle doit être commitée avant l'archive.
        if ($this->offerLineEndings($root, $input)) {
            return Command::SUCCESS;
        }

        // --- Étape 1 : où écrire l'archive ? -------------------------------------
        $this->io->stepTitle('Destination:');
        $this->io->startProcess();
        $destination = $input->getArgument('destination');
        $archivePath = $this->resolveArchivePath(\is_string($destination) ? $destination : null, $root, $rootName);

        try {
            (new Filesystem())->mkdir(\dirname($archivePath));
        } catch (\Throwable $e) {
            $this->io->finishProcess('');
            $this->io->error("Impossible de créer le dossier de destination : " . $e->getMessage());

            return Command::FAILURE;
        }
        $this->io->finishProcess($archivePath);

        $previous = $this->previousArchives($archivePath, $rootName);
        if ([] !== $previous) {
            $this->io->stepTitle((1 === \count($previous) ? 'Archive précédente trouvée, remplacée' : \count($previous) . ' archives précédentes trouvées, remplacées') . ' dès que la nouvelle sera complète:');
            $this->io->shortListing(array_map(fn (string $file): string => basename($file) . " — {$this->humanSize((int) filesize($file))}, du " . date('d/m/Y à H:i', (int) filemtime($file)), $previous));
        }

        // --- Étape 2 : parcours du projet. ---------------------------------------
        $this->io->stepTitle('Inventaire du projet:');
        $this->io->startProcess();
        $scan = $this->scan($root, $rootName, $archivePath, $exclusions);
        $this->io->finishProcess(
            count($scan['files']) . ' fichier(s), ' . count($scan['dirs']) . ' dossier(s)',
        );

        if ([] === $scan['files'] && [] === $scan['dirs']) {
            $this->io->error("Le projet ne contient aucun fichier à archiver : {$root}");

            return Command::FAILURE;
        }

        // --- Étape 3 : construction de l'archive. --------------------------------
        $this->io->stepTitle('Compression:');
        $this->io->startProcess();

        // Sous un nom provisoire : tant que la nouvelle archive n'est pas complète et acceptée, la précédente reste en place.
        $partial = $archivePath . self::PARTIAL;
        $zip     = new ZipArchive();
        $code    = $zip->open($partial, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if (true !== $code) {
            $this->io->finishProcess('');
            $this->io->error("Impossible de créer l'archive « {$partial} » (code ZipArchive : {$code}).");

            return Command::FAILURE;
        }

        // Le dossier du projet est la racine de l'archive : tout est préfixé par lui.
        $zip->addEmptyDir($rootName);
        foreach ($scan['dirs'] as $relative) {
            $zip->addEmptyDir($rootName . '/' . $relative);
        }

        $added = 0;
        foreach ($scan['files'] as $relative) {
            if (!$zip->addFile($root . '/' . $relative, $rootName . '/' . $relative)) {
                $zip->close();
                @unlink($partial);
                $this->io->finishProcess('');
                $this->io->error("Échec de l'ajout de « {$relative} » à l'archive. Archive incomplète supprimée.");

                return Command::FAILURE;
            }

            // Écriture périodique : sans elle, les descripteurs de fichiers s'accumulent.
            if (0 === ++$added % self::FLUSH_EVERY) {
                if (!$zip->close() || true !== $zip->open($partial)) {
                    @unlink($partial);
                    $this->io->finishProcess('');
                    $this->io->error("Échec de l'écriture de l'archive après {$added} fichier(s). Archive incomplète supprimée.");

                    return Command::FAILURE;
                }
                $this->io->advanceProcess();
            }
        }

        if (!$zip->close()) {
            @unlink($partial);
            $this->io->finishProcess('');
            $this->io->error("Échec de la finalisation de l'archive. Archive incomplète supprimée.");

            return Command::FAILURE;
        }
        $this->io->finishProcess("{$added} fichier(s) compressé(s)");

        // --- Étape 4 : taille, mesurée sur le zip écrit (vendor/ se compresse beaucoup). --
        clearstatcache(true, $partial);
        $size = (int) filesize($partial);
        if (null !== $settings['maxSize'] && $size > $settings['maxSize']) {
            $heaviest = $this->heaviest($partial, $rootName);
            @unlink($partial);
            $this->io->error(
                "L'archive fait {$this->humanSize($size)}, au-delà de la limite de {$this->humanSize($settings['maxSize'])} ({$settings['sizeOrigin']}) :"
                . ' elle a été supprimée.' . ([] === $previous ? '' : " Aucune archive précédente n'a été touchée."),
            );
            $this->io->stepTitle('Le plus lourd, une fois compressé:');
            $this->io->listing($heaviest);
            $this->io->writeln([
                'Excluez ce qui n’a pas à partir (--exclude, ou pack.exclude dans config/packages/prod_mergit.yaml),',
                'ou levez la limite le temps d’un lancement : --max-size=0',
            ]);
            $this->io->newLine();

            return Command::FAILURE;
        }

        // --- Étape 5 : mise en place, à la suite de quoi les archives précédentes peuvent partir. --
        if (!@rename($partial, $archivePath)) {
            $this->io->error("L'archive est complète, mais n'a pas pu prendre son nom : {$archivePath}\nFermez ce qui l'utilise, ou prenez-la sous son nom provisoire : {$partial}");

            return Command::FAILURE;
        }
        $kept = array_values(array_filter($previous, static fn (string $file): bool => $file !== $archivePath && !@unlink($file)));
        if ([] !== $kept) {
            $this->io->note("À supprimer à la main, un autre programme l'utilise :\n" . implode("\n", $kept));
        }

        // --- Étape 6 : récapitulatif. --------------------------------------------
        $this->io->map([
            'archive        ' => $archivePath,
            'racine interne ' => $rootName . '/',
            'fichiers       ' => (string) $added,
            'taille         ' => $this->humanSize($size),
        ]);

        $this->reportSkipped($scan['excluded'], 'Exclus par la configuration ou les options');
        $this->reportSkipped($scan['links'], 'Liens symboliques ignorés (leur cible n’aurait pas de sens sur le serveur)');
        $this->reportSkipped(array_values(array_diff($scan['archives'], array_map(static fn (string $file): string => substr($file, \strlen($root) + 1), $previous))), 'Archives précédentes ignorées (elles auraient gonflé celle-ci)');
        $this->reportPathPackages($root, $scan['packages']);
        $this->reportUnsharedWork($root, $rootName, $archivePath);

        $this->io->success('Archive prête à être transportée sur le serveur.');

        $this->io->stepTitle('Étapes suivantes:');
        $this->io->numbered([
            'déposer « ' . basename($archivePath) . ' » sur le serveur et le décompresser',
            "dans le dossier « {$rootName} » décompressé, renseigner MERGIT_RELAY_DIR et MERGIT_TARGET_DIR\n"
            . 'dans son .env.local (<comment>php bin/console mergit:init</comment> pose les questions), puis :',
        ]);
        $this->io->commands([
            'php bin/console mergit:check'           => 'configuration, relais, prod, dépendances',
            'php bin/console mergit:merge --dry-run' => 'ce que la fusion changerait en prod',
            'php bin/console mergit:merge'           => 'livraison, fusion, dépendances, cache',
            'php bin/console mergit:audit'           => 'seulement en cas de conflit',
        ]);
        $this->io->newLine();

        return Command::SUCCESS;
    }

    /**
     * Détermine le chemin complet du fichier .zip à produire.
     *
     * Un argument se terminant par « .zip » est pris tel quel ; tout autre argument
     * est traité comme un dossier de sortie. Sans argument, l'archive est écrite à la
     * racine du projet.
     *
     * @param string|null $destination Valeur de l'argument « destination ».
     * @param string $root Racine du projet, séparateurs normalisés.
     * @param string $rootName Nom du dossier du projet.
     *
     * @return string Chemin absolu du fichier .zip.
     */
    private function resolveArchivePath(?string $destination, string $root, string $rootName): string
    {
        $fileName = $rootName . '-' . date('Ymd-His') . '.zip';

        if (null === $destination || '' === $destination) {
            return $root . '/' . $fileName;
        }

        $destination = rtrim(str_replace('\\', '/', $destination), '/');

        // Chemin relatif → relatif au projet, pas au répertoire courant du shell.
        if (!$this->isAbsolute($destination)) {
            $destination = $root . '/' . $destination;
        }

        return str_ends_with(strtolower($destination), '.zip')
            ? $destination
            : $destination . '/' . $fileName;
    }

    /**
     * Indique si un chemin est absolu, sous Windows comme sous Unix.
     *
     * @param string $path Chemin à tester, séparateurs déjà normalisés.
     */
    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || 1 === preg_match('#^[A-Za-z]:/#', $path);
    }

    /**
     * Parcourt le projet et classe ce qui sera archivé et ce qui sera écarté.
     *
     * @param string $root        Racine du projet, séparateurs normalisés.
     * @param string $rootName    Nom du dossier du projet, base du nom des archives.
     * @param string $archivePath Chemin de l'archive en cours de production.
     * @param list<string> $exclusions Chemins à laisser de côté, relatifs à la racine (casse ignorée, comme sous Windows).
     *
     * @return array{files: list<string>, dirs: list<string>, links: list<string>, archives: list<string>, excluded: list<string>, packages: list<string>}
     *         Chemins relatifs à la racine du projet ; « packages » : paquets de vendor/ qui n'y sont qu'un lien, leurs fichiers étant dans « files ».
     */
    private function scan(string $root, string $rootName, string $archivePath, array $exclusions = []): array
    {
        $files = $dirs = $links = $archives = $excluded = $packages = [];

        $archivePattern  = self::archivePattern($rootName);
        $currentArchive  = str_replace('\\', '/', $archivePath);
        $rootLength      = \strlen($root) + 1;
        $excludedPaths   = array_map(strtolower(...), $exclusions);

        $directory = new RecursiveDirectoryIterator(
            $root,
            FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS,
        );

        $filter = new RecursiveCallbackFilterIterator(
            $directory,
            function (SplFileInfo $file) use (&$links, &$archives, &$excluded, &$packages, $rootLength, $archivePattern, $currentArchive, $excludedPaths): bool {
                $path     = str_replace('\\', '/', $file->getPathname());
                $relative = substr($path, $rootLength);

                // Les liens feraient boucler le parcours (node_modules en est plein) ; d'un paquet lié, les fichiers sont ajoutés plus bas.
                if (PathPackages::isLink($path)) {
                    if (1 === preg_match('#^vendor/[^/]+/[^/]+$#', $relative) && PathPackages::isLinkedPackage($path)) {
                        $packages[] = $relative;
                    } else {
                        $links[] = $relative;
                    }

                    return false;
                }

                // Exclusions : un dossier exclu n'est pas parcouru.
                if (\in_array(strtolower($relative), $excludedPaths, true)) {
                    $excluded[] = $relative;

                    return false;
                }

                // Les archives des transferts précédents, où qu'elles soient dans le projet : l'une dans l'autre, elles doubleraient à chaque fois.
                if (\in_array($path, [$currentArchive, $currentArchive . self::PARTIAL], true) || 1 === preg_match($archivePattern, $file->getFilename())) {
                    $archives[] = $relative;

                    return false;
                }

                return true;
            },
        );

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::SELF_FIRST) as $file) {
            $relative = substr(str_replace('\\', '/', $file->getPathname()), $rootLength);
            if ('' === $relative) {
                continue;
            }

            if ($file->isDir()) {
                $dirs[] = $relative;
            } elseif ($file->isFile()) {
                $files[] = $relative;
            }
        }

        foreach ($packages as $package) {
            $content = PathPackages::content("{$root}/{$package}");
            $inside  = static fn (string $path): string => "{$package}/{$path}";
            $dirs    = [...$dirs, $package, ...array_map($inside, $content['dirs'])];
            $files   = [...$files, ...array_map($inside, $content['files'])];
        }

        return ['files' => $files, 'dirs' => $dirs, 'links' => $links, 'archives' => $archives, 'excluded' => $excluded, 'packages' => $packages];
    }

    /** @return string Motif du nom des archives de ce projet, « <projet>-<horodatage>.zip », restées inachevées comprises. */
    private static function archivePattern(string $rootName): string { return '/^' . preg_quote($rootName, '/') . '-\d{8}-\d{6}\.zip(?:' . preg_quote(self::PARTIAL, '/') . ')?$/i'; }

    /** @return list<string> Archives de ce projet déjà présentes là où va la nouvelle, ou qui portent son nom. */
    private function previousArchives(string $archivePath, string $rootName): array
    {
        $dir   = \dirname($archivePath);
        $names = array_filter(scandir($dir) ?: [], static fn (string $name): bool => basename($archivePath) === $name || 1 === preg_match(self::archivePattern($rootName), $name));

        return array_values(array_filter(array_map(static fn (string $name): string => "{$dir}/{$name}", $names), is_file(...)));
    }

    /**
     * Dit ce que sont devenus les paquets installés depuis un dossier de ce poste, et lesquels resteraient en prod dans leur ancienne version.
     *
     * @param list<string> $linked Paquets qui n'étaient qu'un lien dans vendor/.
     *
     * @throws DeploymentException
     */
    private function reportPathPackages(string $root, array $linked): void
    {
        if ([] !== $linked) {
            $this->io->map(['Paquets liés, leurs fichiers sont dans l’archive' => implode(', ', array_map(static fn (string $path): string => substr($path, \strlen('vendor/')), $linked))]);
        }

        $changes = PathPackages::changes($this->runner, $root);
        $changed = implode(' ', array_keys($changes, true, true));
        if ('' !== $changed) {
            $this->io->warning(
                "Paquets installés depuis un dossier de ce poste, et changés depuis : {$changed}\n"
                . "La prod ne remplace vendor/ que si composer.lock a changé : elle garderait leur ancienne version.\n"
                . "Commitez-les, lancez « composer update {$changed} », puis refaites l'archive.",
            );
        }
        $unknown = implode(' ', array_keys($changes, null, true));
        if ('' !== $unknown) {
            $this->io->note("Paquets installés depuis un dossier sans git : {$unknown}\nS'ils ont changé, composer.lock ne le dit pas, et la prod garderait leur ancienne version.");
        }
    }

    /**
     * Signale ce que le poste n'a pas encore partagé. L'archive est faite quand même : la règle est celle de l'équipe, la commande la rappelle.
     *
     * @param string $archivePath Archive qui vient d'être écrite : ni elle ni les archives précédentes ne comptent comme changements.
     */
    private function reportUnsharedWork(string $root, string $rootName, string $archivePath): void
    {
        $archive = str_replace('\\', '/', $archivePath);
        $pattern = self::archivePattern($rootName);
        $files   = UnsharedWork::uncommitted(
            $this->runner,
            $root,
            static fn (string $path): bool => 1 === preg_match($pattern, basename($path)) || "{$root}/{$path}" === $archive,
        );
        if (null !== $files && [] !== $files) {
            $shown = \array_slice($files, 0, self::MAX_UNSHARED);
            $this->io->warning(
                "Changements pas encore commités, que l'archive emporte quand même : " . implode(', ', $shown)
                . (\count($files) > \count($shown) ? ' … et ' . (\count($files) - \count($shown)) . ' autre(s)' : '') . ".\n"
                . "Ils iront en prod sans être dans le dépôt : la livraison suivante d'un collègue les annulerait.\n"
                . "Commitez-les et poussez-les, puis refaites l'archive.",
            );
        }

        $unpushed = UnsharedWork::unpushed($this->runner, $root);
        if (null !== $unpushed && 0 < $unpushed['count']) {
            $this->io->warning(
                "{$unpushed['count']} commit(s) pas encore poussé(s) sur {$unpushed['upstream']}, que l'archive emporte quand même.\n"
                . 'Un collègue qui livrera ensuite sans eux aura la question « Livrer quand même ? » : poussez-les.',
            );
        }
    }

    /**
     * Propose la règle de fin de ligne quand le dépôt n'en a pas : conseillée, pas obligatoire.
     *
     * Ici, sur le poste, et pas sur le serveur : c'est d'ici que partent les commits, et la règle doit être dans le dépôt pour les
     * protéger tous. Écrite dans le dossier décompressé, elle ne protégerait aucun poste, et la livraison suivante, faite d'un poste
     * qui ne l'a pas, proposerait de la supprimer de la prod.
     *
     * @return bool True si la règle vient d'être écrite : l'archive attend qu'elle soit commitée.
     *
     * @throws DeploymentException
     */
    private function offerLineEndings(string $root, InputInterface $input): bool
    {
        if (!file_exists("{$root}/.git") || LineEndings::hasRule($root)) {
            return false;
        }

        $exists = is_file("{$root}/" . LineEndings::FILE);
        $this->io->stepTitle('Fins de ligne:');
        $this->io->warn(($exists ? '.gitattributes ne règle pas les fins de ligne' : 'pas de .gitattributes')
            . " : selon le réglage d'un poste, un fichier peut apparaître modifié en entier, et la fusion en prod y voir un conflit.");
        if (!$input->isInteractive() || $this->io->isQuiet()) {
            $this->io->detail('Règle conseillée : lancez mergit:pack sans -n, il la proposera.');

            return false;
        }

        $this->io->detail($exists ? 'Règle à placer en tête de .gitattributes (vos lignes gardent le dernier mot) :' : 'Contenu du .gitattributes à créer :');
        $this->io->preview(LineEndings::RULES);
        $this->io->newLine();
        if (!$this->io->confirm(($exists ? 'Ajouter cette règle' : 'Créer ce .gitattributes') . ' ? Conseillé, pas obligatoire.', true)) {
            return false;
        }

        $this->io->ok(LineEndings::write($root) ? '.gitattributes créé' : 'règle placée en tête de .gitattributes');
        $this->io->note("Archive non créée : la règle doit d'abord partir dans le dépôt, pour protéger les commits de chacun.");
        $this->io->stepTitle('Étapes suivantes:');
        $this->io->numbered(["réenregistrer en LF ce que le dépôt contient encore en CRLF (sans effet s'il n'y en a pas) :"]);
        $this->io->commands(['git add --renormalize .' => '']);
        $this->io->numbered(['commiter le tout, .gitattributes compris, puis pousser', 'relancer mergit:pack'], 2);
        $this->io->newLine();

        return true;
    }

    /**
     * Réglages de ce lancement : défaut (pas de limite, pas d'exclusion) < YAML (sauf --no-config) < options.
     *
     * Une option absente, écrite seule (« --max-size ») ou vide (« --max-size= ») n'est pas renseignée :
     * c'est la valeur du YAML qui s'applique.
     *
     * @param InputInterface $input Entrée console (options « max-size », « exclude » et « no-config »).
     *
     * @return array{maxSize: int|null, sizeOrigin: string, config: list<string>, options: list<string>}
     *         Taille en octets et sa provenance, exclusions venues du YAML puis des seules options.
     *
     * @throws InvalidArgumentException Taille illisible, ou chemin absolu, hors du projet ou protégé.
     */
    private function resolveSettings(InputInterface $input): array
    {
        $config = true === $input->getOption('no-config') ? new MergitSettings() : $this->settings;
        $maxSize = $config->maxSize;
        $sizeOrigin = 'configuration';
        $option = self::filled($input->getOption('max-size'));
        if (null !== $option) {
            $maxSize    = MergitSettings::parseSize($option);
            $sizeOrigin = 'option';
        }

        $options = [];
        foreach ((array) $input->getOption('exclude') as $path) {
            $path = self::filled($path);
            if (null !== $path) {
                $options[] = MergitSettings::exclusion($path);
            }
        }

        return ['maxSize' => $maxSize, 'sizeOrigin' => $sizeOrigin, 'config' => $config->exclude, 'options' => array_values(array_diff($options, $config->exclude))];
    }

    /** @return string|null Valeur d'une option, ou null si elle n'est pas renseignée (absente, écrite seule ou vide). */
    private static function filled(mixed $value): ?string { return \is_string($value) && '' !== trim($value) ? $value : null; }

    /**
     * Ce que le .gitignore fait des dossiers de dépendances utilisés et des exclusions présentes, en une seule lecture.
     *
     * @param list<string> $exclusions Exclusions de ce lancement, relatives à la racine.
     *
     * @return array{dependencies: list<array{path: string, ignored: bool}>, exclusions: list<array{path: string, ignored: bool}>}
     *
     * @throws DeploymentException
     */
    private function reviewIgnore(string $root, array $exclusions): array
    {
        $folders  = IgnoreChecker::folders(IgnoreChecker::usedDependencies($root));
        $statuses = $this->ignore->statuses($root, [...$folders, ...IgnoreChecker::presentPaths($root, $exclusions)]);

        return ['dependencies' => \array_slice($statuses, 0, \count($folders)), 'exclusions' => \array_slice($statuses, \count($folders))];
    }

    /**
     * @param array{dependencies: list<array{path: string, ignored: bool}>, exclusions: list<array{path: string, ignored: bool}>} $review
     *
     * @return string « 2 chemin(s), tous ignorés », « 1 chemin(s) non ignoré(s) sur 2 » ou « rien à contrôler ».
     */
    private static function describeReview(array $review): string
    {
        $all     = [...$review['dependencies'], ...$review['exclusions']];
        $refused = \count(array_filter($all, static fn (array $status): bool => !$status['ignored']));

        return match (true) {
            [] === $all   => 'rien à contrôler',
            0 === $refused => \count($all) . ' chemin(s), tous ignorés',
            default       => "{$refused} chemin(s) non ignoré(s) sur " . \count($all),
        };
    }

    /**
     * @param list<string> $config Exclusions du YAML.
     * @param list<string> $options Exclusions ajoutées par les options.
     *
     * @return string « var/cache, var/log (configuration) + public/uploads (option) », ou « aucune ».
     */
    private static function describeExclusions(array $config, array $options): string
    {
        $parts = [];
        if ([] !== $config) {
            $parts[] = implode(', ', $config) . ' (configuration)';
        }
        if ([] !== $options) {
            $parts[] = implode(', ', $options) . ' (option)';
        }

        return [] === $parts ? 'aucune' : implode(' + ', $parts);
    }

    /**
     * Ce qui pèse le plus dans l'archive, par dossier (ou fichier) de premier niveau.
     *
     * @return list<string> « vendor/ — 118.4 Mo », du plus lourd au plus léger.
     */
    private function heaviest(string $archivePath, string $rootName): array
    {
        $zip = new ZipArchive();
        if (true !== $zip->open($archivePath, ZipArchive::RDONLY)) {
            return [];
        }

        $prefix = $rootName . '/';
        $sizes  = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            if (false === $stat || !str_starts_with($stat['name'], $prefix)) {
                continue;
            }

            $relative = substr($stat['name'], \strlen($prefix));
            $slash    = strpos($relative, '/');
            $top      = false === $slash ? $relative : substr($relative, 0, $slash + 1);
            if ('' !== $top) {
                $sizes[$top] = ($sizes[$top] ?? 0) + $stat['comp_size'];
            }
        }
        $zip->close();
        arsort($sizes);

        $lines = [];
        foreach (\array_slice($sizes, 0, self::HEAVIEST_SHOWN, true) as $top => $size) {
            $lines[] = "{$top} — {$this->humanSize($size)}";
        }

        return $lines;
    }

    /**
     * Signale ce qui a été volontairement laissé de côté.
     *
     * En mode normal, seul le nombre est annoncé ; le détail apparaît avec `-v`, en entier avec `-vv`.
     *
     * @param list<string> $items Chemins écartés.
     * @param string       $label Motif de l'exclusion.
     */
    private function reportSkipped(array $items, string $label): void
    {
        if ([] === $items) {
            return;
        }

        $this->io->map([$label => (string) count($items)]);

        if (!$this->io->isVerbose()) {
            return;
        }

        $shown = $this->io->isVeryVerbose() ? $items : \array_slice($items, 0, self::MAX_SKIPPED);
        if (count($items) > count($shown)) {
            $shown[] = '… et ' . (count($items) - count($shown)) . ' autre(s) (-vv pour tout voir)';
        }
        $this->io->listing($shown);
    }

    /**
     * Met une taille en octets sous une forme lisible.
     *
     * @param int $bytes Taille brute.
     *
     * @return string Taille formatée (o, Ko, Mo, Go).
     */
    private function humanSize(int $bytes): string
    {
        $units = ['o', 'Ko', 'Mo', 'Go'];
        $value = (float) $bytes;
        $unit  = 0;

        while ($value >= 1024 && $unit < \count($units) - 1) {
            $value /= 1024;
            ++$unit;
        }

        return 0 === $unit
            ? \sprintf('%d %s', $value, $units[$unit])
            : \sprintf('%.1f %s', $value, $units[$unit]);
    }
}
