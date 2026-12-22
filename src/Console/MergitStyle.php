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

namespace Clchevrin\ProdMergit\Console;

use Clchevrin\ProdMergit\Model\ConflictReport;
use Clchevrin\ProdMergit\Model\ConflictSide;
use Clchevrin\ProdMergit\Service\Journal;
use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\FormatterHelper;
use Symfony\Component\Console\Helper\ProgressIndicator;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Présentation des commandes mergit : le style de Symfony, plus celui de mergit.
 *
 * Tout ce que fait SymfonyStyle reste disponible (title(), listing(), table(), choice()…). S'y ajoutent les
 * éléments communs aux commandes : titre d'étape en vert, lignes « ✓ », « ! » et « ✗ », informations, questions à
 * réponse libre avec leur aide (field(), listField()), aperçu d'un fichier à écrire, paires « clé : valeur », listes numérotées, commandes à lancer, étape
 * sous indicateur de progression, questions « [o/N] », listes écourtées, liens vers les fichiers, conflits.
 * Les retraits sont définis ici une fois pour toutes : une commande n'écrit jamais d'espaces d'alignement.
 *
 * Deux écarts avec Symfony :
 *   - confirm() répond « non » par défaut, et d'office en mode non interactif (-n, -q, --silent) ;
 *   - error() s'affiche aussi en -q. Symfony promet pour -q « seules les erreurs s'affichent », mais ne tient
 *     la promesse que pour les exceptions qui remontent jusqu'à lui ; les commandes mergit attrapent les leurs.
 *     En -q, l'erreur part donc sur la sortie d'erreur ; seul --silent fait tout taire.
 */
final class MergitStyle extends SymfonyStyle
{
    /** Nombre maximum de lignes affichées par liste avant troncature. */
    public const MAX_LISTED = 40;

    /** Retrait d'une information sous une étape : celui du texte des lignes « ✓ », « ! » et « ✗ ». */
    private const DETAIL_INDENT = '    ';

    /** Retrait d'une commande à lancer : sous le texte d'une étape numérotée (« 2. … »), deux crans plus loin. */
    private const COMMAND_INDENT = '       ';

    /** Réponse qui vide la valeur en place ({@see self::field()}). */
    private const NONE = '-';

    /** Réponse qui affiche l'aide de la question, puis la repose ({@see self::field()}). */
    private const HELP = '?';

    /** Séparateur des listes ({@see self::listField()}). Pas la virgule : une commande peut en contenir (« app:export --types=pdf,csv »). */
    private const SEPARATOR = '|';

    /** Indicateur de progression (spinner) des étapes. */
    private readonly ProgressIndicator $progress;

    /**
     * @param InputInterface $input Entrée console, gardée pour les questions.
     * @param OutputInterface $target Sortie console, gardée pour atteindre sa sortie d'erreur en -q.
     * @param Journal|null $journal Journal où noter ce qui s'affiche et les réponses données ; null = aucun.
     */
    public function __construct(
        private readonly InputInterface $input,
        private readonly OutputInterface $target,
        private readonly ?Journal $journal = null,
    ) {
        parent::__construct($input, $target);
        $this->progress = new ProgressIndicator($target);
    }

    /** @param string|iterable<string> $messages Lignes à afficher, notées aussi dans le journal (même en -q). */
    public function writeln(string|iterable $messages, int $type = self::OUTPUT_NORMAL): void
    {
        $messages = \is_string($messages) ? [$messages] : [...$messages];
        parent::writeln($messages, $type);
        $this->record($messages);
    }

    /** @param string|iterable<string> $messages Texte à afficher, noté aussi dans le journal (même en -q). */
    public function write(string|iterable $messages, bool $newline = false, int $type = self::OUTPUT_NORMAL): void
    {
        $messages = \is_string($messages) ? [$messages] : [...$messages];
        parent::write($messages, $newline, $type);
        $this->record($messages);
    }

