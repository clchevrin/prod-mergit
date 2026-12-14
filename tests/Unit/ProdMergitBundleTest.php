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

use Clchevrin\ProdMergit\ProdMergitBundle;
use Clchevrin\ProdMergit\Service\MergitSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * config/packages/prod_mergit.yaml : valeurs par défaut, lecture, refus, et passage aux services.
 */
#[CoversClass(ProdMergitBundle::class)]
final class ProdMergitBundleTest extends TestCase
{
    public function testWithoutConfigurationNothingIsLimitedNorExcluded(): void
    {
        self::assertSame([null, [], null, []], $this->settingsArguments([]));
    }

    public function testTheProjectSettingsReachMergitSettings(): void
    {
        $arguments = $this->settingsArguments([
            'pack'         => ['max_size' => '500M', 'exclude' => ['var\\cache', './.env.local']],
            'dependencies' => ['keep' => 3],
            'post_deploy'  => ['doctrine:migrations:migrate'],
        ]);

        self::assertSame([500 * 1024 ** 2, ['var/cache', '.env.local'], 3, ['doctrine:migrations:migrate']], $arguments);
    }

    public function testAProtectedPathIsRefusedWhenTheContainerIsBuilt(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('recouvre vendor/');

        $this->settingsArguments(['pack' => ['exclude' => ['vendor']]]);
    }

    public function testKeepingNoVersionAtAllIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->settingsArguments(['dependencies' => ['keep' => 0]]);
    }

    /**
     * Charge l'extension du bundle comme le ferait le noyau, puis lit les arguments de MergitSettings.
     *
     * @param array<string, mixed> $config Contenu de la clé « prod_mergit ».
     *
     * @return array<int|string, mixed>
     */
    private function settingsArguments(array $config): array
    {
        $extension = (new ProdMergitBundle())->getContainerExtension();
        self::assertNotNull($extension);
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension->load([$config], $container);

        return $container->getDefinition(MergitSettings::class)->getArguments();
    }
}
