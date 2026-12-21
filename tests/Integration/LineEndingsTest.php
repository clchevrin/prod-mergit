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

namespace Clchevrin\ProdMergit\Tests\Integration;

use Clchevrin\ProdMergit\Service\LineEndings;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Règle de fin de ligne du dépôt : reconnue, écrite en tête, appliquée par git.
 */
#[CoversClass(LineEndings::class)]
final class LineEndingsTest extends GitWorkspaceTestCase
{
    public function testARuleForEveryFileIsRecognisedWhateverItSays(): void
    {
        $dir = $this->workspace . '/projet';
        self::assertFalse(LineEndings::hasRule($dir), 'Pas de .gitattributes.');

        // « * -text » est aussi un choix du projet : il n'y a rien à proposer.
        foreach (['* text=auto', '* text=auto eol=lf', "*\t-text", '* eol=crlf', '*  binary', "# commentaire\n* text"] as $rule) {
            $this->writeFile($dir, '.gitattributes', "{$rule}\n");
            self::assertTrue(LineEndings::hasRule($dir), $rule);
        }
        foreach (["/tests export-ignore\n*.php text eol=lf", '# * text=auto', '*.bat text eol=crlf', '* linguist-generated'] as $rule) {
            $this->writeFile($dir, '.gitattributes', "{$rule}\n");
            self::assertFalse(LineEndings::hasRule($dir), $rule);
        }
    }

    public function testTheRuleIsWrittenOnTopSoThatTheProjectKeepsTheLastWord(): void
    {
        $dir = $this->workspace . '/projet';
        $this->filesystem->mkdir($dir);

        self::assertTrue(LineEndings::write($dir), 'Créé.');
        self::assertSame(implode("\n", LineEndings::RULES) . "\n", file_get_contents($dir . '/.gitattributes'));
        self::assertTrue(LineEndings::hasRule($dir));

        $this->writeFile($dir, '.gitattributes', "/tests export-ignore\n*.sql text eol=crlf\n");
        self::assertFalse(LineEndings::write($dir), 'Complété.');
        $content = (string) file_get_contents($dir . '/.gitattributes');
        self::assertStringStartsWith(LineEndings::RULES[0] . "\n", $content);
        self::assertStringEndsWith("*.odt   binary\n\n/tests export-ignore\n*.sql text eol=crlf\n", $content);
    }

    public function testGitStoresInLfWhateverTheWorkstationSetting(): void
    {
        // Poste réglé en « Checkout as-is, commit as-is » : sans la règle, un fichier écrit en CRLF partirait tel quel dans le dépôt.
        $dir = $this->workspace . '/projet';
        $this->initRepository($dir);
        $this->git(['config', 'core.autocrlf', 'false'], $dir);
        LineEndings::write($dir);
        $this->writeFile($dir, 'src/HomeController.php', "<?php\r\n// accueil\r\n");
        $this->writeFile($dir, 'deploy.bat', "@echo off\r\n");
        $this->commitAll($dir, 'Règle et fichiers');

        self::assertSame("<?php\n// accueil\n", $this->git(['show', 'HEAD:src/HomeController.php'], $dir)->getOutput());
        self::assertSame("@echo off\n", $this->git(['show', 'HEAD:deploy.bat'], $dir)->getOutput(), 'Dans le dépôt, tout est en LF : le .bat ne repasse en CRLF que sur le disque.');
    }
}
