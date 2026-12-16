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

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * Journal d'une exécution : un fichier par commande lancée, retrouvé par son code (« 7F3A2C »).
 *
 * Il garde ce que l'écran ne montre pas : chaque commande git avec son code retour et sa sortie, les réponses aux
 * questions, les avertissements PHP (même masqués par « @ »), la trace des erreurs et, après un échec, l'état des dépôts.
 * Cas concret : une fusion échoue sur « nothing to commit ». Relancer en -vv n'apprend rien, la première tentative
 * ayant déjà modifié l'index ; le journal, lui, a gardé ce que « git status » répondait à ce moment-là.
 *
 * Les fichiers sont dans var/log/mergit/ du dossier d'où la commande est lancée. Un .gitignore y est déposé : ils ne
 * sont jamais livrés, même si le projet n'ignore pas var/. Chaque ligne est écrite aussitôt : si PHP s'arrête net, ce qui
 * précède est gardé, et la ligne « fin » manque. Un journal impossible à écrire n'empêche jamais la commande de tourner.
 */
final class Journal
{
    /** Dossier des journaux, dans celui des logs de l'application. */
    public const DIR = 'mergit';

    /** Nombre de journaux gardés, les plus récents. */
    public const KEEP = 50;

    /** Caractères d'un code : ni 0 ni O, ni 1, I ou L, qui se confondent à la lecture ou au téléphone. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const CODE_LENGTH = 6;

    /** Lignes gardées au début et à la fin d'une sortie trop longue. */
    private const HEAD = 150;
    private const TAIL = 50;

    /** Longueur maximale d'une ligne : une sortie « -z » de git tient sur une seule. */
    private const LINE_LENGTH = 4000;

    private ?string $path = null;
    private ?string $code = null;
    private bool $open = false;
    private bool $writing = false;
    private float $startedAt = 0.0;

    /** @param string $logsDir Dossier des logs de l'application (var/log). */
    public function __construct(#[Autowire('%kernel.logs_dir%')] private readonly string $logsDir) {}

    /**
     * Ouvre le journal d'une commande et y note son contexte.
     *
     * @param string $command Nom de la commande (« mergit:merge »).
     * @param array<string, string> $context Étiquette => valeur.
     */
    public function start(string $command, array $context): void
    {
        $this->path = $this->code = null;
        $dir        = rtrim(str_replace('\\', '/', $this->logsDir), '/') . '/' . self::DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            return;
        }
        if (!is_file("{$dir}/.gitignore")) {
            @file_put_contents("{$dir}/.gitignore", "*\n");
        }
        self::prune($dir);

        $code = self::newCode();
        $name = trim((string) preg_replace('/[^a-z]+/', '-', strtolower(str_replace('mergit:', '', $command))), '-') ?: 'commande';
        $path = "{$dir}/" . date('Y-m-d_His') . "_{$name}_{$code}.log";
        if (false === @file_put_contents($path, '')) {
            return;
        }

        $this->path      = $path;
        $this->code      = $code;
        $this->open      = true;
        $this->startedAt = microtime(true);
        $this->listenToPhp();
        $this->log('début', "{$command} — journal {$code}, " . date('c'));
        foreach ($context as $label => $value) {
            $this->log('contexte', "{$label} : {$value}");
        }
    }

    /** @return bool True entre start() et finish(), si le fichier a pu être créé. */
    public function isOpen(): bool { return $this->open; }

    /** @return string|null Code du dernier journal ouvert, null s'il n'a pas pu l'être. */
    public function code(): ?string { return $this->code; }

    /** @return string|null Fichier du dernier journal ouvert, null s'il n'a pas pu l'être. */
    public function path(): ?string { return $this->path; }

    /**
     * Ajoute une entrée ; sans journal ouvert, ne fait rien.
     *
     * @param string $channel Origine : git, console, affiche, réponse, info, php, erreur…
     * @param string $message Une ligne, ou plusieurs (les suivantes sont mises en retrait).
     * @param string $detail Sortie complète, en retrait ; écourtée au milieu si elle est trop longue.
     */
    public function log(string $channel, string $message, string $detail = ''): void
    {
        if (!$this->open || $this->writing) {
            return;
        }

        $lines = explode("\n", self::clean($message));
        $entry = (new \DateTimeImmutable())->format('H:i:s.v') . ' ' . $channel . str_repeat(' ', max(0, 9 - mb_strlen($channel))) . array_shift($lines) . "\n";
        if ('' !== trim($detail)) {
            $lines = [...$lines, ...explode("\n", rtrim(self::clean($detail)))];
        }
        foreach (self::shorten($lines) as $line) {
            $entry .= "             | {$line}\n";
        }

        // Le drapeau évite une boucle : un échec d'écriture déclenche un avertissement PHP, que le journal voudrait noter.
        $this->writing = true;
        $written       = @file_put_contents((string) $this->path, $entry, \FILE_APPEND);
        $this->writing = false;
        if (false === $written) {
            $this->close();
        }
    }

