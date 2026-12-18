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
use Clchevrin\ProdMergit\Model\Dependency;
use Clchevrin\ProdMergit\Model\DependencyPlan;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Dossiers de dépendances de la prod (vendor/, node_modules/, assets/vendor/) : archives, mise en place, registre.
 *
 * Ces dossiers ne passent pas par git. Chaque version mise en place est gardée en zip dans
 * {@see self::STORE_DIR}, nommée d'après la version de son fichier de lock : trois livraisons dont
 * une seule change composer.lock donnent deux archives. Un rollback y retrouve la version qu'attend
 * le code visé. Supprimer une archive à la main est possible : la version est alors perdue pour le
 * rollback, qui le dira au lieu d'échouer. Avec « dependencies.keep » ({@see MergitSettings}), seules
 * les versions les plus récentes sont gardées après chaque mise en place.
 *
 * Le registre (installed.json) note la version réellement en place : une copie n'est proposée que
 * lorsqu'elle diffère de celle qu'attend le code.
 *
 * Tout ce dossier de travail vit sous « .mergit/ », exclu de git dans la prod : sans quoi le commit
 * « Delta prod » embarquerait des centaines de Mo d'archives.
 */
final class DependencyStore
{
    /** Archives et registre, relatifs à la racine de la prod. */
    public const STORE_DIR = '.mergit/deps';

    /** Extractions et anciens dossiers le temps d'une mise en place, relatifs à la racine de la prod. */
    private const WORK_DIR = '.mergit/tmp';

    /** Registre des versions en place, dans {@see self::STORE_DIR}. */
    private const REGISTRY = 'installed.json';

    /** Fichier ajouté à l'archive d'un dossier vide (un zip sans entrée n'est pas écrit), retiré à l'extraction. */
    private const EMPTY_MARKER = '.mergit-dossier-vide';

    /** Longueur d'une version : début de l'empreinte git du fichier de lock. */
    private const VERSION_LENGTH = 12;

    private readonly Filesystem $filesystem;

    /**
     * @param GitRunner $git Exécution de git.
     * @param MergitSettings $settings Réglages du projet (nombre de versions gardées).
     */
    public function __construct(private readonly GitRunner $git, private readonly MergitSettings $settings = new MergitSettings())
    {
        $this->filesystem = new Filesystem();
    }

    /**
     * Fait le point, dossier par dossier, entre ce qu'attend le code de la prod et ce qui est en place.
     *
     * Sont examinés les dossiers présents dans B, dans la prod, connus du registre, ou dont la version
     * attendue est déjà archivée (préparée par mergit:merge avant un audit lancé depuis la prod).
     *
     * @param string $prodDir Prod.
     * @param string $commit Code de référence : « HEAD » après un déploiement, la cible d'un rollback avant d'y aller.
     * @param string|null $sourceDir Dossier décompressé (B) ; null si la commande est lancée depuis la prod.
     * @param string|null $before Code d'avant le déploiement : sa version sert à archiver un dossier inconnu du registre.
     *
     * @return list<DependencyPlan>
     *
     * @throws DeploymentException
     */
    public function plan(string $prodDir, string $commit, ?string $sourceDir = null, ?string $before = null): array
    {
        $registry = $this->registry($prodDir);
        $plans    = [];

        foreach (Dependency::cases() as $dependency) {
            $dir      = $dependency->value;
            $inSource = null !== $sourceDir && self::isPresent($sourceDir, $dependency);
            $inProd   = self::isPresent($prodDir, $dependency);
            $wanted   = $this->version($prodDir, $commit, $dependency);
            $archived = null !== $wanted && self::isReadable($this->archive($prodDir, $dependency, $wanted));
            if (!$inSource && !$inProd && !isset($registry[$dir]) && !$archived) {
                continue;
            }

            $source = null;
            if (null !== $sourceDir && $inSource && null !== $wanted && $wanted === $this->sourceVersion($sourceDir, $dependency)) {
                $source = "{$sourceDir}/{$dir}";
            }

            $plans[] = new DependencyPlan(
                $dependency,
                $wanted,
                $registry[$dir] ?? null,
                $inProd,
                $source,
                $archived,
                null === $before ? null : $this->version($prodDir, $before, $dependency),
            );
        }

        return $plans;
    }

