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
use Clchevrin\ProdMergit\Service\ConfigWriter;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\IgnoreChecker;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\MergitSettings;
use Clchevrin\ProdMergit\Service\ProdMerger;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Renseigne par questions les chemins du serveur (.env.local) et les réglages du projet (YAML).
 *
 * Se lance sur le poste de dév comme dans le dossier décompressé, jamais dans la prod. Chaque question
 * propose la valeur en place ; rien n'est écrit sans confirmation.
 */
#[AsCommand(
    name: 'mergit:init',
    description: 'Renseigne, par questions, les chemins du serveur (.env.local) et les réglages du projet (config/packages/prod_mergit.yaml).',
)]
final class GitInitCommand extends AbstractGitCommand
{
    /** Réponse qui vide un réglage. */
    private const NONE = '-';

    /**
     * @param GitRunner $runner Exécution de git (contrôle du relais).
     * @param MergitContext $context Emplacements actuels.
     * @param ProdMerger $merger Reconnaissance d'une prod.
     * @param IgnoreChecker $ignore Exclusions ignorées par le .gitignore.
     * @param ConfigWriter $writer Écriture de .env.local et du YAML.
     * @param MergitSettings $settings Réglages actuels, proposés par défaut.
     */
    public function __construct(
        private readonly GitRunner $runner,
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
        $io = $this->initIo($input, $output);
        $this->runner->useOutput($output);
        $io->title('Configuration de prod-mergit');
        $project = $this->context->projectDir();

        if (!$input->isInteractive()) {
            $io->error('mergit:init pose des questions : lancez-la sans « -n ».');

            return Command::FAILURE;
        }
        try {
            $this->runner->ensureSupported();
        } catch (GitUnavailableException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ($this->merger->isProd($project)) {
            $io->error("Ce dossier est une prod déployée par mergit : mergit:init se lance sur le poste de dév ou dans le dossier décompressé.");

            return Command::FAILURE;
        }

        try {
            $this->paths($input, $io, $project);
            $this->projectSettings($input, $io, $project);
        } catch (DeploymentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success('Configuration terminée. Pour la vérifier : php bin/console mergit:check');

        return Command::SUCCESS;
    }

    /** @throws DeploymentException */
    private function paths(InputInterface $input, SymfonyStyle $io, string $project): void
    {
        $this->doSomethingTitle('Chemins du serveur (' . ConfigWriter::ENV_FILE . '):');
        $io->writeln('  Entrée : garder la valeur proposée. Sur le poste de dév, laissez vide ce que vous ne connaissez pas encore.');

        $relay  = $this->askValue($io, 'Relais, dépôt git bare dédié (MERGIT_RELAY_DIR)', $this->context->relayDir(), fn (string $path): string => $this->relay($path, $project), null);
        $target = $this->askValue(
            $io,
            'Racine de la prod (MERGIT_TARGET_DIR)',
            $this->context->targetIsProject() ? null : $this->context->targetDir(),
            fn (string $path): string => $this->target($path, $project, $relay),
            null,
        );
        if (null !== $relay) {
            $this->ok("relais {$relay} — " . (self::isEmptyDir($relay) ? 'absent ou vide : créé au premier « mergit:merge »' : 'relais existant'));
        }
        if (null !== $target) {
            $this->ok("prod {$target} — " . (is_dir($target) ? 'dossier existant' : 'nouvelle prod : le dossier sera créé au premier « mergit:merge »'));
        }

        $values = array_filter(['MERGIT_RELAY_DIR' => $relay, 'MERGIT_TARGET_DIR' => $target], static fn (?string $value): bool => null !== $value);
        if ([] === $values) {
            $io->writeln('  rien à écrire');

            return;
        }

        $exists = is_file("{$project}/" . ConfigWriter::ENV_FILE);
        $what   = $exists ? 'Mettre à jour ' . ConfigWriter::ENV_FILE . ' (seules ces lignes changent) ?' : 'Créer ' . ConfigWriter::ENV_FILE . ' avec ces lignes ?';
        foreach ($values as $name => $value) {
            $io->writeln('    ' . OutputFormatter::escape("{$name}='{$value}'"));
        }
        if ($this->confirm($input, $what)) {
            $this->writer->writeEnv($project, $values);
            $this->ok(ConfigWriter::ENV_FILE . ' écrit');
        }
    }

    /** @throws DeploymentException */
    private function projectSettings(InputInterface $input, SymfonyStyle $io, string $project): void
    {
        $this->doSomethingTitle('Réglages du projet (' . ConfigWriter::SETTINGS_FILE . '):');
        $io->writeln('  Entrée : garder la valeur proposée ; « ' . self::NONE . ' » : aucune.');

        $current  = $this->settings;
        $settings = new MergitSettings(
            $this->askValue($io, 'Taille maximale du zip (800K, 500M, 2G)', MergitSettings::formatSize($current->maxSize), MergitSettings::parseSize(...), null),
            $this->askValue($io, 'Chemins à laisser hors du zip, séparés par des virgules', self::joined($current->exclude), fn (string $paths): array => $this->exclusions($paths, $project), []),
            $this->askValue($io, 'Versions de dépendances gardées en prod', null === $current->keep ? null : (string) $current->keep, MergitSettings::parseKeep(...), null),
            $this->askValue($io, 'Commandes à proposer après la fusion, séparées par des virgules', self::joined($current->postDeploy), self::split(...), []),
        );

        $io->writeln(array_map(static fn (string $line): string => '    ' . OutputFormatter::escape($line), explode("\n", rtrim(ConfigWriter::renderSettings($settings)))));
        $io->newLine();
        if (is_file("{$project}/" . ConfigWriter::SETTINGS_FILE)) {
            $io->warning(ConfigWriter::SETTINGS_FILE . ' existe : il sera réécrit avec ces valeurs (les commentaires ajoutés à la main seront perdus).');
        }
        if ($this->confirm($input, 'Écrire ' . ConfigWriter::SETTINGS_FILE . ' ?')) {
            $this->writer->writeSettings($project, $settings);
            $this->ok(ConfigWriter::SETTINGS_FILE . ' écrit');
        }
    }

    /**
     * Pose une question ; une réponse refusée par $parse est redemandée avec son message.
     *
     * @template T
     *
     * @param string|null $current Valeur en place, proposée par défaut.
     * @param callable(string): T $parse Lecture de la réponse ; lève InvalidArgumentException pour la redemander.
     * @param T $none Valeur pour « - », ou pour une réponse vide sans valeur proposée.
     *
     * @return T
     */
    private function askValue(SymfonyStyle $io, string $question, ?string $current, callable $parse, mixed $none): mixed
    {
        $result = $none;
        $io->ask($question, $current, static function (mixed $answer) use ($parse, $none, &$result): mixed {
            $text   = \is_string($answer) ? trim($answer, " \t\"'") : '';
            $result = '' === $text || self::NONE === $text ? $none : $parse($text);

            return $answer;
        });

        return $result;
    }

    /** @throws InvalidArgumentException Chemin relatif, ou dossier qui n'est pas un relais. */
    private function relay(string $path, string $project): string
    {
        $path = self::absolute($path);
        if (self::same($path, $project)) {
            throw new InvalidArgumentException('Le relais ne peut pas être ce dossier même : il faut un dossier dédié.');
        }
        if (!self::isEmptyDir($path)) {
            $answer = $this->runner->run(['rev-parse', '--is-bare-repository', '--git-dir'], $path)->getOutput();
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

        return $path;
    }

    /**
     * @return list<string>
     *
     * @throws InvalidArgumentException Chemin protégé, hors du projet, ou non ignoré par le .gitignore.
     * @throws DeploymentException
     */
    private function exclusions(string $paths, string $project): array
    {
        $exclude   = array_values(array_unique(array_map(MergitSettings::exclusion(...), self::split($paths))));
        $delivered = $this->ignore->deliveredExclusions($project, $exclude);
        if ([] !== $delivered) {
            throw new InvalidArgumentException(IgnoreChecker::explainExclusions($delivered));
        }

        return $exclude;
    }

    /** @throws InvalidArgumentException */
    private static function absolute(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        if (!str_starts_with($path, '/') && 1 !== preg_match('#^[A-Za-z]:/#', $path)) {
            throw new InvalidArgumentException("« {$path} » : chemin absolu attendu (ex. C:/git/relais-facturation).");
        }

        return $path;
    }

    private static function same(string $a, string $b): bool { return strtolower(rtrim(str_replace('\\', '/', $a), '/')) === strtolower(rtrim(str_replace('\\', '/', $b), '/')); }

    private static function isEmptyDir(string $path): bool { return !is_dir($path) || [] === array_diff(scandir($path) ?: [], ['.', '..']); }

    /** @return list<string> */
    private static function split(string $list): array { return array_values(array_filter(array_map(trim(...), explode(',', $list)), static fn (string $item): bool => '' !== $item)); }

    /** @param list<string> $items */
    private static function joined(array $items): ?string { return [] === $items ? null : implode(', ', $items); }
}