    /**
     * Note une commande externe terminée : code retour, durée, dossier, sorties.
     *
     * @param string $channel « git » ou « console ».
     * @param list<string> $command Commande telle que lancée.
     * @param float $startedAt Heure de lancement (microtime).
     */
    public function process(string $channel, array $command, string $cwd, Process $process, float $startedAt): void
    {
        if (!$this->open) {
            return;
        }

        $line   = implode(' ', array_map(static fn (string $arg): string => '' === $arg || 1 === preg_match('/[\s"]/', $arg) ? "\"{$arg}\"" : $arg, $command));
        $errors = rtrim($process->getErrorOutput());
        $this->log(
            $channel,
            sprintf('[code %s, %d ms] %s   (dans %s)', $process->getExitCode() ?? '?', (microtime(true) - $startedAt) * 1000, $line, $cwd),
            ltrim(rtrim($process->getOutput()) . ('' === $errors ? '' : "\n[sortie d'erreur]\n{$errors}"), "\n"),
        );
    }

    /** Note une erreur avec sa trace, et celles qui l'ont provoquée. */
    public function exception(\Throwable $error): void
    {
        for ($current = $error; null !== $current; $current = $current->getPrevious()) {
            $this->log('erreur', $current::class . " ({$current->getFile()}:{$current->getLine()})", "{$current->getMessage()}\n{$current->getTraceAsString()}");
        }
    }

    /** Clôt le journal ; code() et path() restent lisibles pour l'annoncer. */
    public function finish(int $status): void
    {
        $this->log('fin', sprintf('code retour %d, %.1f s, mémoire %.0f Mo', $status, microtime(true) - $this->startedAt, memory_get_peak_usage(true) / 1048576));
        $this->close();
    }

    private function close(): void
    {
        if ($this->open) {
            $this->open = false;
            restore_error_handler();
        }
    }

    /**
     * Note les avertissements PHP, y compris ceux que « @ » masque, puis laisse faire le gestionnaire en place.
     *
     * Cas concret : vendor/ ne peut pas être renommé. Le code le voit et l'explique, mais la raison donnée par
     * Windows (« Accès refusé », « Le fichier est utilisé par un autre processus ») n'est que dans l'avertissement.
     */
    private function listenToPhp(): void
    {
        $previous = null;
        $previous = set_error_handler(function (int $level, string $message, string $file = '', int $line = 0) use (&$previous): bool {
            if (0 === ($level & (\E_DEPRECATED | \E_USER_DEPRECATED))) {
                $this->log('php', "{$message} ({$file}:{$line})");
            }

            return \is_callable($previous) && false !== $previous($level, $message, $file, $line);
        });
    }

    /** Ne garde que les journaux les plus récents, en comptant celui qui va être créé. */
    private static function prune(string $dir): void
    {
        $names = array_filter(
            scandir($dir, \SCANDIR_SORT_DESCENDING) ?: [],
            static fn (string $name): bool => 1 === preg_match('/^\d{4}-\d{2}-\d{2}_\d{6}_[a-z-]+_[2-9A-Z]{' . self::CODE_LENGTH . '}\.log$/', $name),
        );
        foreach (\array_slice(array_values($names), self::KEEP - 1) as $name) {
            @unlink("{$dir}/{$name}");
        }
    }

    private static function newCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; ++$i) {
            $code .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    /**
     * Texte lisible et sans secret : couleurs retirées, NUL visibles, mots de passe masqués.
     *
     * Sont masqués les identifiants d'une URL (« mysql://user:secret@serveur ») et la valeur d'une variable dont le
     * nom annonce un secret (« APP_SECRET=… »). Un secret affiché autrement par une commande post_deploy y resterait.
     */
    private static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ' ␀ '], mb_scrub($text, 'UTF-8'));

        return (string) preg_replace(
            ['/\e\[[\d;]*[A-Za-z]/', '#(://)[^/@\s]+@#', '/\b(\w*(?:PASSWORD|PASSWD|SECRET|TOKEN|API_?KEY)\w*)\s*=\s*\S+/i'],
            ['', '$1***@', '$1=***'],
            $text,
        );
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string> Début et fin d'une longue liste de lignes : une erreur est souvent dans les dernières.
     */
    private static function shorten(array $lines): array
    {
        $omitted = \count($lines) - self::HEAD - self::TAIL;
        if ($omitted > 0) {
            $lines = [...\array_slice($lines, 0, self::HEAD), "… {$omitted} ligne(s) omise(s) …", ...\array_slice($lines, -self::TAIL)];
        }

        return array_map(static fn (string $line): string => mb_strlen($line) > self::LINE_LENGTH ? mb_substr($line, 0, self::LINE_LENGTH) . ' … (écourtée)' : $line, $lines);
    }
}