    /**
     * Met en place la version attendue d'un dossier de dépendances.
     *
     * L'archive est créée depuis B si elle manque, puis extraite à côté et mise en place par renommage :
     * le site ne tourne jamais sur un dossier à moitié copié. Un dossier inconnu du registre est
     * archivé sous la version d'avant le déploiement avant d'être supprimé : sans quoi le premier
     * rollback ne le retrouverait pas. Avec « dependencies.keep », les archives trop anciennes sont
     * ensuite supprimées.
     *
     * @param string $retry Ce qu'il faut relancer si un fichier ouvert par le site bloque la mise en place.
     *
     * @return list<string> Archives supprimées par « dependencies.keep ».
     *
     * @throws DeploymentException
     */
    public function install(string $prodDir, DependencyPlan $plan, string $retry = '« mergit:merge » depuis le dossier décompressé'): array
    {
        $dependency = $plan->dependency;
        $dir        = $dependency->value;
        $wanted     = $plan->wanted ?? throw new DeploymentException("{$dependency->lockFile()} n'est pas versionné : impossible de savoir quelle version de {$dir}/ mettre en place.");
        $archive    = $this->archive($prodDir, $dependency, $wanted);
        $this->prepare($prodDir);

        if (!self::isReadable($archive)) {
            $source = $plan->source ?? throw new DeploymentException(
                "Aucune copie de {$dir}/ en version {$wanted} : ni dans le dossier décompressé, ni dans " . self::STORE_DIR . '.',
            );
            $this->zip($source, $archive, "{$dir} {$wanted}");
        }

        $work   = "{$prodDir}/" . self::WORK_DIR . '/' . bin2hex(random_bytes(4));
        $fresh  = "{$work}/nouveau";
        $old    = "{$work}/ancien";
        $target = "{$prodDir}/{$dir}";
        $this->unzip($archive, $fresh);

        // Mise en place par renommage : un instant sans dossier, jamais un dossier à moitié copié.
        $hadOld = is_dir($target);
        if ($hadOld && !@rename($target, $old)) {
            $this->discard($work);

            throw new DeploymentException(
                "{$dir}/ n'a pas pu être déplacé : un de ses fichiers est sans doute ouvert par le site.\n"
                . "Arrêtez le pool IIS de l'application, puis relancez {$retry}.",
            );
        }
        $this->filesystem->mkdir(\dirname($target));
        if (!@rename($fresh, $target)) {
            if ($hadOld) {
                @rename($old, $target);
            }
            $this->discard($work);

            throw new DeploymentException("Mise en place de {$dir}/ impossible : la version précédente a été remise.");
        }

        $this->record($prodDir, $dependency, $wanted);
        // La version en place compte comme la plus récente pour « dependencies.keep », même ressortie d'une vieille archive.
        @touch($archive);

        // Dossier qui n'était pas passé par mergit : gardé pour le rollback, sous la version d'avant le déploiement.
        if ($hadOld && $plan->presentInProd && null === $plan->installed && null !== $plan->previous && $plan->previous !== $wanted) {
            $previous = $this->archive($prodDir, $dependency, $plan->previous);
            if (!is_file($previous)) {
                $this->zip($old, $previous, "{$dir} {$plan->previous}");
            }
        }

        $this->discard($work);

        return $this->prune($prodDir, $dependency, [$wanted, $plan->installed, $plan->previous]);
    }

    /**
     * Range dans .mergit/deps, depuis B, les versions qu'attend un code sans les mettre en place.
     *
     * Cas d'usage : la fusion s'arrête sur des conflits avant les dépendances. Archivées dès ce moment
     * dans la prod, elles restent disponibles pour l'audit, qu'il soit lancé depuis B ou depuis la prod
     * elle-même (qui ne sait pas où est B).
     *
     * @param string $commit Code dont les versions sont attendues (la livraison en cours de fusion).
     *
     * @return list<string> Dossiers archivés (« vendor/ »…) ; vide s'il n'y avait rien à préparer.
     *
     * @throws DeploymentException
     */
    public function stage(string $prodDir, string $commit, string $sourceDir): array
    {
        $staged = [];
        foreach ($this->plan($prodDir, $commit, $sourceDir) as $plan) {
            if ($plan->isUpToDate() || $plan->archived || null === $plan->source || null === $plan->wanted) {
                continue;
            }

            $this->prepare($prodDir);
            $dir = $plan->dependency->value;
            $this->zip($plan->source, $this->archive($prodDir, $plan->dependency, $plan->wanted), "{$dir} {$plan->wanted}");
            $staged[] = "{$dir}/";
        }

        return $staged;
    }

