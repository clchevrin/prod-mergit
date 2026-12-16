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

namespace Clchevrin\ProdMergit\Service;

use Clchevrin\ProdMergit\Exception\DeploymentException;
use Clchevrin\ProdMergit\Exception\GitUnavailableException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Point de passage unique des appels à git.
 *
 * Une commande y branche sa sortie ({@see self::useOutput()}) ; affichage en -v et journal ({@see Journal}) suivent,
 * et les autres services en profitent sans rien faire.
 */
final class GitRunner
{
    /** Version minimale : `git merge-tree --write-tree`, qui simule la fusion du dry-run, date de 2.38. */
    public const MINIMUM_VERSION = '2.38';

    /** Identité de repli des commits de mergit sur un serveur où git n'en connaît aucune. */
    public const FALLBACK_IDENTITY = ['name' => 'prod-mergit', 'email' => 'mergit@localhost'];

    /**
     * Réglages de git notés dans le journal : ceux qui changent un résultat d'un serveur à l'autre.
     *
     * Cas concret : avec core.autocrlf=true, un fichier réécrit en « \n » passe pour modifié ; sans ce réglage sous les
     * yeux, l'écart entre le poste de dév et le serveur est introuvable.
     */
    private const JOURNALED_CONFIG = '^(core\.(autocrlf|eol|safecrlf|filemode|ignorecase|longpaths|quotepath|fsmonitor)|safe\.directory|user\.(name|email)|commit\.gpgsign|merge\..*|remote\..*\.url|mergit\..*)$';

    /** Sortie console de la commande en cours ; null = aucun affichage. */
    private ?OutputInterface $output = null;

    /** @var array<string, true> Dossiers où git a été lancé depuis l'ouverture du journal. */
    private array $visited = [];

    /**
     * @param string $binary Exécutable git ; par défaut celui du PATH.
     * @param Journal|null $journal Journal où noter chaque commande git ; null = aucun.
     */
    public function __construct(private readonly string $binary = 'git', private readonly ?Journal $journal = null) {}

    /** Branche la sortie console de la commande en cours, pour appliquer sa verbosité. */
    public function useOutput(OutputInterface $output): void { $this->output = $output; }

    /**
     * Exécute git et renvoie le processus terminé, sans lever d'exception en cas d'échec.
     *
     * @param list<string> $args Arguments transmis à git (sans le mot « git »).
     * @param string $cwd Dossier de travail : B, le relais ou la prod selon l'étape.
     * @param array<string, string> $env Variables ajoutées à l'environnement hérité (ex. GIT_INDEX_FILE).
     *
     * @return Process Processus exécuté : interroger isSuccessful(), getOutput()…
     */
    public function run(array $args, string $cwd, array $env = []): Process
    {
        $output = $this->output;
        $process = new Process([$this->binary, ...$args], $cwd, $env + self::boundary($cwd));
        $process->setTimeout(null);

        if (null !== $output && $output->isVerbose()) {
            $command = OutputFormatter::escape(implode(' ', $args));
            $output->writeln(sprintf('    <comment>$ git %s</comment>  <fg=gray>(%s)</>', $command, OutputFormatter::escape($cwd)));
        }

        if (!isset($this->visited[$cwd])) {
            $this->visited[$cwd] = true;
            $this->probe(['config', '--show-scope', '--get-regexp', self::JOURNALED_CONFIG], $cwd, ['git', 'config', '(réglages utiles)']);
        }
        $startedAt = microtime(true);
        self::complete($process);
        $this->journal?->process('git', ['git', ...$args], $cwd, $process, $startedAt);

        if (null !== $output && $output->isVeryVerbose()) {
            $detail = trim($process->getOutput() . "\n" . $process->getErrorOutput());
            if ('' !== $detail) {
                $output->writeln('    ' . str_replace("\n", "\n    ", OutputFormatter::escape($detail)));
            }
        }

        return $process;
    }

    /** Lance git et attend sa fin. Sous Windows, Process::run() ne regarde que toutes les 200 ms, pour des commandes qui en durent souvent 50. */
    private static function complete(Process $process): void
    {
        $process->start();
        while ($process->isRunning()) {
            usleep(2000);
        }
        $process->wait();
    }

