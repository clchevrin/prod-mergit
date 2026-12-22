# Développement

[Documentation](README.md) › Développement

## Mettre en place

Il faut PHP 8.2 ou plus avec l'extension `zip`, git 2.38 à 2.x et Composer 2.

```bash
git clone https://github.com/clchevrin/prod-mergit.git
cd prod-mergit
composer install
```

Pour essayer le bundle dans une application pendant qu'on le modifie, voir
[développer le bundle à côté d'une application](installation.md#développer-le-bundle-à-côté-dune-application).

## Analyse et tests

```bash
composer audit     # failles connues dans les dépendances installées
composer analyse   # PHPStan, niveau max, src et tests, sans baseline
composer test      # PHPUnit, toute la suite
```

La suite monte de vrais dépôts git dans un dossier temporaire (dossier décompressé, relais, prod) et rejoue les
déploiements de bout en bout : plus de 350 tests, environ une heure sous Windows. `composer test` lève pour cela la
limite de 300 secondes que Composer impose à ses scripts.

PHPUnit suit la version de PHP : 11.5 sous PHP 8.2, 12.5 sous 8.3, 13.5 à partir de 8.4. Composer prend la plus
récente que permet le PHP, et les tests n'utilisent que ce que les trois versions ont en commun.

Pour itérer :

```bash
vendor/bin/phpunit --testsuite unit              # les helpers purs, sans disque ni git
vendor/bin/phpunit --filter GitMergeCommandTest  # une classe de test
vendor/bin/phpunit --exclude-group casse         # sans les essais de casse, les plus longs
```

- Deux suites : `unit` (helpers purs) et `integration` (vrais dépôts git, dans `tests/Integration`).
- Les tests d'intégration héritent de `GitWorkspaceTestCase`, qui crée et nettoie les dépôts temporaires.
- Les tests fournissent leur propre identité git (`phpunit.xml.dist`) : la configuration git du poste n'est jamais
  modifiée, même pour simuler un dossier appartenant à un autre compte.

## Intégration continue

Le workflow [`.github/workflows/ci.yml`](../.github/workflows/ci.yml) lance PHPStan et `composer audit`, puis la suite
PHPUnit sous Windows avec PHP 8.2, 8.5 et 8.6, à chaque push sur `main`, à chaque tag `v*` et sur les pull requests. Il se lance aussi
à la main, depuis l'onglet **Actions** du dépôt (**CI** › **Run workflow**). Son état s'affiche dans le badge du
README.

## Architecture

```
src/
├── ProdMergitBundle.php   point d'entrée : arbre de configuration prod_mergit, services
├── Command/               les sept commandes, et AbstractGitCommand (questions, journal, fin de déploiement)
├── Console/               MergitStyle : étapes, questions [o/N], listes
├── Service/               le métier : git, livraison, simulation, fusion, dépendances, journal
├── Model/                 objets de valeur et énumérations
└── Exception/             DeploymentException, GitUnavailableException
config/services.php        déclaration des services
tests/Unit/                helpers purs
tests/Integration/         vrais dépôts git
```

### Services

| Service | Rôle |
|---|---|
| `GitRunner` | Point de passage unique des appels à git : verbosité, journal, version (2.38 à 2.x), dossier d'un autre compte, identité de repli. |
| `MergitContext` | Emplacements du déploiement : relais, prod visée (`MERGIT_TARGET_DIR` ou prod marquée), dossiers imbriqués. |
| `MergitSettings` | Réglages du projet, lus dans `config/packages/prod_mergit.yaml`. |
| `ConfigWriter` | Écriture de la configuration par `mergit:init` : `.env.local` et YAML. |
| `IgnoreChecker` | Lecture du `.gitignore` du projet, dépôt git ou non : ce qui est livré, dépendances ignorées. |
| `PathPackages` | Paquets Composer installés depuis un dossier du poste (dépôt `path`). |
| `InstalledPackages` | Accord entre chaque dossier de dépendances et son fichier de lock. |
| `UnsharedWork` | Changements non commités, commits pas encore poussés. |
| `LineEndings` | Règle de fin de ligne du `.gitattributes`, proposée par `mergit:pack`. |
| `SnapshotWriter` | Photographie d'un dossier dans un commit, sans toucher à HEAD ni à l'index. |
| `DeliveryBuilder` | Côté B : dépôt, relais, garde-fou `Source-HEAD`, commit de livraison, référence temporaire, promotion sur `main`. |
| `MergeSimulator` | Côté prod : ce que la fusion changerait (`git merge-tree`), modifications non commitées comprises. |
| `ConflictInspector` | État des conflits, en cours ou simulés : marqueurs, suppressions, binaires, renommages. |
| `ProdIgnore` | Fichiers que la prod garde hors de git ; lignes retenues après un « non ». |
| `ProdMerger` | Côté prod : installation, `Baseline prod`, `Delta prod`, fusion, arbitrages, commit de déploiement, abandon. |
| `ProdHistory` | Lien entre la prod et le relais : dernière livraison, reconstruction quand l'un des deux disparaît. |
| `DependencyStore` | Dossiers de dépendances de la prod : version, archives, mise en place, registre. |
| `ProdConsole` | Commandes Symfony de la prod, lancées avec son propre `bin/console`. |
| `ProdRollback` | Retour arrière : avant le dernier déploiement, ou avant le dernier rollback. |
| `Journal` | Journal de chaque commande, retrouvé par son code. |

### Modèles

| Modèle | Rôle |
|---|---|
| `Dependency` | Les dossiers de dépendances : la seule liste, d'où découlent archivage, exclusions refusées, contrôle du `.gitignore` et relevé d'installation. |
| `DependencyPlan` | Point sur un dossier de dépendances : version attendue, version en place, d'où la tirer. |
| `Delivery` | Commit de livraison construit dans B. |
| `Simulation`, `ProdState` | Ce que la fusion changerait, et l'état de la prod qui décide de la façon de fusionner. |
| `ConflictReport`, `MarkerConflict`, `DeletionConflict`, `RenameConflict`, `ConflictSide`, `Resolution` | Conflits d'une fusion, et décisions prises dans `mergit:audit`. |
| `IgnoreGap` | Écart entre le `.gitignore` de la prod et celui de la livraison. |
| `SourceCheck` | Issue du garde-fou `Source-HEAD`. |

## Conventions

- PHPStan niveau max, sans baseline ; chaque changement arrive avec ses tests, lancés.
- Style PHP compact : PHPDoc sur une ligne (`/** … */`) quand elle tient en une phrase ou un seul tag ; méthode dont
  le corps n'est qu'un `return` sur une ligne ; constructeur à corps vide en `) {}` ; au-delà d'environ 160
  caractères, forme multiligne.
- Messages en français, concrets : ce qui se passe, pourquoi, et quoi faire.
- Rien n'est écrit sur le relais ou la prod sans une question `[o/N]`, « non » en `-n`.
- Les appels à git passent par `GitRunner`, les commandes Symfony de la prod par `ProdConsole` : c'est ce qui les met
  au journal.
- `merge`, `audit` et `rollback` finissent par `AbstractGitCommand::conclude()`, qui pose `[OK]` ou `[ERROR]`.

## Publier une version

Les versions suivent le [versionnage sémantique](https://semver.org/lang/fr/) : un correctif donne `1.0.1`, une
fonction compatible `1.1.0`, un changement incompatible `2.0.0`. Composer les lit dans les tags git : le
`composer.json` n'a pas de champ `version`.

1. Mettez les dépendances à jour (`composer update -W`), puis vérifiez `composer audit`, PHPStan et la suite. Si une
   faille touche une dépendance que le bundle demande, relevez sa version minimale dans le `composer.json`.
2. Ajoutez la section de la version au [CHANGELOG](../CHANGELOG.md), datée, avec son lien de comparaison en bas du
   fichier.
3. Commitez.
4. Posez un tag annoté sur ce commit, puis poussez la branche et le tag :

   ```bash
   git tag -a v1.1.0 -m "prod-mergit 1.1.0"
   git push origin main
   git push origin v1.1.0
   ```

5. Dans chaque application, sur le poste de dév : `composer update clchevrin/prod-mergit -W` (la contrainte `^1.0`
   prend les versions 1.x), puis livrez comme d'habitude : `mergit:merge` proposera de copier le nouveau `vendor/`.

Facultatif : sur GitHub, une *release* créée depuis le tag (onglet **Releases**), avec la section du CHANGELOG.
