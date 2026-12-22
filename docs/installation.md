# Installation

[Documentation](README.md) › Installation

## Prérequis

| Outil | Version | Où |
|---|---|---|
| PHP | 8.2 et plus, extension `zip` | poste de dév et serveur |
| Symfony | 7.4 à partir de 7.4.27, 8 à partir de 8.1.15 | l'application qui installe le bundle |
| git | 2.38 à 2.x | poste de dév et serveur |
| Composer | 2 | poste de dév seulement |

- **L'extension `zip`** sert aux archives de transfert et aux archives de dépendances. Sans elle, `mergit:pack`
  s'arrête :

  ```
  L'extension PHP « zip » est requise pour créer l'archive. Activez « extension=zip » dans le php.ini, puis relancez.
  ```

- **git 2.38 à 2.x.** En dessous, la simulation n'existe pas (`git merge-tree --write-tree`) et les commandes
  s'arrêtent d'emblée, sauf `mergit:pack`, qui ne simule rien :

  ```
  Exécution impossible : Git 2.37.1 détecté, 2.38 minimum requis. Vérifiez que git.exe est à jour.
  ```

  Au-delà, git 3 n'ouvrira plus le relais par son seul chemin : `mergit:init`, `mergit:check` et `mergit:merge`
  s'arrêtent en le disant ; `mergit:audit`, `mergit:rollback` et `mergit:log`, qui ne touchent que la prod,
  continuent. Une version de mergit pour git 3 suivra sa sortie.
- **Symfony 7.4.27 au moins, ou 8.1.15 en version 8** : avant, `symfony/process` et `symfony/filesystem`, que mergit appelle directement, ont
  des failles publiées ([CHANGELOG](../CHANGELOG.md#sécurité)).
- **Le serveur n'a besoin ni de Composer, ni d'Internet** : `vendor/` arrive dans l'archive, et le bundle avec lui.
- prod-mergit est développé et testé sous Windows, pour des serveurs IIS.

## Installer le paquet

Le paquet n'est pas publié sur Packagist. Déclarez son dépôt dans le `composer.json` de l'application :

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/clchevrin/prod-mergit" }
    ]
}
```

puis :

```bash
composer require clchevrin/prod-mergit:~1.1 -W
```

`-W` (`--with-all-dependencies`) laisse Composer mettre à jour les paquets Symfony de l'application s'ils sont
antérieurs à la version minimale du bundle (7.4.27, ou 8.1.15 en version 8) ; sans lui, Composer s'arrête et demande de les nommer. La contrainte
`~1.1` prend les correctifs et les versions mineures de la 1.x, jamais une 2.0 : un changement incompatible demande de
changer la contrainte à la main. Elle s'écrit avec `~` plutôt que `^` : sous Windows, l'invite de commandes retire le `^`,
et Composer cherche alors cette version exacte.

### Activer le bundle

Le paquet n'a pas de recipe Flex : la ligne est à ajouter à la main.

```php
// config/bundles.php
return [
    // ...
    Clchevrin\ProdMergit\ProdMergitBundle::class => ['all' => true],
];
```

### Vérifier

```bash
php bin/console list mergit
```

Les sept commandes s'affichent : `mergit:audit`, `mergit:check`, `mergit:init`, `mergit:log`, `mergit:merge`,
`mergit:pack` et `mergit:rollback`.

Comme `mergit:pack` embarque `vendor/`, le bundle arrive de lui-même dans le dossier décompressé, puis dans la
production avec la copie des dépendances : rien à installer sur le serveur.

Étape suivante : [Configuration](configuration.md).

## Développer le bundle à côté d'une application

Pour modifier le bundle en parallèle d'une application, un dépôt de type `path` évite tout aller-retour par le
dépôt distant :

```json
{
    "repositories": [
        { "type": "path", "url": "../chemin/vers/prod-mergit", "options": { "symlink": false } }
    ]
}
```

Après une modification du paquet, commitez-la, puis lancez `composer update` sur lui : la prod ne remplace
`vendor/` que si `composer.lock` a changé, et c'est ce commit que Composer y note. `mergit:pack` le rappelle
quand un paquet a changé depuis son installation ([paquets en dépôt `path`](commandes/pack.md#paquets-en-dépôt-path)).
Avec `"symlink": true`, `vendor/` ne contient qu'un lien vers le dossier du paquet ; `mergit:pack` met ses
fichiers dans l'archive.

## Mettre à jour le paquet

```bash
composer update clchevrin/prod-mergit -W
```

`composer.lock` change : à la livraison suivante, `mergit:merge` propose de copier le nouveau `vendor/` dans la
prod (`vendor/ — composer.lock modifié → copie recommandée`). Les changements de chaque version sont dans le
[CHANGELOG](../CHANGELOG.md).

Dans l'application, `composer audit` liste les dépendances touchées par une faille connue. Depuis Composer 2.9,
`composer update` refuse aussi d'installer une version touchée : gardez Composer à jour (`composer self-update`).

## Venir de la 0.x

La 1.0 est une refonte : aucune compatibilité avec la 0.x n'est assurée.

| 0.x | 1.0 |
|---|---|
| `HOST_REMOTE_DIR` | `MERGIT_RELAY_DIR`, dans le seul `.env.local` du dossier décompressé |
| `HOST_TARGET_DIR` | `MERGIT_TARGET_DIR`, idem |
| `mergit:remote`, `mergit:push` | `mergit:merge`, qui crée ou rebranche le relais, puis y dépose la livraison |
| `mergit:diff`, `mergit:preview` | `mergit:merge --dry-run` |
| `mergit:baseline` | automatique : `mergit:merge` photographie une prod en service sans historique (`Baseline prod`) |
| `mergit:deps` | étape « Dépendances » de `mergit:merge`, `mergit:audit` et `mergit:rollback` |
| `mergit:abort` | `mergit:merge --abort` |
| — | `mergit:init`, et les réglages du projet dans `config/packages/prod_mergit.yaml` |

Pour passer une application en 1.0 :

1. sur le poste de dév, `composer require clchevrin/prod-mergit:~1.1 -W` ;
2. retirez les lignes `HOST_REMOTE_DIR` et `HOST_TARGET_DIR` des `.env.local`, qui ne servent plus ; depuis la
   prod, aucune variable n'est nécessaire ;
3. livrez comme d'habitude : `mergit:pack`, puis dans le dossier décompressé `mergit:init` (chemins du serveur),
   `mergit:check` et `mergit:merge --dry-run` avant `mergit:merge`.

`mergit:merge` reconnaît une prod déjà versionnée. Deux particularités pour ce premier déploiement :

- la dernière livraison de la 0.x ne porte pas de `Source-HEAD` : le garde-fou n'a rien à comparer ;
- un dossier de dépendances copié par l'ancien `mergit:deps` est inconnu du registre : il est archivé sous la
  version d'avant le déploiement avant d'être remplacé, pour que le premier rollback le retrouve.
