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

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

/**
 * Déploiement « air-gapped » — fabrication de l'archive de transfert.
 *
 * Pourquoi cette commande
 * -----------------------
 * Tout le flux suppose que le dossier du projet a d'abord été transporté sur le
 * serveur : c'est là que le dépôt relais est créé, puis fusionné dans la production.
 * Or ce transport était la seule étape laissée à l'explorateur de fichiers, avec
 * les erreurs que cela suppose — un dossier oublié, une sélection incomplète, un
 * zip fait depuis le mauvais niveau.
 *
 * Structure de l'archive
 * ----------------------
 * L'archive contient le dossier du projet LUI-MÊME, pas son contenu en vrac :
 *
 *     monprojet-20260804-153012.zip
 *       └── monprojet/
 *             ├── src/
 *             ├── vendor/
 *             └── ...
 *
 * Une fois décompressée sur le serveur, on obtient donc un dossier « monprojet »
 * propre, et non une centaine d'entrées déversées à l'endroit où l'on se trouvait.
 *
 * Contenu
 * -------
 * Tout est embarqué, sans exception : le code, « vendor/ », « node_modules/ » et
 * « .git ». Le .git a son importance — c'est lui qui permet à « mergit:push », lancé
 * depuis le dossier décompressé, de repartir de l'historique existant au lieu d'en
 * recréer un neuf à chaque transfert (ce qui obligerait ensuite chaque fusion à
 * accepter des histoires non liées).
 *
 * Deux exceptions, et elles sont volontaires : les liens symboliques (ils feraient
 * boucler le parcours, et leur cible n'a pas de sens sur une autre machine) et les
 * archives déjà produites par cette commande, qui autrement grossiraient à chaque
 * passage. Les unes comme les autres sont annoncées en fin d'exécution.
 *
 * Verbosité
 * ---------
 *   - normal : le récapitulatif (nombre de fichiers, taille, chemin de l'archive) ;
 *   - `-v`   : affiche en plus les éléments écartés, un par un.
 */
#[AsCommand(
    name: 'mergit:pack',
    description: "Archive le projet entier dans un zip prêt à être transporté sur le serveur.",
)]
final class GitPackCommand extends AbstractGitCommand
{
    /**
     * Nombre de fichiers ajoutés entre deux écritures sur disque.
     *
     * ZipArchive garde un descripteur ouvert par fichier ajouté jusqu'à la fermeture
     * de l'archive : sur un projet contenant « node_modules/ », on dépasserait très
     * vite la limite du système. On ferme donc l'archive périodiquement pour libérer
     * les descripteurs, puis on la rouvre en ajout.
     */
    private const FLUSH_EVERY = 2000;

    /** Nombre maximum d'éléments écartés affichés avant troncature. */
    private const MAX_SKIPPED = 20;

    /**
     * Déclare l'argument « destination ».
     */
    protected function configure(): void
    {
        $this->addArgument(
            'destination',
            InputArgument::OPTIONAL,
            "Dossier de sortie, ou chemin complet du .zip (par défaut : la racine du projet).",
        );
    }

