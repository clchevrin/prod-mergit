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

use Clchevrin\ProdMergit\Service\ConfigWriter;
use Clchevrin\ProdMergit\Service\MergitSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * .env.local modifié ligne à ligne, YAML des réglages généré.
 */
#[CoversClass(ConfigWriter::class)]
#[CoversClass(MergitSettings::class)]
final class ConfigWriterTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = str_replace('\\', '/', sys_get_temp_dir()) . '/prod-mergit-config-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->project);
    }

    protected function tearDown(): void { (new Filesystem())->remove($this->project); }

    public function testEnvLocalIsCreatedWhenMissing(): void
    {
        (new ConfigWriter())->writeEnv($this->project, ['MERGIT_RELAY_DIR' => 'C:\\git\\relais', 'MERGIT_TARGET_DIR' => "C:/inetpub/l'appli"]);

        self::assertSame("MERGIT_RELAY_DIR='C:/git/relais'\nMERGIT_TARGET_DIR='C:/inetpub/l'\\''appli'\n", $this->env());
    }

    public function testOnlyTheMergitLinesChangeInAnExistingEnvLocal(): void
    {
        // Fichier Windows (CRLF) : variable déjà là remplacée sur place, l'autre ajoutée à la fin.
        file_put_contents($this->project . '/.env.local', "APP_ENV=dev\r\n# base locale\r\nMERGIT_RELAY_DIR=C:/ancien\r\nDATABASE_URL=\"mysql://dev@localhost/appli\"");

        (new ConfigWriter())->writeEnv($this->project, ['MERGIT_RELAY_DIR' => 'D:/relais', 'MERGIT_TARGET_DIR' => 'D:/prod']);

        self::assertSame(
            "APP_ENV=dev\r\n# base locale\r\nMERGIT_RELAY_DIR='D:/relais'\r\nDATABASE_URL=\"mysql://dev@localhost/appli\"\r\nMERGIT_TARGET_DIR='D:/prod'\r\n",
            $this->env(),
        );
    }

    public function testAnEmptyValueIsWrittenWithoutQuotes(): void
    {
        file_put_contents($this->project . '/.env.local', "MERGIT_RELAY_DIR='C:/git/relais'\n");

        (new ConfigWriter())->writeEnv($this->project, ['MERGIT_RELAY_DIR' => '', 'MERGIT_TARGET_DIR' => '']);

        self::assertSame("MERGIT_RELAY_DIR=\nMERGIT_TARGET_DIR=\n", $this->env());
        self::assertSame('MERGIT_TARGET_DIR=', ConfigWriter::envLine('MERGIT_TARGET_DIR', ''));
        self::assertSame("MERGIT_TARGET_DIR='C:/inetpub/appli'", ConfigWriter::envLine('MERGIT_TARGET_DIR', 'C:\\inetpub\\appli'));
    }

    public function testTheSettingsFileHasACommentPerKey(): void
    {
        $settings = new MergitSettings(500 * 1024 ** 2, ['var/cache', "l'archive"], 3, ['doctrine:migrations:migrate']);

        self::assertSame(
            "# Réglages de prod-mergit, écrits par « mergit:init » (relancez-la pour les modifier).\n"
            . "prod_mergit:\n"
            . "    pack:\n"
            . "        # Taille maximale du zip (800K, 500M, 2G) ; ~ : pas de limite.\n"
            . "        max_size: '500M'\n"
            . "        # Chemins laissés hors du zip ; ils doivent être ignorés par le .gitignore.\n"
            . "        exclude:\n"
            . "            - 'var/cache'\n"
            . "            - 'l''archive'\n"
            . "    dependencies:\n"
            . "        # Versions gardées par dossier dans .mergit/deps ; ~ : toutes.\n"
            . "        keep: 3\n"
            . "    # Commandes du bin/console de la prod proposées après la fusion, chacune en [o/N].\n"
            . "    post_deploy:\n"
            . "        - 'doctrine:migrations:migrate'\n",
            ConfigWriter::renderSettings($settings),
        );
    }

    public function testEmptySettingsAreWrittenExplicitly(): void
    {
        $yaml = ConfigWriter::renderSettings(new MergitSettings());

        self::assertStringContainsString("max_size: ~\n", $yaml);
        self::assertStringContainsString("exclude: []\n", $yaml);
        self::assertStringContainsString("keep: ~\n", $yaml);
        self::assertStringContainsString("post_deploy: []\n", $yaml);
    }

    public function testSizesAreWrittenBackInTheirShortestForm(): void
    {
        self::assertSame('2G', MergitSettings::formatSize(2 * 1024 ** 3));
        self::assertSame('1536M', MergitSettings::formatSize(1536 * 1024 ** 2));
        self::assertSame('800K', MergitSettings::formatSize(800 * 1024));
        self::assertSame('1000', MergitSettings::formatSize(1000));
        self::assertNull(MergitSettings::formatSize(null));
    }

    private function env(): string { return (string) file_get_contents($this->project . '/.env.local'); }
}