    /** Pose une question de Symfony (ask(), choice()…) et note la réponse dans le journal. */
    public function askQuestion(Question $question): mixed
    {
        $answer = parent::askQuestion($question);
        $this->recordAnswer($question->isHidden() ? '(masquée)' : $answer);

        return $answer;
    }

    /** Affiche en vert le titre d'une étape. */
    public function stepTitle(string $message): void { $this->writeln("<info>{$message}</info>"); }

    /** Affiche une validation (« ✓ … »). */
    public function ok(string $message): void { $this->writeln("  <info>✓</info> {$message}"); }

    /** Affiche un point d'attention (« ! … »), qui n'empêche pas de continuer. */
    public function warn(string $message): void { $this->writeln("  <comment>!</comment> {$message}"); }

    /** Affiche un point bloquant (« ✗ … »), ses lignes suivantes en retrait. La balise <error> de Symfony colorerait le fond, pas le signe. */
    public function failure(string $message): void { $this->writeln('  <fg=red>✗</> ' . str_replace("\n", "\n    ", $message)); }

    /** Affiche une information sous une étape, sans marque, alignée sur le texte des lignes ✓, ! et ✗ ; ses lignes suivantes gardent ce retrait. */
    public function detail(string $message): void { $this->writeln(self::DETAIL_INDENT . str_replace("\n", "\n" . self::DETAIL_INDENT, $message)); }

    /**
     * Affiche, en retrait, ce qui va être écrit dans un fichier, avant que l'écriture soit confirmée.
     *
     * @param list<string> $lines Lignes du fichier, telles quelles : elles sont échappées, rien n'y est interprété.
     */
    public function preview(array $lines): void { $this->writeln(array_map(static fn (string $line): string => self::DETAIL_INDENT . OutputFormatter::escape($line), $lines)); }

    /**
     * Affiche une liste numérotée (« 1. … ») ; les lignes suivantes d'un élément s'alignent sur son texte.
     *
     * @param list<string> $items
     * @param int $from Numéro du premier élément : une liste reprend ainsi après des commandes ({@see self::commands()}).
     */
    public function numbered(array $items, int $from = 1): void
    {
        foreach ($items as $index => $item) {
            $number = '  ' . ($index + $from) . '. ';
            $this->writeln($number . str_replace("\n", "\n" . str_repeat(' ', \strlen($number)), $item));
        }
    }

    /**
     * Affiche des commandes à lancer, sous une étape numérotée, leurs commentaires alignés en colonne.
     *
     * @param array<string, string> $commands Commande => commentaire ('' : aucun).
     */
    public function commands(array $commands): void
    {
        $width = max(0, ...array_map(static fn (string $command): int => mb_strlen($command), array_keys($commands)));
        foreach ($commands as $command => $comment) {
            $line = self::COMMAND_INDENT . '<comment>' . OutputFormatter::escape($command) . '</comment>';
            $this->writeln('' === $comment ? $line : $line . str_repeat(' ', $width - mb_strlen($command)) . "  # {$comment}");
        }
    }

    /**
     * Affiche une liste de paires « clé : valeur » (valeurs en vert).
     *
     * @param array<string, string> $map
     */
    public function map(array $map): void
    {
        foreach ($map as $key => $value) {
            $this->writeln("   - {$key} : <info>{$value}</info>");
        }
    }

    /** Démarre l'indicateur de progression. */
    public function startProcess(): void { $this->progress->start('Tâche en cours...'); }

    /** Fait avancer l'indicateur de progression d'un cran. */
    public function advanceProcess(): void { $this->progress->advance(); }

    /** Arrête l'indicateur de progression sur un message de fin (« échec » en cas d'erreur). */
    public function finishProcess(string $message): void
    {
        $this->progress->finish($message);
        $this->record([$message]);
    }