    /**
     * Construit l'archive de transfert du projet.
     *
     * @param InputInterface  $input  Entrée console (argument « destination »).
     * @param OutputInterface $output Sortie console.
     *
     * @return int {@see Command::SUCCESS} ou {@see Command::FAILURE}.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->initIo($input, $output);
        $io->title('Archive de transfert du projet');

        if (!class_exists(ZipArchive::class)) {
            $io->error("L'extension PHP « zip » est requise pour créer l'archive. Activez « extension=zip » dans le php.ini, puis relancez.");

            return Command::FAILURE;
        }

        $root = rtrim(str_replace('\\', '/', $this->projectDir), '/');
        $rootName = basename($root);

        // --- Étape 1 : où écrire l'archive ? -------------------------------------
        $this->doSomethingTitle('Destination:');
        $this->startProcess();
        $archivePath = $this->resolveArchivePath($input->getArgument('destination'), $root, $rootName);

        try {
            (new Filesystem())->mkdir(\dirname($archivePath));
        } catch (\Throwable $e) {
            $this->finishProcess('');
            $io->error("Impossible de créer le dossier de destination : " . $e->getMessage());

            return Command::FAILURE;
        }
        $this->finishProcess($archivePath);

        // --- Étape 2 : parcours du projet. ---------------------------------------
        $this->doSomethingTitle('Inventaire du projet:');
        $this->startProcess();
        $scan = $this->scan($root, $rootName, $archivePath);
        $this->finishProcess(
            count($scan['files']) . ' fichier(s), ' . count($scan['dirs']) . ' dossier(s)',
        );

        if ([] === $scan['files'] && [] === $scan['dirs']) {
            $io->error("Le projet ne contient aucun fichier à archiver : {$root}");

            return Command::FAILURE;
        }

        // --- Étape 3 : construction de l'archive. --------------------------------
        $this->doSomethingTitle('Compression:');
        $this->startProcess();

        $zip  = new ZipArchive();
        $code = $zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if (true !== $code) {
            $this->finishProcess('');
            $io->error("Impossible de créer l'archive « {$archivePath} » (code ZipArchive : {$code}).");

            return Command::FAILURE;
        }

        // Le dossier du projet est la racine de l'archive : tout est préfixé par lui.
        $zip->addEmptyDir($rootName);
        foreach ($scan['dirs'] as $relative) {
            $zip->addEmptyDir($rootName . '/' . $relative);
        }

        $added = 0;
        foreach ($scan['files'] as $relative) {
            if (!$zip->addFile($root . '/' . $relative, $rootName . '/' . $relative)) {
                $zip->close();
                @unlink($archivePath);
                $this->finishProcess('');
                $io->error("Échec de l'ajout de « {$relative} » à l'archive. Archive incomplète supprimée.");

                return Command::FAILURE;
            }

            // Écriture périodique : sans elle, les descripteurs de fichiers s'accumulent.
            if (0 === ++$added % self::FLUSH_EVERY) {
                if (!$zip->close() || true !== $zip->open($archivePath)) {
                    @unlink($archivePath);
                    $this->finishProcess('');
                    $io->error("Échec de l'écriture de l'archive après {$added} fichier(s). Archive incomplète supprimée.");

                    return Command::FAILURE;
                }
                $this->advanceProcess();
            }
        }

        if (!$zip->close()) {
            @unlink($archivePath);
            $this->finishProcess('');
            $io->error("Échec de la finalisation de l'archive. Archive incomplète supprimée.");

            return Command::FAILURE;
        }
        $this->finishProcess("{$added} fichier(s) compressé(s)");

        // --- Étape 4 : récapitulatif. --------------------------------------------
        clearstatcache(true, $archivePath);
        $this->ioMap([
            'archive        ' => $archivePath,
            'racine interne ' => $rootName . '/',
            'fichiers       ' => (string) $added,
            'taille         ' => $this->humanSize((int) filesize($archivePath)),
        ]);

        $this->reportSkipped($scan['links'], 'Liens symboliques ignorés (leur cible n’aurait pas de sens sur le serveur)');
        $this->reportSkipped($scan['archives'], 'Archives précédentes ignorées (elles auraient gonflé celle-ci)');

        $io->success('Archive prête à être transportée sur le serveur.');

        $this->doSomethingTitle('Étapes suivantes:');
        $io->writeln("  1. déposer « " . basename($archivePath) . " » sur le serveur et le décompresser");
        $io->newLine();

        $io->writeln("  2. depuis le dossier « {$rootName} » décompressé :");
        $io->writeln([
            '       php bin/console mergit:remote     # où en est le relais ?',
            '       php bin/console mergit:preview    # ce qui partirait',
            '       php bin/console mergit:push       # envoi vers le relais',
            '       php bin/console mergit:baseline   # seulement si la prod n’a pas encore de .git',
            '       php bin/console mergit:deps       # copie de vendor/ et node_modules/ vers la prod',
        ]);
        $io->newLine();

        $io->writeln('  3. depuis la prod :');
        $io->writeln([
            '       php bin/console mergit:check      # contrôle de l’environnement',
            '       php bin/console mergit:diff       # ce que la fusion apporterait',
            '       php bin/console mergit:merge      # application',
            '       php bin/console mergit:audit      # seulement en cas de conflit',
        ]);
        $io->newLine();

        return Command::SUCCESS;
    }

    /**
     * Détermine le chemin complet du fichier .zip à produire.
     *
     * Un argument se terminant par « .zip » est pris tel quel ; tout autre argument
     * est traité comme un dossier de sortie. Sans argument, l'archive est écrite à la
     * racine du projet.
     *
     * @param string|null $destination Valeur de l'argument « destination ».
     * @param string      $root        Racine du projet, séparateurs normalisés.
     * @param string      $rootName    Nom du dossier du projet.
     *
     * @return string Chemin absolu du fichier .zip.
     */
    private function resolveArchivePath(?string $destination, string $root, string $rootName): string
    {
        $fileName = $rootName . '-' . date('Ymd-His') . '.zip';

        if (null === $destination || '' === $destination) {
            return $root . '/' . $fileName;
        }

        $destination = rtrim(str_replace('\\', '/', $destination), '/');

        // Chemin relatif → relatif au projet, pas au répertoire courant du shell.
        if (!$this->isAbsolute($destination)) {
            $destination = $root . '/' . $destination;
        }

        return str_ends_with(strtolower($destination), '.zip')
            ? $destination
            : $destination . '/' . $fileName;
    }

