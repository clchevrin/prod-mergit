# prod-mergit

[![CI](https://github.com/clchevrin/prod-mergit/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/clchevrin/prod-mergit/actions/workflows/ci.yml)
[![Version](https://img.shields.io/github/v/tag/clchevrin/prod-mergit?sort=semver&label=version)](https://github.com/clchevrin/prod-mergit/tags)
[![PHP 8.2 et plus](https://img.shields.io/badge/PHP-8.2%20et%20plus-777BB4?logo=php&logoColor=white)](docs/installation.md#prérequis)
[![Symfony 7.4 et 8](https://img.shields.io/badge/Symfony-7.4%20et%208-000000?logo=symfony&logoColor=white)](docs/installation.md#prérequis)
[![git 2.38 à 2.x](https://img.shields.io/badge/git-2.38%20%C3%A0%202.x-F05032?logo=git&logoColor=white)](docs/installation.md#prérequis)
[![PHPStan niveau max](https://img.shields.io/badge/PHPStan-niveau%20max-2A5EA7)](phpstan.neon.dist)
[![Licence EUPL-1.2](https://img.shields.io/badge/licence-EUPL--1.2-003399)](LICENSE)

Déployer une application Symfony sur un serveur coupé du réseau, sans copier-coller à l'aveugle.

Certaines productions n'ont ni SSH, ni accès Internet, ni chaîne d'intégration : le seul canal est une archive
déposée à la main sur le serveur. **prod-mergit** est un bundle Symfony qui se sert de git comme moteur de mise à
jour dans ce contexte. Le code transite par un dépôt relais posé sur le serveur ; la fusion dans la production se
simule d'abord, puis s'applique après confirmation, avec un suivi des conflits et un retour arrière. Les
dépendances (`vendor/`, …) sont archivées à chaque version.

## Fonctionnalités

- **Une archive, tout le projet** : `mergit:pack` emporte le code, son `.git` et les dépendances installées, après
  avoir vérifié qu'elles correspondent à leurs fichiers de lock.
- **Simulation avant fusion** : `mergit:merge --dry-run` liste ajouts, modifications, renommages, suppressions et
  conflits prévus, sans toucher à la prod.
- **Rien sans un « o »** : chaque étape qui modifie le relais ou la prod est confirmée ; en mode non interactif,
  rien n'est appliqué.
- **Les modifications faites en prod sont gardées** : commitées avant la fusion, puis fusionnées ; les conflits se
  règlent avec `mergit:audit`.
- **Dépendances archivées** : `vendor/`, `node_modules/` et `assets/vendor/` sont gardés à chaque version de leur
  fichier de lock, et mis en place par renommage, jamais à moitié copiés.
- **Retour arrière** : `mergit:rollback` ramène le code et ses dépendances, `--annuler` revient dessus ; chaque état
  quitté reste dans un tag.
- **À plusieurs** : un garde-fou repère l'archive qui ne contient pas la dernière livraison ; `mergit:pack` rappelle
  le travail pas encore partagé et propose une règle de fins de ligne commune.
- **Résistant à la casse** : `.git` supprimé, relais vidé, fichiers effacés : la fusion suivante reconstruit.
- **Un journal par commande**, retrouvé par son code.

## Comment ça marche

```
 A. poste de dév       B. dossier décompressé       C. relais (bare)    D. production
 ───────────────       ──────────────────────       ────────────────    ─────────────
 mergit:pack ══zip══▶  mergit:check ─────────────────────────────────▶  contrôle, n'écrit rien
                       mergit:merge --dry-run ────▶ référence ───────▶  simulation
                       mergit:merge ──────────────▶ main ────────────▶  fusion confirmée,
                                                                        dépendances, cache
                       mergit:audit, rollback, log ──────────────────▶  aussi depuis D
```

Le code passe par git : chaque livraison est un commit sur le relais, chaque déploiement un commit de fusion dans la
production. Les dépendances passent à côté, archivées en prod. Le détail : [vue d'ensemble](docs/README.md).

## Prérequis

| Outil | Version | Où |
|---|---|---|
| PHP | 8.2 et plus, extension `zip` | poste de dév et serveur |
| Symfony | 7.4 à partir de 7.4.27, 8 à partir de 8.1.15 | l'application |
| git | 2.38 à 2.x | poste de dév et serveur |
| Composer | 2 | poste de dév seulement |

Le serveur n'a besoin ni de Composer, ni d'Internet : `vendor/` arrive dans l'archive. prod-mergit est développé et
testé sous Windows, pour des serveurs IIS. Détails : [prérequis](docs/installation.md#prérequis).

## Installation

Le paquet n'est pas publié sur Packagist : déclarez son dépôt dans le `composer.json` de l'application,

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/clchevrin/prod-mergit" }
    ]
}
```

installez-le (`-W` laisse Composer mettre à jour les paquets Symfony de l'application, s'ils sont trop anciens),

```bash
composer require clchevrin/prod-mergit:~1.1 -W
```

puis activez le bundle, qui n'a pas de recipe Flex :

```php
// config/bundles.php
return [
    // ...
    Clchevrin\ProdMergit\ProdMergitBundle::class => ['all' => true],
];
```

`php bin/console list mergit` affiche alors les sept commandes. Rien à installer sur le serveur : le bundle y
arrive avec `vendor/`. Dépôt `path`, mise à jour, venir de la 0.x : [installation](docs/installation.md) ; chemins
du serveur et réglages du projet : [configuration](docs/configuration.md).

## Démarrage rapide

```bash
# A — poste de dév
php bin/console mergit:init                          # une fois : réglages, et chemins si connus
php bin/console mergit:pack                          # l'archive, à déposer sur le serveur

# B — serveur, dans le dossier décompressé
php bin/console mergit:init                          # si les chemins du serveur manquent
php bin/console mergit:check                         # rien ne bloque ?
php bin/console mergit:merge --dry-run               # ce que la fusion changerait
php bin/console mergit:merge -m "Correctif contact"  # fusion, dépendances, cache, assets
php bin/console mergit:audit                         # seulement si des conflits attendent
```

Le premier déploiement et les suivants suivent la même séquence. En cas de problème : `mergit:merge --abort`
pendant une fusion en conflit, `mergit:rollback` une fois la fusion terminée. Pas à pas :
[déployer](docs/deploiement.md).

## Documentation

| Guide | Contenu |
|---|---|
| [Vue d'ensemble](docs/README.md) | principe, règles communes, vocabulaire |
| [Installation](docs/installation.md) | prérequis, installation, mise à jour, venir de la 0.x |
| [Configuration](docs/configuration.md) | chemins du serveur, réglages du projet, `.gitignore` |
| [Déployer, pas à pas](docs/deploiement.md) | du poste de dév à la production |
| [Dépendances](docs/dependances.md) | contrôle, archives et mise en place de `vendor/`, `node_modules/`, `assets/vendor/` |
| [Travail en équipe](docs/travail-en-equipe.md) | plusieurs postes, un relais : garde-fou et bonnes pratiques |
| [La production](docs/production.md) | ce que mergit y écrit, ce qu'il reconstruit |
| [Journal et verbosité](docs/journal.md) | comprendre ce qui s'est passé |
| [Dépannage](docs/depannage.md) | messages fréquents, limites connues |
| [Développement](docs/developpement.md) | tests, architecture, publier une version |

| Commande | Où la lancer | Rôle |
|---|---|---|
| [`mergit:init`](docs/commandes/init.md) | poste de dév, dossier décompressé | renseigne chemins et réglages |
| [`mergit:pack`](docs/commandes/pack.md) | poste de dév | archive le projet entier |
| [`mergit:check`](docs/commandes/check.md) | dossier décompressé, prod, poste de dév | contrôle tout, n'applique rien |
| [`mergit:merge`](docs/commandes/merge.md) | dossier décompressé | simule, livre et fusionne |
| [`mergit:audit`](docs/commandes/audit.md) | dossier décompressé ou prod | boucle une fusion en conflit |
| [`mergit:rollback`](docs/commandes/rollback.md) | dossier décompressé ou prod | revient avant le dernier déploiement |
| [`mergit:log`](docs/commandes/log.md) | dossier décompressé ou prod | historique des déploiements |

## Développement

```bash
composer install
composer audit     # failles connues dans les dépendances
composer analyse   # PHPStan, niveau max
composer test      # PHPUnit : de vrais dépôts git, environ une heure sous Windows
```

Tests, architecture et publication d'une version : [développement](docs/developpement.md). Les évolutions de chaque
version : [CHANGELOG](CHANGELOG.md).

## Licence

Distribué sous [EUPL-1.2](LICENSE) — licence publique de l'Union européenne, homologuée pour les administrations
françaises. Usage libre ; toute redistribution d'une version modifiée doit rester sous la même licence, avec mention
des modifications.

Copyright (c) 2026 Communauté d'agglomération du Saint-Quentinois