    /**
     * Annonce une étape, l'exécute sous l'indicateur de progression, puis affiche son résultat.
     *
     * En cas d'exception, l'indicateur est clos sur « échec » avant qu'elle ne remonte : le message
     * d'erreur s'affiche alors sous l'étape qui l'a produit.
     *
     * @template T
     *
     * @param string $title Titre de l'étape.
     * @param callable(): T $task Travail à effectuer.
     * @param callable(T): string $done Message de fin, construit à partir du résultat.
     *
     * @return T Résultat de $task.
     */
    public function step(string $title, callable $task, callable $done): mixed
    {
        $this->stepTitle($title);
        $this->startProcess();

        try {
            $result = $task();
        } catch (\Throwable $e) {
            $this->finishProcess('échec');
            $this->journal?->exception($e);

            throw $e;
        }

        $this->finishProcess($done($result));

        return $result;
    }

    /**
     * Pose une question oui/non, « [o/N] » : « non » par défaut, et d'office en mode non interactif (-n, -q).
     *
     * « o » comme « y » valent oui. Rien de ce qui modifie le relais ou la prod n'est appliqué sans cette réponse.
     *
     * @param bool $default Réponse par défaut ; « non » pour toutes les questions de mergit.
     */
    public function confirm(string $question, bool $default = false): bool
    {
        $hint   = $default ? '[O/n]' : '[o/N]';
        $answer = (new QuestionHelper())->ask($this->input, $this, new ConfirmationQuestion(" <info>{$question}</info> {$hint} ", $default, '/^[oy]/i'));
        $this->recordAnswer(true === $answer ? 'oui' : 'non');
        $this->newLine();

        return true === $answer;
    }

    /**
     * Pose une question à réponse libre, sous la même forme dans toutes les commandes : « Question (? : aide) [valeur en place]: ».
     *
     * Entrée garde la valeur en place, « - » la vide, « ? » affiche l'aide puis repose la question. Une réponse refusée
     * par $parse est redemandée avec son message. En mode non interactif, la valeur en place est gardée.
     *
     * @template T
     *
     * @param string $question Question seule : exemple et format n'y figurent pas, ils sont dans l'aide.
     * @param string|null $current Valeur en place, telle qu'on la taperait ; null s'il n'y en a pas.
     * @param string $example Réponse valable, telle qu'on la taperait.
     * @param string $format Forme attendue, en quelques mots.
     * @param callable(string): T $parse Lecture de la réponse ; lève InvalidArgumentException pour la redemander.
     * @param T $none Valeur pour « - », ou pour Entrée sans valeur en place.
     * @param string $noneMeans Ce que $none entraîne, dit dans l'aide (« pas de limite »).
     * @param array<string, string> $notes Autres lignes de l'aide : étiquette => texte.
     *
     * @return T
     *
     * @throws InvalidArgumentException En mode non interactif, valeur en place refusée par $parse.
     */
    public function field(
        string $question,
        ?string $current,
        string $example,
        string $format,
        callable $parse,
        mixed $none,
        string $noneMeans,
        array $notes = [],
    ): mixed {
        // Sans interaction, Symfony rend la valeur par défaut sans la faire lire.
        if (!$this->input->isInteractive()) {
            return null === $current ? $none : $parse($current);
        }

        $help  = ['Exemple' => $example, 'Format' => $format, ...$notes];
        $help += null === $current ? ['Entrée' => $noneMeans] : ['Entrée' => "garder {$current}", self::NONE => $noneMeans];

        while (true) {
            $result = $none;
            $answer = $this->ask($question . ' (' . self::HELP . ' : aide)', $current, static function (mixed $answer) use ($parse, $none, &$result): string {
                $text = \is_string($answer) ? trim($answer, " \t\"'") : '';
                if (self::HELP !== $text) {
                    $result = '' === $text || self::NONE === $text ? $none : $parse($text);
                }

                return $text;
            });
            if (self::HELP !== $answer) {
                return $result;
            }
            $this->help($help);
        }
    }

