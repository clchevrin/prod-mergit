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
use Clchevrin\ProdMergit\Service\DeliveryBuilder;
use Clchevrin\ProdMergit\Service\GitRunner;
use Clchevrin\ProdMergit\Service\MergitContext;
use Clchevrin\ProdMergit\Service\ProdMerger;
use Clchevrin\ProdMergit\Service\ProdRollback;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Historique de la prod : « quelle version tourne, depuis quand, venue de quel commit de dév ? ».
 *
 * Se lance depuis B (cible : MERGIT_TARGET_DIR) ou depuis la prod elle-même. La ligne principale de la
 * prod (premiers parents) est listée du plus récent au plus ancien, chaque commit classé d'après ce
 * que mergit y a laissé :
 *   - Déploiement : commit de fusion, avec le HEAD de dév d'origine (trailer Source-HEAD) ;
 *   - Delta prod : modifications faites sur le serveur, commitées avant une fusion ou un rollback ;
 *   - Baseline : état d'une prod en service, photographié avant son premier déploiement ;
 *   - Livraison : prod installée par clone du relais (son historique est celui des livraisons).
 * Viennent ensuite les rollbacks (tags « avant-rollback-… » et « avant-annulation-… »), puis une
 * éventuelle fusion en attente d'arbitrages.
 */
#[AsCommand(
    name: 'mergit:log',
    description: 'Historique de la prod : déploiements, Delta prod, installation, rollbacks.',
)]
final class GitLogCommand extends AbstractGitCommand
{
    /** Nombre d'entrées affichées quand l'argument est omis. */
    private const DEFAULT_LIMIT = 10;

    /** Séparateur d'enregistrements de « git log » (caractère RS) : un message peut contenir des retours à la ligne. */
    private const RECORD = "\x1e";

    /**
     * @param GitRunner $runner Exécution de git.
     * @param MergitContext $context Emplacements du déploiement.
     * @param ProdMerger $merger Fusion en attente.
     */
    public function __construct(
        private readonly GitRunner $runner,
        private readonly MergitContext $context,
        private readonly ProdMerger $merger,
    ) {
        parent::__construct($context->projectDir());
    }

    /** Déclare l'argument « limit ». */
    protected function configure(): void
    {
        $this->addArgument('limit', InputArgument::OPTIONAL, "Nombre d'entrées affichées.", (string) self::DEFAULT_LIMIT);
    }

