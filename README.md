# prod-mergit

Déployer sur un serveur de production coupé du réseau, sans copier-coller à l'aveugle.

Certaines productions n'ont ni SSH, ni accès Internet, ni chaîne d'intégration : le
seul canal est une archive déposée à la main sur le serveur. `prod-mergit` utilise
Git comme moteur de mise à jour dans ce contexte. Le code transite par un **dépôt
relais local** posé sur le serveur, et la fusion dans la production reste relisible
fichier par fichier, avec une protection par défaut contre les suppressions.

Le paquet fournit quatre commandes console pour Symfony.

## Comment ça marche

```
   POSTE DE DÉV                    SERVEUR (hors réseau)
   ────────────                    ─────────────────────

   projet                          relais (bare)          production
     │                                  │                      │
     │  git:push ────────────────────▶  │                      │
     │  (le code, .gitignore respecté)  │                      │
     │                                  │  ◀──── git:merge ────│
     │                                  │   (fetch + fusion)   │
     │  git:deps ──────────────────────────────────────────▶   │
     │  (vendor/, node_modules/ : copie directe)               │
                                                               │
                                        git:audit ────────────▶│
                                        (reprise après conflit)
```

Le **code** passe par Git, ce qui donne un différentiel lisible et un historique.
Les **dépendances** (`vendor/`, `node_modules/`) sont copiées telles quelles : elles
n'ont pas vocation à être fusionnées fichier par fichier, et une prod sans Internet
ne peut de toute façon lancer ni `composer install` ni `npm install`.

## Installation

Le paquet n'est pas publié sur Packagist. Déclarez le dépôt dans le `composer.json`
de l'application :

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/clchevrin/prod-mergit" }
    ]
}
```

puis :

```bash
composer require clchevrin/prod-mergit
```

Pour développer le bundle en parallèle d'une application, un dépôt de type `path`
évite tout aller-retour par le dépôt distant — les modifications sont actives
immédiatement :

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../chemin/vers/prod-mergit",
            "options": { "symlink": true }
        }
    ]
}
```

### Activation du bundle

Symfony ne parcourt pas `vendor/` à la recherche de commandes : il lit la liste des
bundles déclarés. Le paquet n'ayant pas de recipe Flex, la ligne est à ajouter à la
main :

```php
// config/bundles.php
return [
    // ...
    Clchevrin\ProdMergit\ProdMergitBundle::class => ['all' => true],
];
```

Vérifiez ensuite que les commandes répondent :

```bash
php bin/console list git
```

### Variables d'environnement

Les deux variables sont **obligatoires**. Elles se déclarent dans le `.env.local` de
chaque environnement — jamais dans un fichier versionné, puisque les chemins sont
propres à chaque machine.

| Variable | Rôle | Exemple |
|---|---|---|
| `HOST_REMOTE_DIR` | Emplacement du dépôt relais *bare*. Créé automatiquement au premier `git:push`. | `C:/git/relais-monprojet` |
| `HOST_TARGET_DIR` | Racine de la production, destination de `git:deps`. | `D:/inetpub/monprojet` |

> **Le point qui casse tout si on le rate :** `HOST_REMOTE_DIR` doit désigner **le
> même dépôt** vu du poste de dév et vu de la production. Un chemin qui diverge
> entre les deux `.env.local` est la panne la plus fréquente. `git:merge` la détecte
> et l'annonce explicitement.

Un relais correspond à **un projet** : `HOST_REMOTE_DIR` pointe directement sur le
dépôt bare, pas sur un dossier qui en contiendrait plusieurs. Pour déployer deux
projets, prévoyez deux chemins distincts.

## Les commandes

### `git:push` — poste de dév

Commite l'état courant du projet et le pousse vers le relais. Crée le dépôt du
projet et le relais s'ils n'existent pas encore.

```bash
php bin/console git:push
php bin/console git:push mon-relais -m "Correctif facturation"
```

| Paramètre | Effet |
|---|---|
| `name` (optionnel) | Nom du remote. Par défaut : dernier segment de `HOST_REMOTE_DIR`, sinon le champ `name` du `composer.json`, sinon le nom du dossier. |
| `-m`, `--message` | Message de commit. Par défaut : `Déploiement <date>`. |

Le `.gitignore` du projet est respecté : `vendor/` et `node_modules/` restent en
dehors de Git.

### `git:merge` — production

Récupère le relais et fusionne dans la production. Recrée le `.git` et le remote
s'ils ont disparu.

```bash
php bin/console git:merge
php bin/console git:merge --delete
```

| Paramètre | Effet |
|---|---|
| `name` (optionnel) | Nom du remote, même résolution que pour `git:push`. |
| `--delete` | Laisse les suppressions faites en dév se propager. |

**Par défaut, aucune suppression n'est propagée.** Un fichier effacé côté dév est
restauré en production. C'est volontairement conservateur : sur une prod qu'on ne
peut pas restaurer facilement, mieux vaut un fichier orphelin qu'un fichier manquant.
Utilisez `--delete` quand vous voulez réellement aligner la prod.

Les modifications faites directement sur le serveur et non commitées sont
automatiquement enregistrées avant la fusion, sous le message `Delta prod` — sans
quoi Git refuserait de fusionner.

En cas de conflit, la commande liste les fichiers concernés et s'arrête. Éditez-les,
puis lancez `git:audit`.

### `git:audit` — production, après un conflit

Compte les marqueurs `<<<<<<<` restants, fichier par fichier. Tant qu'il en reste,
elle affiche la liste. Quand tout est résolu, elle crée le commit de fusion final.

```bash
php bin/console git:audit
```

### `git:deps` — copie des dépendances

Copie en **miroir** les dossiers de dépendances vers la production : ce qui a
disparu de la source disparaît de la destination.

```bash
php bin/console git:deps
php bin/console git:deps assets-compiles
```

| Paramètre | Effet |
|---|---|
| `dirs` (optionnel, multiple) | Dossiers à copier. Par défaut : `vendor` et `node_modules`. |

## Premier déploiement

La production n'a pas encore de dépôt Git. Une seule fois, à la main sur le serveur :

```bash
cd /chemin/vers/la/prod
git init
git add -A
git commit -m "Baseline prod"
git remote add mon-relais "/chemin/vers/le/relais"
git fetch mon-relais
git merge mon-relais/main --allow-unrelated-histories
```

`git:push` affiche ces commandes en fin d'exécution, avec vos chemins déjà
substitués.

Les déploiements suivants se résument à :

```bash
# poste de dév
php bin/console git:push

# production
php bin/console git:deps
php bin/console git:merge
php bin/console git:audit   # seulement s'il y a eu des conflits
```

## Verbosité

| Niveau | Ce qui s'affiche |
|---|---|
| normal | Les étapes et leur résultat |
| `-v` | En plus, chaque commande `git` exécutée |
| `-vv` | En plus, la sortie brute de chaque commande `git` |

## Développement

```bash
composer install
composer test
```

La suite monte de vrais dépôts Git dans un dossier temporaire : les tests
d'intégration vérifient le cycle complet dév → relais → prod, dont la protection
contre les suppressions. Comptez environ deux minutes.

## Prérequis

- PHP 8.1 ou supérieur
- Symfony 6.4 ou 7.x
- `git` accessible dans le `PATH`, côté dév **et** côté production

## Licence

Distribué sous [EUPL-1.2](LICENSE) — licence publique de l'Union européenne,
homologuée pour les administrations françaises. Usage libre ; toute redistribution
d'une version modifiée doit rester sous la même licence, avec mention des
modifications.

Copyright (c) 2026 Communauté d'agglomération du Saint-Quentinois
