# Changelog

Les évolutions notables de prod-mergit, de la plus récente à la plus ancienne. Le format suit
[Keep a Changelog](https://keepachangelog.com/fr/1.1.0/), les numéros de version le
[versionnage sémantique](https://semver.org/lang/fr/).

## [1.1.0] - 2026-12-22

### Ajouté

- Compatibilité avec Symfony 8, à partir de la 8.1.15 ; Symfony 7.4 (7.4.27 et plus) reste pris en charge.

### Modifié

- Commande d'installation de la documentation en `~1.1` : sous Windows, `composer` est un `.bat`, et l'invite de commandes
  retire le `^` de `^1.0`, que Composer lit alors « 1.0 » exactement.

## [1.0.0] - 2026-12-22

Première version stable : une refonte complète, sans compatibilité avec la 0.x
([venir de la 0.x](docs/installation.md#venir-de-la-0x)).

### Ajouté

- `mergit:init` : chemins du serveur (`.env.local`) et réglages du projet (YAML), renseignés par questions.
- `mergit:merge` fait tout le flux depuis le dossier décompressé : relais créé au besoin, livraison, simulation
  (`--dry-run`), fusion confirmée, abandon d'une fusion en conflit (`--abort`), message de déploiement (`-m`).
- Simulation de la fusion (`git merge-tree`) avec rapport : nature de la prod, ajouts, modifications, renommages,
  suppressions confirmées à part, conflits prévus.
- Prod en service sans historique git photographiée (`Baseline prod`), modifications faites sur le serveur
  commitées avant chaque fusion (`Delta prod`).
- Garde-fou `Source-HEAD` : une archive qui ne contient pas la dernière livraison demande `Livrer quand même ?`.
- `mergit:audit` : marqueurs reconnus face aux versions d'origine, questions pour les conflits sans marqueur
  (suppressions, binaires, renommages), commit de déploiement limité aux fichiers de la fusion ; se lance aussi
  depuis la prod.
- Dépendances (`vendor/`, `node_modules/`, `assets/vendor/`) archivées en prod à chaque version de leur fichier de
  lock, mises en place par renommage, gardées selon `dependencies.keep`, et vérifiées contre leur fichier de lock
  avant de partir.
- `cache:clear`, `asset-map:compile` et commandes `post_deploy` proposés après la fusion ; `[OK]` seulement si tout
  ce qui a été accepté a réussi.
- `mergit:rollback` ramène code et dépendances, tag `avant-rollback-…` ; `--annuler` revient dessus. Les fichiers
  produits par le serveur restent en place.
- Réglages du projet dans `config/packages/prod_mergit.yaml` : taille maximale et exclusions de l'archive,
  `dependencies.keep`, `post_deploy`.
- `mergit:pack` : taille maximale, exclusions, archives précédentes remplacées, paquets en dépôt `path`, dépendances
  conformes à leur fichier de lock, `.gitattributes` proposé, travail pas encore partagé signalé.
- Le `.gitignore` de la prod fait foi : question avant de remplacer un fichier qu'elle protège.
- Dossier appartenant à un autre compte Windows : autorisation demandée (`safe.directory`).
- Résistance à la casse : `.git` de la prod, relais ou fichiers supprimés sont reconstruits à la fusion suivante.
- Journal de chaque commande dans `var/log/mergit/`, retrouvé par son code.
- Documentation dans [`docs/`](docs/README.md) ; intégration continue (PHPStan, PHPUnit sous Windows).

### Modifié

- Variables renommées, dans le seul `.env.local` du dossier décompressé : `HOST_REMOTE_DIR` devient
  `MERGIT_RELAY_DIR`, `HOST_TARGET_DIR` devient `MERGIT_TARGET_DIR`. Depuis la prod, aucune variable n'est
  nécessaire.
- `mergit:pack`, `mergit:check`, `mergit:audit`, `mergit:rollback` et `mergit:log` réécrites pour ce flux.
- git 2.38 à 2.x requis.

### Supprimé

- `mergit:remote`, `mergit:push`, `mergit:preview`, `mergit:diff`, `mergit:baseline`, `mergit:deps` et
  `mergit:abort`, remplacées par `mergit:merge` et ses options.

### Sécurité

- Versions minimales relevées à Symfony 7.4.27 (`symfony/config`, `console`, `dependency-injection`, `filesystem`,
  `http-kernel`, `process`) et à `symfony/service-contracts` 3.8, sans faille publiée à ce jour. Les versions écartées
  en ont, dont deux dans du code que mergit appelle directement :
  - `symfony/process` 7.4.0 à 7.4.4 (CVE-2026-24739) : sous Windows avec Git Bash, des arguments mal échappés peuvent
    mener à des opérations destructrices sur les fichiers ; mergit lance git par ce composant ;
  - `symfony/filesystem` avant 7.4.23 (CVE-2026-135803) : `Path` prend tout préfixe suivi de « :// » pour une racine,
    et un chemin peut sortir de son dossier ; mergit s'en sert pour les paquets en dépôt `path`.
- `symfony/http-kernel` 7.4.27 impose à son tour un `symfony/http-foundation` corrigé.
- Outils de développement : PHPStan 2.4 ; PHPUnit 11.5.50, 12.5.22 ou 13.5 selon la version de PHP (corrige
  CVE-2026-24765, CVE-2026-41570 et CVE-2026-119193).

## [0.3.0] - 2026-08-07

### Modifié

- Noms des commandes ajustés.

## [0.2.0] - 2026-08-07

### Modifié

- Noms des commandes changés.

## [0.1.0] - 2026-08-03

### Ajouté

- Première version : bundle Symfony de déploiement par dépôt relais, commandes console, licence EUPL-1.2.

[1.1.0]: https://github.com/clchevrin/prod-mergit/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/clchevrin/prod-mergit/compare/v0.3.0...v1.0.0
[0.3.0]: https://github.com/clchevrin/prod-mergit/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/clchevrin/prod-mergit/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/clchevrin/prod-mergit/releases/tag/v0.1.0