    /** @return string Chemin de l'archive d'une version. */
    public function archive(string $prodDir, Dependency $dependency, string $version): string
    {
        return "{$prodDir}/" . self::STORE_DIR . '/' . $dependency->archiveName($version);
    }

    /**
     * Applique « dependencies.keep » à un dossier : garde ses N archives les plus récentes, et toujours les versions protégées.
     *
     * Exemple avec keep: 3 et cinq versions de vendor/ archivées : les deux plus anciennes sont supprimées,
     * sauf si l'une d'elles est la version en place ou celle qu'elle vient de remplacer.
     *
     * @param list<string|null> $protected Versions à ne jamais supprimer (en place, remplacée).
     *
     * @return list<string> Noms des archives supprimées.
     */
    private function prune(string $prodDir, Dependency $dependency, array $protected): array
    {
        $keep = $this->settings->keep;
        $dir  = "{$prodDir}/" . self::STORE_DIR;
        if (null === $keep || !is_dir($dir)) {
            return [];
        }

        $pattern  = '/^' . preg_quote(str_replace('/', '-', $dependency->value), '/') . '-([0-9a-f]{' . self::VERSION_LENGTH . '})\.zip$/';
        $archives = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (1 === preg_match($pattern, $name, $match)) {
                $archives[] = ['name' => $name, 'version' => $match[1], 'time' => (int) filemtime("{$dir}/{$name}")];
            }
        }
        // Plus récente d'abord ; à date égale, l'ordre des noms départage.
        usort($archives, static fn (array $a, array $b): int => [$b['time'], $a['name']] <=> [$a['time'], $b['name']]);

        $removed = [];
        foreach ($archives as $rank => $archive) {
            if ($rank < $keep || \in_array($archive['version'], $protected, true)) {
                continue;
            }
            if (@unlink("{$dir}/{$archive['name']}")) {
                $removed[] = $archive['name'];
            }
        }