    /**
     * Comme {@see self::field()}, pour plusieurs valeurs séparées par « | ».
     *
     * @param list<string> $current Valeurs en place.
     * @param list<string> $examples Valeurs valables, montrées séparées comme il faut les taper.
     * @param callable(list<string>): list<string> $parse Lecture des valeurs ; lève InvalidArgumentException pour les redemander.
     * @param string $noneMeans Ce qu'une liste vide entraîne, dit dans l'aide.
     * @param array<string, string> $notes Autres lignes de l'aide : étiquette => texte.
     * @param bool $commaAllowed True si une valeur peut contenir une virgule (« app:export --types=pdf,csv »).
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException En mode non interactif, valeurs en place refusées par $parse.
     */
    public function listField(
        string $question,
        array $current,
        array $examples,
        string $format,
        callable $parse,
        string $noneMeans,
        array $notes = [],
        bool $commaAllowed = false,
    ): array {
        $separator = ' ' . self::SEPARATOR . ' ';

        return $this->field(
            $question,
            [] === $current ? null : implode($separator, $current),
            implode($separator, $examples),
            $format,
            static fn (string $answer): array => $parse(self::split($answer, $commaAllowed)),
            [],
            $noneMeans,
            ['Liste' => 'plusieurs valeurs séparées par ' . self::SEPARATOR, ...$notes],
        );
    }

    /** @param string|list<string> $message Message d'erreur, éventuellement sur plusieurs lignes ; affiché aussi en -q. */
    public function error(string|array $message): void
    {
        if (!$this->isQuiet()) {
            parent::error($message);

            return;
        }

        $lines  = explode("\n", '[ERROR] ' . implode("\n", (array) $message));
        $this->journal?->log('affiche', implode("\n", $lines));
        $output = $this->target instanceof ConsoleOutputInterface ? $this->target->getErrorOutput() : $this->target;
        // formatBlock() échappe lui-même chaque ligne : échappées ici aussi, les balises s'afficheraient précédées de « \ ».
        $output->writeln((new FormatterHelper())->formatBlock($lines, 'error', true), OutputInterface::VERBOSITY_QUIET);
    }

    /**
     * Affiche une liste à puces, écourtée au-delà de {@see self::MAX_LISTED} lignes.
     *
     * @param list<string> $items Lignes déjà mises en forme (chemins échappés).
     */
    public function shortListing(array $items): void
    {
        $this->listing($this->truncate($items));
        if (\count($items) > self::MAX_LISTED) {
            $this->journal?->log('info', 'suite de la liste écourtée à l’écran', self::plain(implode("\n", \array_slice($items, self::MAX_LISTED))));
        }
    }

    /**
     * Tronque une liste trop longue pour rester lisible en console.
     *
     * @param list<string> $items Liste à afficher.
     *
     * @return list<string> La liste, éventuellement écourtée d'une ligne de résumé.
     */
    public function truncate(array $items): array
    {
        if (\count($items) <= self::MAX_LISTED) {
            return $items;
        }

        return [...\array_slice($items, 0, self::MAX_LISTED), '… et ' . (\count($items) - self::MAX_LISTED) . ' autre(s)'];
    }

    /**
     * Libellé cliquable vers un fichier local.
     *
     * Symfony n'émet pas le lien dans le terminal de PhpStorm, qui rend de lui-même cliquable un texte
     * « chemin:ligne » : le libellé est donc toujours le chemin absolu, suivi de la ligne.
     */
    public function fileLink(string $absolutePath, string $label): string
    {
        // Chaque segment est encodé (espaces, accents), sauf la lettre de lecteur « C: ».
        $segments = array_map(
            static fn (string $segment): string => 1 === preg_match('/^[A-Za-z]:$/', $segment) ? $segment : rawurlencode($segment),
            explode('/', str_replace('\\', '/', $absolutePath)),
        );

        return '<href=file:///' . ltrim(implode('/', $segments), '/') . '>' . OutputFormatter::escape($label) . '</>';
    }

