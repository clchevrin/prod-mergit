# Documentation de prod-mergit

[← Retour au README](../README.md)

prod-mergit déploie une application Symfony sur un serveur coupé du réseau. Cette page présente le principe,
les règles communes à toutes les commandes et le vocabulaire ; les autres pages détaillent chaque étape et
chaque commande.

## Sommaire

### Prise en main

- [Vue d'ensemble](#le-principe) : le principe, les règles communes, le vocabulaire (cette page)
- [Installation](installation.md) : prérequis, installation du bundle, mise à jour, venir de la 0.x
- [Configuration](configuration.md) : chemins du serveur, réglages du projet, `.gitignore`
- [Déployer, pas à pas](deploiement.md) : du poste de dév à la production

### Les commandes

| Commande | Où la lancer | Rôle |
|---|---|---|
| [`mergit:init`](commandes/init.md) | poste de dév, dossier décompressé | renseigne les chemins du serveur et les réglages du projet |
| [`mergit:pack`](commandes/pack.md) | poste de dév | archive le projet entier dans un zip |
| [`mergit:check`](commandes/check.md) | dossier décompressé, prod, poste de dév | contrôle tout, sans rien appliquer |
| [`mergit:merge`](commandes/merge.md) | dossier décompressé | simule, puis livre et fusionne dans la prod |
| [`mergit:audit`](commandes/audit.md) | dossier décompressé ou prod | boucle une fusion restée en conflit |
| [`mergit:rollback`](commandes/rollback.md) | dossier décompressé ou prod | ramène la prod avant le dernier déploiement |
| [`mergit:log`](commandes/log.md) | dossier décompressé ou prod | historique des déploiements |

### Pour aller plus loin

- [Dépendances](dependances.md) : `vendor/`, `node_modules/`, `assets/vendor/` ; contrôle, archives, mise en place
- [Travail en équipe](travail-en-equipe.md) : plusieurs postes, un relais ; garde-fou et bonnes pratiques
- [La production](production.md) : ce que mergit y écrit, et ce qu'il reconstruit
- [Journal et verbosité](journal.md) : comprendre ce qui s'est passé
- [Dépannage](depannage.md) : messages fréquents, limites connues
- [Développement](developpement.md) : tests, architecture, publier une version

## Le principe

Certaines productions n'ont ni SSH, ni accès Internet, ni chaîne d'intégration : le seul canal est une
archive déposée à la main sur le serveur. prod-mergit se sert de git comme moteur de mise à jour dans ce
contexte. Le code transite par un **dépôt relais** posé sur le serveur. La fusion dans la production se
**simule** d'abord, puis s'applique **après confirmation**, avec un suivi des conflits et un **retour
arrière**. Les dépendances (`vendor/`, …) sont archivées à chaque version.

### Quatre emplacements

```
      A                    B                          C                 D
 POSTE DE DÉV      DOSSIER DÉCOMPRESSÉ           RELAIS (bare)      PRODUCTION
 votre projet      l'archive, sur le serveur     MERGIT_RELAY_DIR   MERGIT_TARGET_DIR
      │                    │                          │                 │
      ╞══ mergit:pack ════▶│                          │                 │
      │   tout le dossier, .git et vendor/ compris    │                 │
      │                    │                          │                 │
      │                    ├── mergit:check ──────────┼────────────────▶│  contrôle, n'écrit rien
      │                    │                          │                 │
      │                    ├── mergit:merge --dry-run ▶ référence ─────▶│  simulation : ce qui
      │                    │                          │ temporaire      │  changerait, conflits prévus
      │                    │                          │                 │
      │                    ├── mergit:merge ─────────▶ main ──────────▶│  fusion confirmée, puis
      │                    │                          │                 │  dépendances, cache, assets
      │                    │                          │                 │
      │                    ├── mergit:audit ──────────┼────────────────▶│  si la fusion attend
      │                    │                          │                 │  des arbitrages ; aussi depuis D
      │                    │                          │                 │
      │                    ├── mergit:rollback, mergit:log ────────────▶│  aussi depuis D
```

### Trois idées

- **La livraison part de B**, le dossier décompressé : les deux chemins propres au serveur vivent dans son
  `.env.local`. `mergit:audit`, `mergit:rollback` et `mergit:log` se lancent depuis B comme depuis la
  production elle-même : ils travaillent toujours sur la prod. Les réglages du projet (taille de l'archive,
  exclusions, …) sont dans un YAML versionné.
- **Le code passe par git** : chaque livraison est un commit sur le relais, chaque déploiement un commit de
  fusion dans la production. Ce que contient B fait foi, `.gitignore` respecté.
- **Les dépendances passent à côté** : `vendor/`, `node_modules/` et `assets/vendor/` sont copiés depuis B,
  après confirmation, et archivés en prod à chaque version de leur fichier de lock. Un rollback les retrouve.

### Le cycle d'une livraison

1. Sur le poste de dév, `mergit:pack` vérifie le projet et l'archive en entier, `.git` et dépendances compris.
2. L'archive est déposée sur le serveur, puis décompressée : c'est le dossier décompressé (B).
3. Dans B, `mergit:check` passe tout en revue sans rien écrire.
4. `mergit:merge --dry-run` montre ce que la fusion changerait en prod, conflits prévus compris.
5. `mergit:merge` livre sur le relais, fusionne dans la prod après confirmation, puis propose dépendances,
   cache, assets et commandes de fin de déploiement.
6. Si des conflits attendent, `mergit:audit` les fait arbitrer puis boucle la fusion.
7. `mergit:log` retrace les déploiements ; `mergit:rollback` revient en arrière si besoin.

Le premier déploiement et les suivants suivent la même séquence. Le détail, avec ce que chaque étape affiche :
[Déployer, pas à pas](deploiement.md).

## Règles communes

### Les questions

Chaque question est posée en `[o/N]` : « non » par défaut, et d'office en mode non interactif (`-n`).
**Rien de ce qui modifie le relais ou la production n'est appliqué sans un « o ».** Seule exception, la
proposition d'un `.gitattributes` par `mergit:pack`, en `[O/n]` : elle n'écrit que dans le projet du poste,
et en `-n`, rien n'est écrit.

### La prod visée

Les commandes du serveur travaillent toujours sur la prod : celle de `MERGIT_TARGET_DIR` depuis le dossier
décompressé, le dossier courant depuis la prod elle-même, à condition qu'il s'agisse d'une prod déployée par
mergit ([détails](configuration.md#depuis-la-production)).

### Le résultat

`mergit:merge`, `mergit:audit` et `mergit:rollback` affichent leur résultat en dernier. `[OK]` veut dire que
tout ce qui a été accepté a réussi ; répondre non est un choix, pas un échec. Sinon `[ERROR]`, avec la cause en
une ou deux lignes et le code retour 1 ([détails](commandes/merge.md#ok-ou-error)).

### Journal et verbosité

Chaque commande tient un journal, annoncé en fin de course par son code ; `-v` affiche les commandes git
exécutées, `-vv` leur sortie. Voir [Journal et verbosité](journal.md).

## Vocabulaire

| Terme | Sens |
|---|---|
| **Poste de dév (A)** | Là où le projet est développé, et où `mergit:pack` fabrique l'archive. |
| **Dossier décompressé (B)** | L'archive décompressée sur le serveur : c'est de là que part la livraison. |
| **Relais (C)** | Dépôt git *bare* posé sur le serveur (`MERGIT_RELAY_DIR`), un par projet. `mergit:merge` le crée. |
| **Production, prod (D)** | Le dossier du site (`MERGIT_TARGET_DIR`). |
| **Livraison** | Commit construit à partir de B, déposé sur le relais. |
| **Déploiement** | Commit de fusion d'une livraison dans la prod : `Déploiement 2026-12-08 09:10 — <message>`. |
| **Delta prod** | Commit des modifications faites sur le serveur, avant une fusion ou un rollback. |
| **Baseline prod** | Photographie d'une prod en service sans historique git, avant son premier déploiement. |
| **`Source-HEAD`** | Trailer de la livraison qui note le commit de dév dont l'archive est issue. |
| **Garde-fou** | Contrôle que l'archive contient la dernière livraison ([travail en équipe](travail-en-equipe.md#le-garde-fou-source-head)). |
| **Simulation** | Calcul de la fusion sans toucher aux fichiers de la prod (`git merge-tree`), montré par `--dry-run`. |
| **Archive de dépendances** | Zip d'un dossier de dépendances, gardé en prod dans `.mergit/deps/` ([dépendances](dependances.md)). |
| **Prod marquée** | Prod où mergit a noté `mergit.prod` dans la configuration git locale : les commandes s'y lancent sans variable. |
