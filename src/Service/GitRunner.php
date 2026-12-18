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
use Symfony\Component\Filesystem\Filesystem;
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

    /** Versions couvertes, telles qu'elles sont annoncées ({@see self::covers()}). */
    public const COVERED = self::MINIMUM_VERSION . ' à 2.x';

    /** Identité de repli des commits de mergit sur un serveur où git n'en connaît aucune. */
    public const FALLBACK_IDENTITY = ['name' => 'prod-mergit', 'email' => 'mergit@localhost'];

    /**
     * Réglages de git notés dans le journal : ceux qui changent un résultat d'un serveur à l'autre.
     *
     * Cas concret : avec core.autocrlf=true, un fichier réécrit en « \n » passe pour modifié ; sans ce réglage sous les
     * yeux, l'écart entre le poste de dév et le serveur est introuvable.
     */
    private const JOURNALED_CONFIG = '^(core\.(autocrlf|eol|safecrlf|filemode|ignorecase|longpaths|quotepath|fsmonitor)|safe\.directory|user\.(name|email)|commit\.gpgsign|merge\..*|remote\..*\.url|mergit\..*)$';

    /**
     * Fin du message de git quand il refuse un dossier d'un autre compte. Elle est la même dans toutes les langues, et porte le
     * dossier tel que git veut le lire ensuite : « git config --global --add safe.directory C:/var/www/prod ».
     */
    private const REFUSAL = '/^\s*git config --global --add safe\.directory (?<dir>.+?)\s*$/m';

    /** Identifiant Windows du groupe Administrateurs : le propriétaire de ce qui est créé depuis un terminal administrateur. */
    private const ADMINISTRATORS = 'S-1-5-32-544';

    /** Sortie console de la commande en cours ; null = aucun affichage. */
    private ?OutputInterface $output = null;

    /** @var (\Closure(string): bool)|null Question posée quand git refuse un dossier d'un autre compte ; null = la commande s'arrête. */
    private ?\Closure $question = null;

    /** @var array<string, true> Dossiers que git vient d'être autorisé à ouvrir. */
    private array $allowed = [];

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
     * Branche la question posée quand git refuse un dossier parce qu'il appartient à un autre compte.
     *
     * @param \Closure(string): bool $question Reçoit l'explication à afficher ; renvoie true pour autoriser git dans ce dossier.
     */
    public function askBeforeAllowing(\Closure $question): void { $this->question = $question; }

    /**
     * Exécute git et renvoie le processus terminé, sans lever d'exception en cas d'échec.
     *
     * Seule exception : git refuse le dossier parce qu'il appartient à un autre compte, et l'accord n'est pas donné ({@see self::allow()}).
     *
     * @param list<string> $args Arguments transmis à git (sans le mot « git »).
     * @param string $cwd Dossier de travail : B, le relais ou la prod selon l'étape.
     * @param array<string, string> $env Variables ajoutées à l'environnement hérité (ex. GIT_INDEX_FILE).
     * @param string|null $input Entrée standard : une longue liste de chemins dépasserait la longueur maximale d'une ligne de commande Windows.
     *
     * @return Process Processus exécuté : interroger isSuccessful(), getOutput()…
     *
     * @throws DeploymentException
     */
    public function run(array $args, string $cwd, array $env = [], ?string $input = null): Process
    {
        $process = $this->launch($args, $cwd, $env, $input);
        if (null === self::refusedFolder($process)) {
            return $process;
        }
        $this->allow($process);
        unset($this->visited[$cwd]);

        return $this->run($args, $cwd, $env, $input);
    }

    /**
     * Lance git une fois : affichage selon la verbosité, et journal.
     *
     * @param list<string> $args
     * @param array<string, string> $env
     */
    private function launch(array $args, string $cwd, array $env = [], ?string $input = null): Process
    {
        $output = $this->output;
        $process = new Process([$this->binary, ...$args], $cwd, $env + self::boundary($cwd), $input);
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

    /** @return string|null Dossier que git vient de refuser parce qu'il appartient à un autre compte ; null si ce n'est pas le cas. */
    private static function refusedFolder(Process $process): ?string
    {
        if ($process->isSuccessful() || 1 !== preg_match(self::REFUSAL, $process->getErrorOutput(), $refusal)) {
            return null;
        }
        $dir = $refusal['dir'];

        // Git l'écrit comme dans un terminal : entre apostrophes s'il contient une espace.
        return str_starts_with($dir, "'") ? str_replace(["'\\''", "'\\!'"], ["'", '!'], substr($dir, 1, -1)) : $dir;
    }

    /**
     * Fait autoriser un dossier que git refuse parce qu'il appartient à un autre compte, et l'enregistre pour les fois suivantes.
     *
     * Cas concret : un collègue a installé la prod avec son compte Windows, et la livraison suivante part d'un autre compte. Le dépôt
     * est sain, mais git échoue partout avec « detected dubious ownership ».
     *
     * @param Process $process Commande que git vient de refuser.
     *
     * @throws DeploymentException L'accord n'est pas donné, ou la commande en cours ne le demande pas.
     */
    private function allow(Process $process): void
    {
        $dir = (string) self::refusedFolder($process);
        if (isset($this->allowed[$dir])) {
            throw DeploymentException::gitFailed("Git refuse toujours de travailler dans ce dossier :\n  {$dir}", $process);
        }

        $explanation = self::explainRefusal($dir, $process->getErrorOutput());
        if (null === $this->question) {
            throw new DeploymentException("{$explanation}\n\n« mergit:merge » proposera de l'autoriser.");
        }
        if (!($this->question)($explanation)) {
            throw new DeploymentException(
                "Git n'est pas autorisé à travailler dans ce dossier, qui appartient à un autre compte :\n  {$dir}\n\n"
                . 'Pour continuer, répondez oui à la question de mergit, ou utilisez le compte propriétaire du dossier.',
            );
        }

        $this->allowed[$dir] = true;
        $this->mustRun(['config', '--global', '--add', 'safe.directory', $dir], getcwd() ?: sys_get_temp_dir(), "Cet accord n'a pas pu être noté dans la configuration git de votre compte.");
    }

    /** @return string Pourquoi git refuse ce dossier, avec les deux comptes quand git les nomme (sous Windows, à partir de git 2.44). */
    public static function explainRefusal(string $dir, string $message): string
    {
        $text = "Git refuse de travailler dans ce dossier, parce qu'il appartient à un autre compte :\n  {$dir}";
        if (1 !== preg_match('/ is owned by:\s*(?<owner>.+?)\s*but the current user is:\s*(?<user>.+)/', $message, $match)) {
            return $text;
        }
        if (str_contains($match['owner'], self::ADMINISTRATORS)) {
            return "{$text}\n\nIl a été créé depuis un terminal administrateur : relancer mergit depuis un tel terminal suffit aussi.";
        }

        // « SERVEUR/alice (S-1-5-21-…) » ; avant git 2.44, seulement « 'S-1-5-21-…' », qui ne dirait rien à personne.
        $name = static fn (string $account): string => str_replace('/', '\\', trim((string) preg_replace('/\(?S-1-[\d-]+\)?/', '', $account), " '\r"));

        return '' === $name($match['owner']) ? $text : "{$text}\n\nPropriétaire : {$name($match['owner'])}. Votre compte : {$name($match['user'])}.";
    }

    /**
     * Vérifie que git acceptera de travailler dans un dossier qui n'a pas encore de dépôt, avant d'y laisser quoi que ce soit.
     *
     * Git ne se prononce que sur un dépôt : un dépôt vide y est créé, interrogé, puis retiré avant toute question. Cas concret : un
     * administrateur a créé le dossier vide de la future prod ; git y clonerait la livraison sans rien dire, puis refuserait d'y travailler.
     *
     * @throws DeploymentException
     */
    public function tryFolder(string $dir): void
    {
        // Un dépôt en place porte peut-être tout l'historique : il n'est jamais retiré, et git se prononcera dessus à la première commande.
        if (file_exists("{$dir}/.git")) {
            return;
        }

        $this->mustRun(['init', '--quiet', '--template=', '--initial-branch=main', $dir], getcwd() ?: sys_get_temp_dir(), "Création d'un dépôt git impossible : {$dir}");
        $answer = $this->launch(['rev-parse', '--git-dir'], $dir);
        (new Filesystem())->remove("{$dir}/.git");
        $this->journal?->log('info', "Dépôt d'essai retiré : {$dir}/.git");

        if (null !== self::refusedFolder($answer)) {
            $this->allow($answer);
            $this->tryFolder($dir);
        }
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
     * @param string|null $input Entrée standard.
     *
     * @return string Sortie standard de git.
     *
     * @throws DeploymentException Git a échoué.
     */
    public function mustRun(array $args, string $cwd, string $failure, array $env = [], ?string $input = null): string
    {
        $process = $this->run($args, $cwd, $env, $input);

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
        if (is_dir($dir)) {
            $this->tryFolder($dir);
        }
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
     * Vérifie que git est présent et que mergit couvre sa version : à appeler avant toute autre étape.
     *
     * Cas concret : git 3 n'ouvre plus un dépôt bare désigné par son seul chemin. Le relais passerait pour abîmé, et le message
     * conseillerait de le refaire. Une commande qui ne touche que la prod, comme un retour arrière, n'a pas à s'arrêter pour autant.
     *
     * @param bool $relay True si la commande passe par le relais.
     *
     * @return string Version détectée.
     *
     * @throws GitUnavailableException Git introuvable, trop ancien, ou trop récent pour le relais.
     */
    public function ensureSupported(bool $relay = false): string
    {
        $version = $this->version() ?? throw GitUnavailableException::notFound();

        if (version_compare($version, self::MINIMUM_VERSION, '<')) {
            throw GitUnavailableException::tooOld($version, self::MINIMUM_VERSION);
        }
        if ($relay && !self::covers($version)) {
            throw GitUnavailableException::notCovered($version, self::COVERED);
        }

        return $version;
    }

    /** @return bool True si mergit a été conçu et testé pour cette version de git. */
    public static function covers(string $version): bool { return version_compare($version, self::MINIMUM_VERSION, '>=') && version_compare($version, '3.0', '<'); }
}