    /**
     * Une ligne par fichier en conflit, avec ce qu'il demande.
     *
     * @param bool $clickable True pour une fusion réelle : chaque marqueur est désigné par « chemin absolu:ligne »,
     *                        lien vers le fichier ; false pour une simulation, où rien n'est encore écrit sur le disque.
     *
     * @return list<string>
     */
    public function conflictLines(ConflictReport $report, bool $clickable): array
    {
        $lines = [];

        foreach ($report->markers as $conflict) {
            $where   = $clickable ? $this->fileLink($conflict->absolutePath, $conflict->location()) : OutputFormatter::escape($conflict->path);
            $lines[] = "{$where} — {$conflict->count} bloc(s) à arbitrer";
        }
        foreach ($report->deletions as $conflict) {
            $lines[] = OutputFormatter::escape($conflict->path) . (ConflictSide::Dev === $conflict->deletedIn
                ? ' — supprimé en dév, modifié en prod'
                : ' — supprimé en prod, modifié en dév');
        }
        foreach ($report->binaries as $path) {
            $lines[] = OutputFormatter::escape($path) . ' — modifié des deux côtés, sans fusion ligne à ligne possible : une version à choisir';
        }
        foreach ($report->renames as $conflict) {
            $lines[] = OutputFormatter::escape("{$conflict->from} — renommé des deux côtés, {$conflict->inProd} en prod et {$conflict->inDev} en dév : un nom à choisir");
        }

        return $lines;
    }

    /**
     * Note dans le journal ce qui vient de s'afficher, sans mise en forme, lignes vides ni soulignement des titres.
     *
     * @param array<string> $messages
     */
    private function record(array $messages): void
    {
        if (null === $this->journal) {
            return;
        }
        foreach ($messages as $message) {
            $text = trim(self::plain($message), "\r\n");
            if ('' !== trim($text, " =-\r\n")) {
                $this->journal->log('affiche', rtrim($text));
            }
        }
    }

    private function recordAnswer(mixed $answer): void
    {
        $text = \is_scalar($answer) ? (string) $answer : implode(', ', array_filter((array) $answer, \is_scalar(...)));
        $this->journal?->log('réponse', ('' === $text ? '(vide)' : $text) . ($this->input->isInteractive() ? '' : ' — par défaut, sans question (mode non interactif)'));
    }

    /** @return string Texte sans ses balises de couleur. */
    private static function plain(string $message): string { return (new OutputFormatter())->format($message) ?? ''; }

    /**
     * Affiche en gris l'aide d'une question, les textes alignés en colonne après leur étiquette.
     *
     * @param array<string, string> $help Étiquette (« Exemple », « Format »…) => texte, affiché tel quel.
     */
    private function help(array $help): void
    {
        $width = max(0, ...array_map(static fn (string $label): int => mb_strlen($label), array_keys($help)));
        foreach ($help as $label => $text) {
            $line = $label . str_repeat(' ', $width - mb_strlen($label)) . " : {$text}";
            $this->writeln(self::DETAIL_INDENT . '<fg=gray>' . OutputFormatter::escape($line) . '</>');
        }
    }

    /**
     * Découpe une réponse en valeurs, en refusant une virgule mise à la place du séparateur.
     *
     * Cas concret : « var/cache,var/log » serait lu comme un seul chemin, qui n'existe pas, sans un mot. Là où une
     * valeur peut contenir une virgule, seule une virgule suivie d'un espace est prise pour une erreur.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    private static function split(string $answer, bool $commaAllowed): array
    {
        if (1 === preg_match($commaAllowed ? '/,\s/' : '/,/', $answer)) {
            throw new InvalidArgumentException('Séparez les valeurs par « ' . self::SEPARATOR . ' », pas par une virgule (« ' . self::HELP . ' » pour un exemple).');
        }

        return array_values(array_filter(array_map(trim(...), explode(self::SEPARATOR, $answer)), static fn (string $value): bool => '' !== $value));
    }
}
