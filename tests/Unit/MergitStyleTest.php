<?php

/*
 * Ce fichier fait partie du paquet prod-mergit.
 *
 * Copyright (c) 2026 Communauté d'agglomération du Saint-Quentinois
 *
 * Licensed under the EUPL
 *
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Clchevrin\ProdMergit\Tests\Unit;

use Clchevrin\ProdMergit\Console\MergitStyle;
use Clchevrin\ProdMergit\Model\ConflictReport;
use Clchevrin\ProdMergit\Model\ConflictSide;
use Clchevrin\ProdMergit\Model\DeletionConflict;
use Clchevrin\ProdMergit\Model\MarkerConflict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * Style des commandes mergit : lignes d'étape, questions [o/N], listes, liens, conflits, erreurs selon la verbosité.
 */
#[CoversClass(MergitStyle::class)]
final class MergitStyleTest extends TestCase
{
    private BufferedOutput $output;

    protected function setUp(): void
    {
        $this->output = new BufferedOutput();
    }

    // --- Lignes d'étape ------------------------------------------------------------

    public function testStepLinesKeepTheirMarks(): void
    {
        $io = $this->style();
        $io->stepTitle('Prod:');
        $io->ok('git 2.45');
        $io->warn('modifications non commitées');
        $io->failure("relais introuvable\nvérifiez MERGIT_RELAY_DIR");
        $io->map(['prod' => 'C:/inetpub/app']);

        self::assertSame(
            "Prod:\n  ✓ git 2.45\n  ! modifications non commitées\n  ✗ relais introuvable\n    vérifiez MERGIT_RELAY_DIR\n   - prod : C:/inetpub/app\n",
            $this->display(),
        );
    }

    public function testMarksColourTheSignNotItsBackground(): void
    {
        $this->output->setDecorated(true);
        $io = $this->style();
        $io->ok('git');
        $io->warn('modifications');
        $io->failure('relais');

        self::assertSame("  \e[32m✓\e[39m git\n  \e[33m!\e[39m modifications\n  \e[31m✗\e[39m relais\n", $this->display());
    }

    public function testDetailsAndPreviewsAreAlignedByTheStyle(): void
    {
        $io = $this->style();
        $io->ok('prod en service');
        $io->detail("nouvelle prod — le dossier n'existe pas\nVérifiez le chemin.");
        $io->preview(["MERGIT_RELAY_DIR='C:/git/relais'", 'exclude: <var/cache>']);

        self::assertSame(
            "  ✓ prod en service\n"
            . "    nouvelle prod — le dossier n'existe pas\n    Vérifiez le chemin.\n"
            . "    MERGIT_RELAY_DIR='C:/git/relais'\n    exclude: <var/cache>\n",
            $this->display(),
            'Le texte d’une information est aligné sur celui de « ✓ » ; un aperçu de fichier n’interprète aucune balise.',
        );
    }

    public function testNumberedStepsAndCommandsLineUp(): void
    {
        $io = $this->style();
        $io->numbered(['déposer le zip', "renseigner le .env.local\npuis :"]);
        $io->commands([
            'php bin/console mergit:check'           => 'configuration',
            'php bin/console mergit:merge --dry-run' => 'simulation',
            'php bin/console mergit:audit'           => '',
        ]);

        self::assertSame(
            "  1. déposer le zip\n"
            . "  2. renseigner le .env.local\n"
            . "     puis :\n"
            . "       php bin/console mergit:check            # configuration\n"
            . "       php bin/console mergit:merge --dry-run  # simulation\n"
            . "       php bin/console mergit:audit\n",
            $this->display(),
            'Les commandes s’alignent deux crans sous le texte des étapes ; les commentaires, en colonne.',
        );
    }

    public function testStepReturnsTheResultAndClosesOnFailure(): void
    {
        $io = $this->style();

        self::assertSame(3, $io->step('Calcul:', static fn (): int => 3, static fn (int $n): string => "{$n} trouvé(s)"));
        self::assertStringContainsString('3 trouvé(s)', $this->output->fetch());

        $failing = static function (): int {
            throw new \RuntimeException('git a échoué');
        };
        try {
            $io->step('Échec:', $failing, static fn (int $n): string => 'jamais');
        } catch (\RuntimeException $e) {
            self::assertSame('git a échoué', $e->getMessage());
        }
        self::assertStringContainsString('échec', $this->output->fetch(), 'L’indicateur est clos avant que l’erreur ne remonte.');
    }

    // --- Questions [o/N] ---------------------------------------------------------------

    public function testConfirmSaysNoWithoutInteraction(): void
    {
        $input = new ArrayInput([]);
        $input->setInteractive(false);

        // Symfony ne pose même pas la question : la réponse par défaut s'applique d'office.
        self::assertFalse((new MergitStyle($input, $this->output))->confirm('Lancer la fusion ?'));
    }