    /**
     * Interdit à git de chercher un dépôt plus haut que le dossier demandé.
     *
     * Cas concret : C:/var/www est lui-même un dépôt git, et le .git de C:/var/www/prod est vide. Git remonterait
     * jusqu'à C:/var/www : le « Delta prod » y commiterait tous les sites du serveur.
     *
     * @return array<string, string>
     */
    private static function boundary(string $cwd): array { return ['GIT_CEILING_DIRECTORIES' => str_replace('\\', '/', \dirname(realpath($cwd) ?: $cwd))]; }

    /** @return string|null Ce qui empêche git d'utiliser le dépôt de ce dossier, null s'il est sain. */
    public function damage(string $dir): ?string
    {
        if (!$this->run(['rev-parse', '--git-dir'], $dir)->isSuccessful()) {
            return 'git ne le reconnaît plus comme un dépôt';
        }
        if ($this->run(['rev-parse', '--verify', '--quiet', 'HEAD'], $dir)->isSuccessful() && !$this->run(['cat-file', '-e', 'HEAD^{tree}'], $dir)->isSuccessful()) {
            return 'une partie de son contenu a disparu';
        }

        return null;
    }

    /** Note dans le journal l'état des dépôts touchés par la commande : après un échec, c'est là qu'elle s'est arrêtée. */
    public function journalState(): void
    {
        foreach (array_keys($this->visited) as $dir) {
            if (file_exists("{$dir}/.git")) {
                $this->probe(['--no-optional-locks', 'status', '--short', '--branch'], $dir);
                $this->probe(['rev-parse', '--verify', '--quiet', 'MERGE_HEAD'], $dir);
            } elseif (!is_file("{$dir}/HEAD")) {
                continue;
            }
            $this->probe(['log', '--oneline', '--decorate', '--all', '-n', '10'], $dir);
        }
    }

    /**
     * Interroge git pour le seul journal : rien à l'écran, et jamais d'échec pour la commande en cours.
     *
     * @param list<string> $args Commande en lecture seule.
     * @param list<string>|null $label Ce qui est noté à la place de la commande, si elle est illisible.
     */
    private function probe(array $args, string $cwd, ?array $label = null): void
    {
        if (null === $this->journal || !$this->journal->isOpen() || !is_dir($cwd)) {
            return;
        }

        try {
            $startedAt = microtime(true);
            $process   = new Process([$this->binary, ...$args], $cwd, self::boundary($cwd));
            self::complete($process);
            $this->journal->process('état', $label ?? ['git', ...$args], $cwd, $process, $startedAt);
        } catch (\Throwable $e) {
            $this->journal->log('état', 'git ' . implode(' ', $args) . " : {$e->getMessage()}");
        }
    }

    /**
     * Exécute git et renvoie sa sortie standard, fins de ligne finales retirées ; lève une exception sinon.
     *
     * @param list<string> $args Arguments transmis à git (sans le mot « git »).
     * @param string $cwd Dossier de travail.
     * @param string $failure Ce qui n'a pas pu être fait, en clair (la sortie d'erreur de git y est ajoutée).
     * @param array<string, string> $env Variables ajoutées à l'environnement hérité.
     *
     * @return string Sortie standard de git.
     *
     * @throws DeploymentException Git a échoué.
     */
    public function mustRun(array $args, string $cwd, string $failure, array $env = []): string
    {
        $process = $this->run($args, $cwd, $env);

        if (!$process->isSuccessful()) {
            throw DeploymentException::gitFailed($failure, $process);
        }

        return rtrim($process->getOutput(), "\r\n");
    }

    /**
     * Crée un dépôt dont la branche par défaut est « main », quelle que soit la configuration globale.
     *
     * @param string $dir Dossier du dépôt (créé s'il n'existe pas).
     * @param bool $bare True pour un dépôt sans copie de travail (le relais).
     *
     * @throws DeploymentException
     */
    public function initRepository(string $dir, bool $bare = false): void
    {
        $args = ['init', '--quiet', '--initial-branch=main', ...($bare ? ['--bare'] : []), $dir];

        $this->mustRun($args, getcwd() ?: sys_get_temp_dir(), "Création du dépôt git impossible : {$dir}");
    }

