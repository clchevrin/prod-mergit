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
use Clchevrin\ProdMergit\Service\ConfigWriter;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\MergitSettings;
use Clchevrin\ProdMergit\Service\ProdMerger;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Renseigne par questions les chemins du serveur (.env.local) et les réglages du projet (YAML).
 *
 * Se lance sur le poste de dév comme dans le dossier décompressé, jamais dans la prod. Chaque question
 * propose la valeur en place ({@see MergitStyle::field()}). Les deux fichiers sont toujours écrits en entier,
 * valeurs vides comprises, après une confirmation en [O/n] : n'écrivant que la configuration du dossier courant,
 * ni le relais ni la prod, init est la seule commande où Entrée vaut « oui ».
 */
#[AsCommand(
    name: 'mergit:init',
    description: 'Renseigne, par questions, les chemins du serveur (.env.local) et les réglages du projet (config/packages/prod_mergit.yaml).',
)]
final class GitInitCommand extends AbstractGitCommand
{
    /**
     * @param GitRunner $git Exécution de git (contrôle du relais).
     * @param MergitContext $context Emplacements actuels.
     * @param ProdMerger $merger Reconnaissance d'une prod.
     * @param IgnoreChecker $ignore Exclusions ignorées par le .gitignore.
     * @param ConfigWriter $writer Écriture de .env.local et du YAML.
     * @param MergitSettings $settings Réglages actuels, proposés par défaut.
     */
    public function __construct(
        private readonly GitRunner $git,
        private readonly MergitContext $context,
        private readonly ProdMerger $merger,
        private readonly IgnoreChecker $ignore,
        private readonly ConfigWriter $writer,
        private readonly MergitSettings $settings = new MergitSettings(),
    ) {
        parent::__construct($context->projectDir());
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->initIo($input, $output);
        $this->useGit($this->git, $output);
        $this->io->title('Configuration de prod-mergit');
        $project = $this->context->projectDir();

        if (!$input->isInteractive()) {
            $this->io->error('mergit:init pose des questions : lancez-la sans « -n ».');

            return Command::FAILURE;
        }
        try {
            $this->git->ensureSupported(relay: true);
        } catch (GitUnavailableException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($this->merger->isProd($project)) {
            $this->io->error("Ce dossier est une prod déployée par mergit : mergit:init se lance sur le poste de dév ou dans le dossier décompressé.");

            return Command::FAILURE;
        }

        try {
            $this->paths($project);
            $this->projectSettings($project);
        } catch (DeploymentException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }

        $this->io->success('Configuration terminée. Pour la vérifier : php bin/console mergit:check');

        return Command::SUCCESS;
    }

    /** @throws DeploymentException */
    private function paths(string $project): void
    {
        $this->io->section('Chemins du serveur (' . ConfigWriter::ENV_FILE . ')');

        $relay  = $this->io->field(
            'Relais, dépôt git bare dédié',
            current: $this->context->relayDir(),
            example: 'C:/git/relay',
            format: 'chemin complet d’un dossier réservé au relais, absent ou vide la première fois',
            parse: fn (string $path): string => $this->relay($path, $project),
            none: null,
            noneMeans: 'rien pour l’instant, à renseigner plus tard',
        );
        $target = $this->io->field(
            'Racine de la prod',
            current: $this->context->targetIsProject() ? null : $this->context->targetDir(),
            example: 'C:/var/www',
            format: 'chemin complet du site sur le serveur',
            parse: fn (string $path): string => $this->target($path, $project, $relay),
            none: null,
            noneMeans: 'rien pour l’instant, à renseigner plus tard',
        );
        if (null !== $relay) {
            $this->io->ok("relais {$relay} — " . (self::isEmptyDir($relay) ? 'absent ou vide : créé au premier « mergit:merge »' : 'relais existant'));
        }
        if (null !== $target) {
            $this->io->ok("prod {$target} — " . (is_dir($target) ? 'dossier existant' : 'nouvelle prod : le dossier sera créé au premier « mergit:merge »'));
        }

        // Sans réponse, la variable est écrite vide : le .env.local montre ce qui reste à renseigner (vide vaut absente).
        $values = ['MERGIT_RELAY_DIR' => $relay ?? '', 'MERGIT_TARGET_DIR' => $target ?? ''];
        $exists = is_file("{$project}/" . ConfigWriter::ENV_FILE);
        $what   = $exists ? 'Mettre à jour ' . ConfigWriter::ENV_FILE . ' (seules ces lignes changent) ?' : 'Créer ' . ConfigWriter::ENV_FILE . ' avec ces lignes ?';
        $this->io->preview(array_map(ConfigWriter::envLine(...), array_keys($values), array_values($values)));
        $this->io->newLine();
        if ($this->io->confirm($what, default: true)) {
            $this->writer->writeEnv($project, $values);
            $this->io->ok(ConfigWriter::ENV_FILE . ' écrit');
        }
    }

    /** @throws DeploymentException */
    private function projectSettings(string $project): void
    {
        $this->io->section('Réglages du projet (' . ConfigWriter::SETTINGS_FILE . ')');

        $current  = $this->settings;
        $settings = new MergitSettings(
            $this->io->field(
                'Taille maximale du zip',
                current: MergitSettings::formatSize($current->maxSize),
                example: '500M',
                format: 'un nombre suivi de K, M ou G',
                parse: MergitSettings::parseSize(...),
                none: null,
                noneMeans: 'pas de limite',
            ),
            $this->io->listField(
                'Chemins à laisser hors du zip',
                current: $current->exclude,
                examples: ['var/cache', 'var/log'],
                format: 'depuis la racine du projet',
                parse: fn (array $paths): array => $this->exclusions($paths, $project),
                noneMeans: 'aucune exclusion, tout est mis dans le zip',
                notes: ['Condition' => 'être ignorés par le .gitignore'],
            ),
            $this->io->field(
                'Versions de dépendances à garder en prod',
                current: null === $current->keep ? null : (string) $current->keep,
                example: '3',
                format: 'un nombre, au moins 1',
                parse: MergitSettings::parseKeep(...),
                none: null,
                noneMeans: 'toutes les versions sont gardées',
                notes: ['Dossiers' => Dependency::folders(), 'Utilité' => 'mergit:rollback y retrouve les dépendances d’avant'],
            ),
            $this->io->listField(
                'Commandes à proposer après la fusion',
                current: $current->postDeploy,
                examples: ['doctrine:migrations:migrate', 'app:reindex'],
                format: 'sans « php bin/console »',
                parse: static fn (array $commands): array => array_map(MergitSettings::command(...), $commands),
                noneMeans: 'aucune commande',
                notes: ['Inutile' => 'cache:clear et asset-map:compile, déjà proposées'],
                commaAllowed: true,
            ),
        );

        $this->io->preview(explode("\n", rtrim(ConfigWriter::renderSettings($settings))));
        $this->io->newLine();
        if (is_file("{$project}/" . ConfigWriter::SETTINGS_FILE)) {
            $this->io->warning(ConfigWriter::SETTINGS_FILE . ' existe : il sera réécrit avec ces valeurs (les commentaires ajoutés à la main seront perdus).');
        }
        if ($this->io->confirm('Écrire ' . ConfigWriter::SETTINGS_FILE . ' ?', default: true)) {
            $this->writer->writeSettings($project, $settings);
            $this->io->ok(ConfigWriter::SETTINGS_FILE . ' écrit');
        }
    }

    /** @throws InvalidArgumentException Chemin relatif, ou dossier qui n'est pas un relais. */
    private function relay(string $path, string $project): string
    {
        $path = self::absolute($path);
        if (self::same($path, $project)) {
            throw new InvalidArgumentException('Le relais ne peut pas être ce dossier même : il faut un dossier dédié.');
        }
        self::separate(['relais' => $path, 'ce dossier' => $project]);
        if (!self::isEmptyDir($path)) {
            $answer = $this->git->run(['rev-parse', '--is-bare-repository', '--git-dir'], $path)->getOutput();
            if ("true\n." !== trim(str_replace("\r", '', $answer))) {
                throw new InvalidArgumentException("« {$path} » n'est pas un relais (dépôt git bare) : indiquez un dossier dédié, absent ou vide la première fois.");
            }
        }

        return $path;
    }

    /** @throws InvalidArgumentException Chemin relatif, ou qui désigne ce dossier ou le relais. */
    private function target(string $path, string $project, ?string $relay): string
    {
        $path = self::absolute($path);
        if (self::same($path, $project)) {
            throw new InvalidArgumentException('La prod ne peut pas être ce dossier même : indiquez la racine du site sur le serveur.');
        }
        if (null !== $relay && self::same($path, $relay)) {
            throw new InvalidArgumentException('La prod ne peut pas être le relais.');
        }
        self::separate(['prod' => $path, 'relais' => $relay, 'ce dossier' => $project]);

        return $path;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException Joker, chemin protégé, hors du projet, ou non ignoré par le .gitignore.
     * @throws DeploymentException
     */
    private function exclusions(array $paths, string $project): array
    {
        $exclude   = array_values(array_unique(array_map(MergitSettings::exclusion(...), $paths)));
        $delivered = $this->ignore->deliveredExclusions($project, $exclude);
        if ([] !== $delivered) {
            throw new InvalidArgumentException(IgnoreChecker::explainExclusions($delivered));
        }

        return $exclude;
    }

    /**
     * @param array<string, string|null> $dirs Rôle => chemin.
     *
     * @throws InvalidArgumentException L'un est dans l'autre.
     */
    private static function separate(array $dirs): void
    {
        $overlap = MergitContext::overlap($dirs);
        if (null !== $overlap) {
            throw new InvalidArgumentException($overlap);
        }
    }

    /** @throws InvalidArgumentException */
    private static function absolute(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        if (!str_starts_with($path, '/') && 1 !== preg_match('#^[A-Za-z]:/#', $path)) {
            throw new InvalidArgumentException("« {$path} » : chemin complet attendu (ex. C:/git/relay).");
        }

        return $path;
    }

    private static function same(string $a, string $b): bool { return strtolower(rtrim(str_replace('\\', '/', $a), '/')) === strtolower(rtrim(str_replace('\\', '/', $b), '/')); }

    private static function isEmptyDir(string $path): bool { return !is_dir($path) || [] === array_diff(scandir($path) ?: [], ['.', '..']); }
}