    public function testConfirmAcceptsOAsYes(): void
    {
        self::assertTrue($this->answering("o\n")->confirm('Copier vendor/ dans la prod ?'));
        self::assertStringContainsString('Copier vendor/ dans la prod ? [o/N]', $this->output->fetch());
        self::assertFalse($this->answering("\n")->confirm('Vider le cache ?'), 'Entrée seule : non.');
        self::assertFalse($this->answering("n\n")->confirm('Vider le cache ?'));
    }

    // --- Questions à réponse libre -------------------------------------------------------

    public function testAFieldKeepsEmptiesOrReplacesTheCurrentValue(): void
    {
        self::assertSame(2, $this->askSize($this->answering("\n"), '2'), 'Entrée garde la valeur en place.');
        self::assertNull($this->askSize($this->answering("-\n"), '2'), '« - » la vide.');
        self::assertNull($this->askSize($this->answering("\n"), null), 'Entrée sans valeur en place : aucune.');
        self::assertSame(5, $this->askSize($this->answering("zéro\n5\n"), '2'), 'Une réponse refusée est redemandée.');
        self::assertStringContainsString('Un nombre est attendu.', $this->output->fetch());
    }

    public function testAQuestionMarkShowsTheHelpThenAsksAgain(): void
    {
        self::assertSame(7, $this->askSize($this->answering("?\n7\n"), '2'));

        $display = $this->display();
        self::assertSame(2, substr_count($display, 'Taille (? : aide) [2]:'));
        self::assertStringContainsString(
            "    Exemple : 3\n    Format  : un <nombre>\n    Note    : en Mo\n    Entrée  : garder 2\n    -       : pas de limite\n",
            $display,
            'L’aide aligne ses textes et n’interprète aucune balise.',
        );
    }

    public function testWithoutInteractionAFieldKeepsTheCurrentValue(): void
    {
        $input = new ArrayInput([]);
        $input->setInteractive(false);
        $io = new MergitStyle($input, $this->output);

        self::assertSame(2, $this->askSize($io, '2'));
        self::assertNull($this->askSize($io, null));
        self::assertSame(['a', 'b'], $this->askNames($io, ['a', 'b']));
    }

    public function testAListFieldIsSeparatedByPipes(): void
    {
        self::assertSame(['a', 'b'], $this->askNames($this->answering("\n"), ['a', 'b']), 'Entrée garde la liste en place.');
        self::assertStringContainsString('Noms (? : aide) [a | b]:', $this->output->fetch());
        self::assertSame([], $this->askNames($this->answering("-\n"), ['a', 'b']));
        self::assertSame(['c', 'd'], $this->askNames($this->answering("c,d\nc | | d\n"), []), 'Virgule refusée, valeur vide ignorée.');
        self::assertStringContainsString('Séparez les valeurs par « | »', $this->output->fetch());
        self::assertSame(['c,d', 'e'], $this->askNames($this->answering("c, d\nc,d | e\n"), [], commaAllowed: true), 'Seule une virgule suivie d’un espace est refusée.');
    }

    // --- Listes, liens, conflits -------------------------------------------------------

    public function testTruncateKeepsShortListsAndSummarisesLongOnes(): void
    {
        $io   = $this->style();
        $long = array_map(static fn (int $n): string => "src/Fichier{$n}.php", range(1, 45));

        self::assertSame(['a', 'b'], $io->truncate(['a', 'b']));
        self::assertCount(41, $io->truncate($long));
        self::assertSame('… et 5 autre(s)', $io->truncate($long)[40]);

        $io->shortListing($long);
        $display = $this->output->fetch();
        self::assertStringContainsString('* src/Fichier40.php', $display);
        self::assertStringNotContainsString('src/Fichier41.php', $display);
        self::assertStringContainsString('* … et 5 autre(s)', $display);
    }

    public function testFileLinkEncodesSpacesAndAccentsButKeepsTheDriveLetter(): void
    {
        $path = 'C:/inetpub/app/templates/Récap été.html.twig';

        self::assertSame(
            "<href=file:///C:/inetpub/app/templates/R%C3%A9cap%20%C3%A9t%C3%A9.html.twig>{$path}:12</>",
            $this->style()->fileLink($path, "{$path}:12"),
        );
    }