    /**
     * Fait pointer un remote sur l'URL voulue, en le créant au besoin.
     *
     * Réaligné à chaque passage : B et la prod suivent toujours le MERGIT_RELAY_DIR de B.
     *
     * @param string $dir  Dépôt à relier.
     * @param string $name Nom du remote.
     * @param string $url  Chemin du relais.
     *
     * @throws DeploymentException
     */
    public function setRemote(string $dir, string $name, string $url): void
    {
        $verb = $this->run(['remote', 'get-url', $name], $dir)->isSuccessful() ? 'set-url' : 'add';

        $this->mustRun(['remote', $verb, $name, $url], $dir, "Impossible de relier {$dir} au relais (remote « {$name} »).");
    }

    /**
     * Exclut un dossier de git dans ce seul dépôt (info/exclude) : le .gitignore du projet n'est pas touché.
     *
     * @param string $pattern Motif, comme dans un .gitignore (« /.mergit/ ») ; déjà présent, rien n'est ajouté.
     * @param string $comment Raison, écrite au-dessus du motif.
     *
     * @throws DeploymentException
     */
    public function exclude(string $repoDir, string $pattern, string $comment): void
    {
        $file    = $this->gitPath($repoDir, 'info/exclude');
        $content = is_file($file) ? (string) file_get_contents($file) : '';
        if (1 === preg_match('#^' . preg_quote($pattern, '#') . '\s*$#m', $content)) {
            return;
        }

        $dir = \dirname($file);
        if ((!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) || false === file_put_contents($file, rtrim($content) . "\n# {$comment}\n{$pattern}\n")) {
            throw new DeploymentException("Écriture impossible :\n  {$file}");
        }
    }

    /**
     * Chemin absolu d'un fichier interne au dépôt (index, MERGE_MSG…), là où git le range réellement.
     *
     * @param string $repoDir Racine du dépôt (copie de travail).
     * @param string $name    Nom relatif au dossier git, ex. « index » ou « MERGE_MSG ».
     *
     * @throws DeploymentException
     */
    public function gitPath(string $repoDir, string $name): string
    {
        $path = $this->mustRun(['rev-parse', '--git-path', $name], $repoDir, "Dépôt git illisible : {$repoDir}");

        // Relatif au dossier de travail (« .git/index »), sauf si git le donne déjà en absolu.
        return 1 === preg_match('#^(?:[A-Za-z]:)?[/\\\\]#', $path) ? $path : "{$repoDir}/{$path}";
    }

    /**
     * Identité de repli pour les commits de mergit, quand git ne sait pas qui commite.
     *
     * Cas fréquent sur un serveur où git n'a jamais été configuré : sans identité, git refuse
     * tout commit (« Please tell me who you are ») et le déploiement s'arrêterait là.
     *
     * @param string $cwd Dépôt où le commit sera créé (sa configuration locale compte).
     *
     * @return array<string, string> Variables à passer à {@see self::run()} ; vide si git a déjà une identité.
     */
    public function identity(string $cwd): array
    {
        if ($this->run(['var', 'GIT_COMMITTER_IDENT'], $cwd)->isSuccessful()) {
            return [];
        }

        return [
            'GIT_AUTHOR_NAME'     => self::FALLBACK_IDENTITY['name'],
            'GIT_AUTHOR_EMAIL'    => self::FALLBACK_IDENTITY['email'],
            'GIT_COMMITTER_NAME'  => self::FALLBACK_IDENTITY['name'],
            'GIT_COMMITTER_EMAIL' => self::FALLBACK_IDENTITY['email'],
        ];
    }

    /** @return string|null Version de git (ex. « 2.42.0 »), null si git ne répond pas. */
    public function version(): ?string
    {
        $process = $this->run(['--version'], getcwd() ?: sys_get_temp_dir());

        return $process->isSuccessful() && 1 === preg_match('/\d+\.\d+(?:\.\d+)?/', $process->getOutput(), $match) ? $match[0] : null;
    }

    /**
     * Vérifie que git est présent et assez récent : à appeler avant toute autre étape.
     *
     * @return string Version détectée.
     *
     * @throws GitUnavailableException Git introuvable ou antérieur à {@see self::MINIMUM_VERSION}.
     */
    public function ensureSupported(): string
    {
        $version = $this->version() ?? throw GitUnavailableException::notFound();

        if (version_compare($version, self::MINIMUM_VERSION, '<')) {
            throw GitUnavailableException::tooOld($version, self::MINIMUM_VERSION);
        }

        return $version;
    }
}