        return $removed;
    }

    /**
     * Version qu'attend un code donné : empreinte git de son fichier de lock.
     *
     * @return string|null Null si le fichier de lock n'est pas versionné dans ce code.
     */
    private function version(string $repoDir, string $commit, Dependency $dependency): ?string
    {
        $blob = $this->git->run(['rev-parse', '--verify', '--quiet', "{$commit}:{$dependency->lockFile()}"], $repoDir);

        return $blob->isSuccessful() ? substr(trim($blob->getOutput()), 0, self::VERSION_LENGTH) : null;
    }

    /**
     * Version du fichier de lock présent dans B, calculée comme git l'enregistrerait (fins de ligne normalisées).
     *
     * @return string|null Null si B n'a pas ce fichier.
     */
    private function sourceVersion(string $sourceDir, Dependency $dependency): ?string
    {
        if (!is_file("{$sourceDir}/{$dependency->lockFile()}")) {
            return null;
        }

        $blob = $this->git->run(['hash-object', '--', $dependency->lockFile()], $sourceDir);

        return $blob->isSuccessful() ? substr(trim($blob->getOutput()), 0, self::VERSION_LENGTH) : null;
    }

    /**
     * Crée le dossier des archives et l'exclut de git ; nettoie ce qu'une mise en place interrompue a laissé.
     *
     * @throws DeploymentException
     */
    private function prepare(string $prodDir): void
    {
        try {
            $this->filesystem->mkdir("{$prodDir}/" . self::STORE_DIR);
            $this->filesystem->remove("{$prodDir}/" . self::WORK_DIR);
        } catch (IOExceptionInterface $e) {
            throw new DeploymentException("Préparation de .mergit/ impossible dans la prod :\n" . $e->getMessage());
        }

        if (file_exists("{$prodDir}/.git")) {
            self::excludeFrom($this->git, $prodDir);
        }
    }

    /**
     * Exclut « .mergit/ » de git dans la prod : à appeler avant tout inventaire de ses fichiers.
     *
     * Cas concret : le .git de la prod a été supprimé, et l'exclusion avec lui. Sans la reposer, la « Baseline prod »
     * embarquerait les archives de vendor/, des centaines de Mo.
     *
     * @throws DeploymentException
     */
    public static function excludeFrom(GitRunner $git, string $prodDir): void
    {
        $git->exclude($prodDir, '/.mergit/', 'Archives des dépendances et dossiers de travail de prod-mergit');
    }

    /**
     * Archive un dossier en zip ; l'archive n'apparaît sous son nom qu'une fois complète.
     *
     * @throws DeploymentException
     */
    private function zip(string $dir, string $archive, string $label): void
    {
        $partial = "{$archive}.partiel";
        $zip     = new \ZipArchive();
        if (true !== $zip->open($partial, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
            throw new DeploymentException("Création de l'archive impossible :\n  {$partial}");
        }

        $root  = \strlen(rtrim(str_replace('\\', '/', $dir), '/')) + 1;
        $count = 0;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($items as $item) {
            \assert($item instanceof \SplFileInfo);
            $path = $item->getPathname();
            $name = substr(str_replace('\\', '/', $path), $root);
            ++$count;
            // Livraison faite depuis le projet de dév lui-même : un paquet en dépôt « path » n'y est qu'un lien.
            if (PathPackages::isLinkedPackage($path)) {
                $package = PathPackages::content($path);
                array_map(static fn (string $child): bool => $zip->addEmptyDir("{$name}/{$child}"), $package['dirs']);
                array_map(static fn (string $child): bool => $zip->addFile("{$path}/{$child}", "{$name}/{$child}"), $package['files']);

                continue;
            }
            $item->isDir() ? $zip->addEmptyDir($name) : $zip->addFile($path, $name);
        }
        if (0 === $count) {
            $zip->addFromString(self::EMPTY_MARKER, '');
        }
        $zip->setArchiveComment("prod-mergit — {$label}");

        if (!$zip->close() || !@rename($partial, $archive)) {
            @unlink($partial);

            throw new DeploymentException("Écriture de l'archive impossible :\n  {$archive}");
        }
    }

    /**
     * @return bool True si le dossier est là. Vide, il compte comme absent (un vendor/ vidé à la main est à remettre), sauf
     *              assets/vendor/ : une appli dont l'importmap ne télécharge aucun paquet l'a normalement vide.
     */
    private static function isPresent(string $projectDir, Dependency $dependency): bool
    {
        $dir = "{$projectDir}/{$dependency->value}";

        return is_dir($dir) && (Dependency::AssetsVendor === $dependency || [] !== array_diff(scandir($dir) ?: [], ['.', '..']));
    }

    /** @return bool True si l'archive existe et s'ouvre. Abîmée, elle est traitée comme absente : elle sera refaite depuis B, ou signalée. */
    private static function isReadable(string $archive): bool { return is_file($archive) && true === (new \ZipArchive())->open($archive, \ZipArchive::RDONLY); }

    /** @throws DeploymentException */
    private function unzip(string $archive, string $dir): void
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($archive, \ZipArchive::RDONLY) || !$zip->extractTo($dir)) {
            throw new DeploymentException("Extraction de l'archive impossible :\n  {$archive}");
        }
        $zip->close();

        if (is_file("{$dir}/" . self::EMPTY_MARKER)) {
            unlink("{$dir}/" . self::EMPTY_MARKER);
        }
        // Un dossier vide archivé sans marqueur n'aurait rien créé : le dossier doit exister quoi qu'il arrive.
        $this->filesystem->mkdir($dir);
    }

    /** Supprime un dossier de travail ; s'il résiste (fichier ouvert), la prochaine mise en place s'en chargera. */
    private function discard(string $dir): void
    {
        try {
            $this->filesystem->remove($dir);
        } catch (IOExceptionInterface) {
        }
    }

    /** @return array<string, string> Version en place par dossier. */
    private function registry(string $prodDir): array
    {
        $file     = "{$prodDir}/" . self::STORE_DIR . '/' . self::REGISTRY;
        $data     = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $registry = [];

        // Registre abîmé ou modifié à la main : on ne garde que ce qui a la bonne forme.
        foreach (\is_array($data) ? $data : [] as $dir => $version) {
            if (\is_string($dir) && \is_string($version)) {
                $registry[$dir] = $version;
            }
        }

        return $registry;
    }

    /** @throws DeploymentException */
    private function record(string $prodDir, Dependency $dependency, string $version): void
    {
        $registry = [...$this->registry($prodDir), $dependency->value => $version];
        ksort($registry);

        $file = "{$prodDir}/" . self::STORE_DIR . '/' . self::REGISTRY;
        if (false === file_put_contents($file, json_encode($registry, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n")) {
            throw new DeploymentException("Écriture du registre des dépendances impossible :\n  {$file}");
        }
    }
}