    public function testConflictLinesTellWhatEachFileNeeds(): void
    {
        $report = new ConflictReport(
            [new MarkerConflict('src/App.php', 'C:/prod/src/App.php', 12, 2)],
            [new DeletionConflict('src/Export.php', ConflictSide::Dev), new DeletionConflict('src/Rapport.php', ConflictSide::Prod)],
            ['public/logo.png'],
        );
        $io = $this->style();

        self::assertSame(
            [
                'src/App.php — 2 bloc(s) à arbitrer',
                'src/Export.php — supprimé en dév, modifié en prod',
                'src/Rapport.php — supprimé en prod, modifié en dév',
                'public/logo.png — modifié des deux côtés, sans fusion ligne à ligne possible : une version à choisir',
            ],
            $io->conflictLines($report, clickable: false),
        );
        self::assertSame(
            '<href=file:///C:/prod/src/App.php>C:/prod/src/App.php:12</> — 2 bloc(s) à arbitrer',
            $io->conflictLines($report, clickable: true)[0],
        );
    }

    // --- Erreurs selon la verbosité ----------------------------------------------------

    public function testAnErrorIsShownAsUsualInNormalMode(): void
    {
        $this->style()->error('Archive trop grosse.');

        self::assertStringContainsString('[ERROR] Archive trop grosse.', $this->output->fetch());
    }

    public function testQuietKeepsTheErrorsAndOnlyThem(): void
    {
        $this->output->setVerbosity(OutputInterface::VERBOSITY_QUIET);
        $io = $this->style();

        $io->title('Archive de transfert du projet');
        $io->ok('git 2.45');
        $io->success('Archive prête.');
        $io->error("Archive trop grosse.\nElle a été supprimée.");

        $display = $this->output->fetch();
        self::assertStringContainsString('[ERROR] Archive trop grosse.', $display);
        self::assertStringContainsString('Elle a été supprimée.', $display);
        self::assertStringNotContainsString('Archive prête', $display);
        self::assertStringNotContainsString('git 2.45', $display);
        self::assertStringNotContainsString('Archive de transfert', $display);
    }

    public function testInQuietModeTheErrorGoesToTheErrorOutput(): void
    {
        $stderr  = new StreamOutput(fopen('php://memory', 'w+') ?: throw new \RuntimeException('php://memory indisponible.'));
        $console = new ConsoleOutput();
        $console->setErrorOutput($stderr);
        $console->setVerbosity(OutputInterface::VERBOSITY_QUIET);

        (new MergitStyle(new ArrayInput([]), $console))->error('Taille illisible : « 12X ».');

        rewind($stderr->getStream());
        self::assertStringContainsString('[ERROR] Taille illisible : « 12X ».', (string) stream_get_contents($stderr->getStream()));
    }

    public function testSilentSilencesEvenTheErrors(): void
    {
        $this->output->setVerbosity(OutputInterface::VERBOSITY_SILENT);
        $this->style()->error('Archive trop grosse.');

        self::assertSame('', $this->output->fetch());
    }

    public function testFormattingTagsInAQuietErrorAreNotInterpreted(): void
    {
        $this->output->setVerbosity(OutputInterface::VERBOSITY_QUIET);
        $this->style()->error('Chemin <info>refusé</info>');

        self::assertStringContainsString('Chemin <info>refusé</info>', $this->output->fetch());
    }

    // -------------------------------------------------------------------------------

    private function style(): MergitStyle { return new MergitStyle(new ArrayInput([]), $this->output); }

    /** @return string Sortie sans mise en forme, fins de ligne « \n » quel que soit le système. */
    private function display(): string { return str_replace(\PHP_EOL, "\n", $this->output->fetch()); }

    /** Pose une question dont la réponse est un nombre. */
    private function askSize(MergitStyle $io, ?string $current): ?int
    {
        return $io->field(
            'Taille',
            current: $current,
            example: '3',
            format: 'un <nombre>',
            parse: static fn (string $text): int => ctype_digit($text) ? (int) $text : throw new \InvalidArgumentException('Un nombre est attendu.'),
            none: null,
            noneMeans: 'pas de limite',
            notes: ['Note' => 'en Mo'],
        );
    }

    /**
     * Pose une question dont la réponse est une liste.
     *
     * @param list<string> $current
     *
     * @return list<string>
     */
    private function askNames(MergitStyle $io, array $current, bool $commaAllowed = false): array
    {
        return $io->listField('Noms', $current, ['a', 'b'], 'un nom', static fn (array $names): array => $names, 'aucun', commaAllowed: $commaAllowed);
    }

    /** @return MergitStyle Style dont l'entrée interactive répond $answer. */
    private function answering(string $answer): MergitStyle
    {
        $stream = fopen('php://memory', 'w+') ?: throw new \RuntimeException('php://memory indisponible.');
        fwrite($stream, $answer);
        rewind($stream);

        $input = new ArrayInput([]);
        $input->setStream($stream);
        $input->setInteractive(true);

        return new MergitStyle($input, $this->output);
    }
}
