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

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressIndicator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * Base commune aux commandes de déploiement git (push, merge, audit, deps).
 *
 * Centralise ce que partagent les commandes du flux de déploiement « air-gapped » :
 *   - l'exécution d'une commande git (avec gestion de la verbosité et sans timeout) ;
 *   - la lecture des variables d'environnement ;
 *   - l'affichage des validations d'étape (« ✓ »), des titres et d'un indicateur de progression ;
 *   - la résolution du nom de remote, la construction du chemin du relais, le test « est-ce un dépôt git ? ».
 *
 * Les classes filles n'ont qu'à déclarer leur {@see \Symfony\Component\Console\Attribute\AsCommand},
 * leur configure() et leur execute() ; le constructeur (injection de %kernel.project_dir%)
 * est hérité tel quel.
 */
abstract class AbstractGitCommand extends Command
{
    /** Nombre maximum de chemins affichés par catégorie avant troncature. */
    protected const MAX_LISTED = 40;

    /** Style de sortie de l'exécution courante (initialisé via {@see self::initIo()}). */
    protected ?SymfonyStyle $io = null;

    /** Indicateur de progression (spinner) de l'exécution courante. */
    private ?ProgressIndicator $progressIndicator = null;

    /**
     * @param string $projectDir Racine du projet Symfony, répertoire de travail des commandes git.
     */
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        protected readonly string $projectDir,
    ) {
        parent::__construct();
    }

    /**
     * Initialise et renvoie le style de sortie pour l'exécution courante.
     *
     * @param InputInterface  $input  Entrée console.
     * @param OutputInterface $output Sortie console.
     *
     * @return SymfonyStyle Le style prêt à l'emploi (aussi mémorisé dans {@see self::$io}).
     */
    protected function initIo(InputInterface $input, OutputInterface $output): SymfonyStyle
    {
        $this->progressIndicator = new ProgressIndicator($output);

        return $this->io = new SymfonyStyle($input, $output);
    }

    /**
     * Exécute une commande git et renvoie le processus terminé.
     *
     * Respecte la verbosité : en -v la commande lancée est affichée, en -vv sa sortie
     * également. Pas de timeout (un add/commit/push sur un gros projet peut être long).
     *
     * @param list<string>             $args Arguments transmis à git (sans le mot « git »).
     * @param string|null              $cwd  Répertoire de travail ; null = racine du projet.
     * @param array<string,string>|null $env  Variables d'environnement ajoutées à celles héritées
     *                                       (ex. GIT_INDEX_FILE pour travailler sur un index jetable).
     *
     * @return Process Le processus déjà exécuté (interroger isSuccessful(), getOutput()…).
     */
    protected function git(array $args, ?string $cwd = null, ?array $env = null): Process
    {
        $process = new Process(['git', ...$args], $cwd ?? $this->projectDir, $env);
        $process->setTimeout(null);

        if ($this->io?->isVerbose()) {
            $this->io->writeln(sprintf('    <comment>$ git %s</comment>', implode(' ', $args)));
        }

        $process->run();

        if ($this->io?->isVeryVerbose()) {
            $detail = trim($process->getOutput() . "\n" . $process->getErrorOutput());
            if ('' !== $detail) {
                $this->io->writeln('    ' . str_replace("\n", "\n    ", $detail));
            }
        }

        return $process;
    }

    /**
     * Vérifie que git est utilisable, en annonçant l'étape comme les autres.
     *
     * C'est le tout premier contrôle de chaque commande : sans binaire git, aucune
     * des étapes suivantes n'a de sens, et le message d'erreur doit être le même
     * partout. L'appelant se contente de traduire un « false » en
     * {@see \Symfony\Component\Console\Command\Command::FAILURE}.
     *
     * @return bool True si git répond, false après affichage de l'erreur.
     */
    protected function ensureGitIsAvailable(): bool
    {
        $this->doSomethingTitle('Vérification de la présence de git:');
        $this->startProcess();
        $version = $this->git(['--version']);

        if (!$version->isSuccessful()) {
            $this->finishProcess('');
            $this->io?->error("Git est introuvable dans le PATH. Installez-le (ou ajoutez-le au PATH) puis relancez.");

            return false;
        }

        $this->finishProcess(trim($version->getOutput()) . ' détecté');

        return true;
    }

    /**
     * Lit une variable d'environnement chargée par Symfony (.env). Null si absente/vide.
     *
     * @param string $name Nom de la variable.
     *
     * @return string|null La valeur, ou null si absente ou vide.
     */
    protected function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        if (false === $value || '' === $value) {
            return null;
        }

        return (string) $value;
    }

    /**
     * Affiche un message de validation d'étape (« ✓ … »).
     *
     * @param string $message Texte à afficher.
     */
    protected function ok(string $message): void
    {
        $this->io?->writeln("  <info>✓</info> {$message}");
    }

    /**
     * Affiche en vert le titre d'une instruction en cours.
     *
     * @param string $message Texte à afficher.
     */
    protected function doSomethingTitle(string $message): void
    {
        $this->io?->writeln("<info>{$message}</info>");
    }

    /**
     * Déduit le nom du dépôt relais, en snake_case.
     *
     * Priorité : argument explicite, sinon dernier segment de HOST_REMOTE_DIR,
     * sinon champ « name » de composer.json, sinon nom du dossier du projet.
     * On ne conserve que la partie après un éventuel « / ».
     *
     * @param string|null $argument Valeur de l'argument « name » (null si absent).
     *
     * @return string Nom normalisé, non vide (repli : « projet »).
     */
    protected function resolveRemoteName(?string $argument): string
    {
        // Argument explicite → on l'utilise directement (nettoyé).
        if (null !== $argument && '' !== $argument) {
            $raw = $argument;
            if (str_contains($raw, '/')) {
                $raw = substr($raw, strrpos($raw, '/') + 1);
            }
            $snake = preg_replace('/[^a-z0-9]+/', '', strtolower($raw)) ?? '';
            return $snake ?: 'projet';
        }

        // Priorité 1 : dernière composante de HOST_REMOTE_DIR (chemin explicite).
        $hostRemoteDir = $this->env('HOST_REMOTE_DIR');
        if (null !== $hostRemoteDir && '' !== $hostRemoteDir) {
            $raw = basename(rtrim(str_replace('\\', '/', $hostRemoteDir), '/'));
            $snake = preg_replace('/[^a-z0-9]+/', '', strtolower($raw)) ?? '';
            if ('' !== $snake) {
                return $snake;
            }
        }

        // Priorité 2 : champ « name » de composer.json.
        $composer = $this->projectDir . '/composer.json';
        if (is_file($composer)) {
            $data = json_decode((string) file_get_contents($composer), true);
            $raw  = \is_array($data) ? ($data['name'] ?? null) : null;
            if (null !== $raw && '' !== $raw) {
                if (str_contains($raw, '/')) {
                    $raw = substr($raw, strrpos($raw, '/') + 1);
                }
                $snake = preg_replace('/[^a-z0-9]+/', '', strtolower($raw)) ?? '';
                if ('' !== $snake) {
                    return $snake;
                }
            }
        }

        // Priorité 3 : nom du dossier projet.
        $raw   = basename($this->projectDir);
        $snake = preg_replace('/[^a-z0-9]+/', '', strtolower($raw)) ?? '';

        return $snake ?: 'projet';
    }

    /**
     * Renvoie le chemin du dépôt relais : HOST_REMOTE_DIR, séparateurs de fin retirés.
     *
     * Le nom du remote n'entre PAS dans ce chemin : HOST_REMOTE_DIR désigne
     * directement le dépôt bare, et non un dossier qui en contiendrait plusieurs.
     * Un relais correspond donc à un projet ; déployer deux projets suppose deux
     * valeurs distinctes de HOST_REMOTE_DIR.
     *
     * @return string|null Chemin du dépôt relais (bare), ou null si HOST_REMOTE_DIR est absente.
     */
    protected function relayPath(): ?string
    {
        $base = $this->env('HOST_REMOTE_DIR');

        return null === $base ? null : rtrim($base, "/\\");
    }

    /**
     * Découpe une sortie git multi-lignes en liste de chemins non vides.
     *
     * @param string $output Sortie brute de git.
     *
     * @return list<string>
     */
    protected function lines(string $output): array
    {
        return array_values(array_filter(explode("\n", trim($output))));
    }

    /**
     * Classe une sortie « git diff --name-status » par nature de changement.
     *
     * Le format est le même quel que soit le sens de la comparaison : « mergit:diff »
     * l'utilise pour ce que la fusion apporterait en prod, « mergit:preview » pour ce
     * que le push déposerait sur le relais.
     *
     * @param list<string> $status Lignes brutes renvoyées par git.
     *
     * @return array{A: list<string>, M: list<string>, D: list<string>, R: list<string>}
     *         Chemins classés en ajouts, modifications, suppressions et renommages.
     */
    protected function classifyChanges(array $status): array
    {
        /** @var array{A: list<string>, M: list<string>, D: list<string>, R: list<string>} $changes */
        $changes = ['A' => [], 'M' => [], 'D' => [], 'R' => []];

        foreach ($status as $line) {
            $parts = preg_split('/\t/', $line) ?: [];
            $code  = substr((string) ($parts[0] ?? ''), 0, 1);
            $path  = $parts[1] ?? null;

            if (null === $path || !isset($changes[$code])) {
                continue;
            }

            // Un renommage porte l'ancien ET le nouveau chemin.
            $changes[$code][] = 'R' === $code && isset($parts[2])
                ? "{$path} → {$parts[2]}"
                : $path;
        }

        return $changes;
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
        if (count($items) <= self::MAX_LISTED) {
            return $items;
        }

        $shown     = array_slice($items, 0, self::MAX_LISTED);
        $remaining = count($items) - self::MAX_LISTED;
        $shown[]   = "… et {$remaining} autre(s)";

        return $shown;
    }

    /** Démarre l'indicateur de progression (spinner). */
    protected function startProcess(): void
    {
        $this->progressIndicator?->start('Tâche en cours...');
    }

    /** Fait avancer l'indicateur de progression d'un cran. */
    protected function advanceProcess(): void
    {
        $this->progressIndicator?->advance();
    }

    /**
     * Arrête l'indicateur de progression en affichant un message final.
     *
     * @param string $message Message de fin (vide pour un échec).
     */
    protected function finishProcess(string $message): void
    {
        $this->progressIndicator?->finish($message);
    }

    /**
     * Affiche une liste de paires « clé : valeur » (valeurs en vert).
     *
     * @param array<string,string> $map
     */
    protected function ioMap(array $map): void
    {
        foreach ($map as $key => $value) {
            $this->io?->writeln("   - {$key} : <info>{$value}</info>");
        }
    }

    /**
     * Vérifie qu'un chemin existe et qu'il s'agit d'un dépôt git (bare ou non).
     *
     * @param string $dir Chemin absolu à tester.
     *
     * @return bool True si le dossier est un dépôt git valide.
     */
    protected function isGitRepository(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }

        return $this->git(['rev-parse', '--git-dir'], $dir)->isSuccessful();
    }
}