    /** @return int {@see Command::SUCCESS}, ou {@see Command::FAILURE} si la prod n'est pas un dépôt ou la limite invalide. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->initIo($input, $output);
        $this->useGit($this->runner, $output);
        $this->io->title('Historique de la prod');

        try {
            $this->runner->ensureSupported();
        } catch (GitUnavailableException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }

        $prod = $this->context->targetDir();
        $this->io->map(['prod' => $prod]);
        $this->io->newLine();

        $damage = $this->merger->damage($prod);
        if (null !== $damage) {
            $this->io->error($damage);

            return Command::FAILURE;
        }
        if ($this->context->targetIsProject() && !$this->merger->isProd($prod)) {
            $this->io->error(self::NOT_A_PROD);

            return Command::FAILURE;
        }

        $limit = $input->getArgument('limit');
        if (!\is_string($limit) || !ctype_digit($limit) || 0 === (int) $limit) {
            $this->io->error('« ' . (\is_string($limit) ? $limit : '') . " » n'est pas un nombre d'entrées valide : indiquez un entier positif.");

            return Command::FAILURE;
        }
        if (!file_exists("{$prod}/.git")) {
            $this->io->error("La prod n'est pas un dépôt git : aucun déploiement à lister.\n  {$prod}");

            return Command::FAILURE;
        }
        if (!$this->runner->run(['rev-parse', '--verify', '--quiet', 'HEAD'], $prod)->isSuccessful()) {
            $this->io->warning("La prod n'a encore aucun commit : aucun déploiement n'y a été appliqué.");

            return Command::SUCCESS;
        }

        try {
            $this->history($prod, (int) $limit);
            $this->rollbacks($prod);
        } catch (DeploymentException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }

        if ($this->merger->mergeInProgress($prod)) {
            $this->io->warning('Une fusion attend ses arbitrages : « mergit:audit » pour la boucler, « mergit:merge --abort » pour l’abandonner.');
        }

        return Command::SUCCESS;
    }

    /** @throws DeploymentException */
    private function history(string $prod, int $limit): void
    {
        $format = '%h%x00%P%x00%ct%x00%s%x00%(trailers:key=' . DeliveryBuilder::SOURCE_TRAILER . ',valueonly,separator=%x2C)%x1e';
        $output = $this->runner->mustRun(['log', '--first-parent', '-n', (string) $limit, "--format={$format}"], $prod, "Lecture de l'historique de la prod impossible.");
        $rows   = [];

        foreach (explode(self::RECORD, $output) as $record) {
            // Fins de ligne seulement : un trim() complet retirerait aussi le NUL d'un trailer vide, et le dernier champ.
            $fields = explode("\0", trim($record, "\r\n"), 5);
            if (!isset($fields[4])) {
                continue;
            }
            [$sha, $parents, $time, $subject, $source] = $fields;

            $rows[] = [
                date('d/m/Y H:i', (int) $time),
                self::kind($subject, \count(array_filter(explode(' ', $parents)))),
                $sha,
                OutputFormatter::escape($subject),
                substr(trim($source), 0, 7),
            ];
        }

        $this->io->table(['Date', 'Type', 'Commit', 'Message', 'Source (dév)'], $rows);

        $total = (int) $this->runner->mustRun(['rev-list', '--first-parent', '--count', 'HEAD'], $prod, "Lecture de l'historique de la prod impossible.");
        if ($total > $limit) {
            $this->io->detail("{$limit} entrée(s) sur {$total}. Pour tout voir : <comment>php bin/console mergit:log {$total}</comment>");
            $this->io->newLine();
        }
    }

    /** @throws DeploymentException */
    private function rollbacks(string $prod): void
    {
        $tags = $this->runner->mustRun(
            [
                'for-each-ref', '--sort=-refname', '--format=%(refname:short)%00%(objectname:short)%00%(subject)',
                'refs/tags/' . ProdRollback::TAG_PREFIX . '*', 'refs/tags/' . ProdRollback::UNDO_TAG_PREFIX . '*',
            ],
            $prod,
            'Lecture des tags de la prod impossible.',
        );
        if ('' === $tags) {
            return;
        }

        $rows = [];
        foreach (explode("\n", $tags) as $line) {
            [$tag, $sha, $subject] = explode("\0", trim($line, "\r"), 3) + ['', '', ''];
            $when   = 1 === preg_match('/(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})\d{2}$/', $tag, $m) ? "{$m[3]}/{$m[2]}/{$m[1]} {$m[4]}:{$m[5]}" : '';
            $rows[] = [$when, str_starts_with($tag, ProdRollback::TAG_PREFIX) ? 'Rollback' : 'Annulation', $tag, "{$sha} " . OutputFormatter::escape($subject)];
        }

        $this->io->stepTitle('Retours arrière (le tag garde l’état quitté):');
        $this->io->table(['Date', 'Type', 'Tag', 'État quitté'], $rows);
    }

    /** @return string Type d'un commit de la ligne principale, d'après ce que mergit y a laissé. */
    private static function kind(string $subject, int $parents): string
    {
        return match (true) {
            $parents >= 2                             => 'Déploiement',
            str_starts_with($subject, 'Delta prod')   => 'Delta prod',
            str_starts_with($subject, 'Baseline prod') => 'Baseline',
            str_starts_with($subject, 'Livraison')    => 'Livraison',
            str_starts_with($subject, 'Remise en place') => 'Remise en place',
            default                                   => 'Commit',
        };
    }
}