    /**
     * Indique si un chemin est absolu, sous Windows comme sous Unix.
     *
     * @param string $path Chemin à tester, séparateurs déjà normalisés.
     */
    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || 1 === preg_match('#^[A-Za-z]:/#', $path);
    }

    /**
     * Parcourt le projet et classe ce qui sera archivé et ce qui sera écarté.
     *
     * @param string $root        Racine du projet, séparateurs normalisés.
     * @param string $rootName    Nom du dossier du projet, base du nom des archives.
     * @param string $archivePath Chemin de l'archive en cours de production.
     *
     * @return array{files: list<string>, dirs: list<string>, links: list<string>, archives: list<string>}
     *         Chemins relatifs à la racine du projet.
     */
    private function scan(string $root, string $rootName, string $archivePath): array
    {
        $files = $dirs = $links = $archives = [];

        // Nom des archives déjà produites par cette commande : « <projet>-<horodatage>.zip ».
        $archivePattern  = '/^' . preg_quote($rootName, '/') . '-\d{8}-\d{6}\.zip$/i';
        $currentArchive  = str_replace('\\', '/', $archivePath);
        $rootLength      = \strlen($root) + 1;

        $directory = new RecursiveDirectoryIterator(
            $root,
            FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS,
        );

        $filter = new RecursiveCallbackFilterIterator(
            $directory,
            function (SplFileInfo $file) use (&$links, &$archives, $root, $rootLength, $archivePattern, $currentArchive): bool {
                $path = str_replace('\\', '/', $file->getPathname());

                // Les liens symboliques feraient boucler le parcours (node_modules en est plein).
                if ($file->isLink()) {
                    $links[] = substr($path, $rootLength);

                    return false;
                }

                // L'archive en cours d'écriture ne peut évidemment pas s'inclure elle-même.
                if ($path === $currentArchive) {
                    return false;
                }

                // Les archives des transferts précédents, à la racine du projet.
                if (str_replace('\\', '/', $file->getPath()) === $root
                    && 1 === preg_match($archivePattern, $file->getFilename())
                ) {
                    $archives[] = $file->getFilename();

                    return false;
                }

                return true;
            },
        );

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::SELF_FIRST) as $file) {
            $relative = substr(str_replace('\\', '/', $file->getPathname()), $rootLength);
            if ('' === $relative) {
                continue;
            }

            if ($file->isDir()) {
                $dirs[] = $relative;
            } elseif ($file->isFile()) {
                $files[] = $relative;
            }
        }

        return ['files' => $files, 'dirs' => $dirs, 'links' => $links, 'archives' => $archives];
    }

    /**
     * Signale ce qui a été volontairement laissé de côté.
     *
     * En mode normal, seul le nombre est annoncé ; le détail apparaît avec `-v`.
     *
     * @param list<string> $items Chemins écartés.
     * @param string       $label Motif de l'exclusion.
     */
    private function reportSkipped(array $items, string $label): void
    {
        $io = $this->io;
        if (null === $io || [] === $items) {
            return;
        }

        $io->writeln("   - {$label} : <comment>" . count($items) . '</comment>');

        if (!$io->isVerbose()) {
            return;
        }

        $shown = \array_slice($items, 0, self::MAX_SKIPPED);
        if (count($items) > self::MAX_SKIPPED) {
            $shown[] = '… et ' . (count($items) - self::MAX_SKIPPED) . ' autre(s)';
        }
        $io->listing($shown);
    }

    /**
     * Met une taille en octets sous une forme lisible.
     *
     * @param int $bytes Taille brute.
     *
     * @return string Taille formatée (o, Ko, Mo, Go).
     */
    private function humanSize(int $bytes): string
    {
        $units = ['o', 'Ko', 'Mo', 'Go'];
        $value = (float) $bytes;
        $unit  = 0;

        while ($value >= 1024 && $unit < \count($units) - 1) {
            $value /= 1024;
            ++$unit;
        }

        return 0 === $unit
            ? \sprintf('%d %s', $value, $units[$unit])
            : \sprintf('%.1f %s', $value, $units[$unit]);
    }
}
