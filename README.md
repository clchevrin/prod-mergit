# prod-mergit

Déployer sur un serveur de production coupé du réseau, sans copier-coller à l'aveugle.

Certaines productions n'ont ni SSH, ni accès Internet, ni chaîne d'intégration : le
seul canal est une archive déposée à la main sur le serveur. `prod-mergit` utilise
Git comme moteur de mise à jour dans ce contexte. Le code transite par un **dépôt
relais local** posé sur le serveur, et la fusion dans la production reste relisible
fichier par fichier, avec une protection par défaut contre les suppressions.

Le paquet fournit treize commandes console pour Symfony : huit pour le flux de
déploiement lui-même, cinq pour le contrôler, le relire et revenir en arrière.

## Comment ça marche

Quatre emplacements interviennent. Chaque commande se lance depuis l'un d'eux, et la
plupart travaillent sur ce même dossier — les deux exceptions sont signalées.

```
      A                    B                          C               D
 POSTE DE DÉV      DOSSIER DÉCOMPRESSÉ           RELAIS (bare)    PRODUCTION
 ────────────      ───────────────────           ─────────────    ──────────
 votre projet      copie posée à la main         HOST_REMOTE_DIR  HOST_TARGET_DIR
      │                    │                          │               │
      ╞═══ mergit:pack ══════▶│                          │               │
      │    tout le dossier, .git compris              │               │
      │                    │                          │               │
      │                    ├─── mergit:remote ──────────▶│               │
      │                    │    branche le remote sur C ; réinit du .git
      │                    │                          │               │
      │                    ├─── mergit:preview ─────────▶│               │
      │                    │    ce que le push déposerait             │
      │                    │                          │               │
      │                    ├─── mergit:push ────────────▶│               │
      │                    │    .gitignore respecté ; crée C au besoin
      │                    │                          │               │
      │                    ├─── mergit:baseline ─────────┼──────────────▶│
      │                    │    une seule fois : D vide → clone de C ;
      │                    │    D en service → photographie de l'existant
      │                    │                          │               │
      │                    ├─── mergit:deps ─────────────┼──────────────▶│
      │                    │    vendor/, node_modules/ — hors git
      │                    │                          │               │
      │                    │                          │◀── mergit:diff ──┤
      │                    │                          │   ce que la fusion
      │                    │                          │   apporterait │
      │                    │                          │               │
      │                    │                          │◀── mergit:merge ─┤
      │                    │                          │   fetch + fusion,
      │                    │                          │   sans suppression
```

Une fois la production dotée de son dépôt, les commandes de contrôle et de reprise se
lancent depuis **D**, et n'y touchent qu'à elle :

```
   mergit:check ─── état de l'environnement, n'applique rien

   mergit:diff ──── ce que la fusion apporterait

   mergit:merge ─┬─ aucun conflit ──▶ fusion finalisée
              │
              └─ conflit ────────▶ édition des fichiers, puis :
                                     mergit:audit  compte les marqueurs et commite
                                     mergit:abort  abandonne la fusion en cours

   mergit:rollback ─ défait une fusion déjà commitée (tag de sauvegarde posé avant)

   mergit:log ────── quels déploiements sont passés, du plus récent au plus ancien
```

Le transport se fait par une archive (`mergit:pack`), seul canal disponible quand le
serveur n'a ni SSH ni Internet. Une fois décompressée, cette copie du projet sert de
source au dépôt relais.

Le **code** passe ensuite par Git, ce qui donne un différentiel lisible et un
historique. Les **dépendances** (`vendor/`, `node_modules/`) sont copiées telles
quelles : elles n'ont pas vocation à être fusionnées fichier par fichier, et une prod
sans Internet ne peut de toute façon lancer ni `composer install` ni `npm install`.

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

Les deux variables se déclarent dans le `.env.local` — jamais dans un fichier
versionné, puisque les chemins sont propres à chaque machine.

| Variable | Rôle | Exemple |
|---|---|---|
| `HOST_REMOTE_DIR` | Emplacement du dépôt relais *bare* (**C**). Créé au premier `mergit:push`. | `C:/git/relais-monprojet` |
| `HOST_TARGET_DIR` | Racine de la production (**D**), destination de `mergit:deps` et cible de `mergit:baseline`. | `D:/inetpub/monprojet` |

Elles ne sont pas toutes nécessaires partout :

| Emplacement | `HOST_REMOTE_DIR` | `HOST_TARGET_DIR` |
|---|---|---|
| **A** — poste de dév | inutile | inutile |
| **B** — dossier décompressé | **obligatoire** | **obligatoire** |
| **D** — production | **obligatoire** | facultative |

Sur **A**, seul `mergit:pack` s'exécute et il n'a besoin d'aucune des deux : le
`.env.local` du poste de dév peut rester tel quel. Sur **B**, les deux sont
indispensables — `HOST_REMOTE_DIR` pour pousser vers le relais, `HOST_TARGET_DIR`
parce que `mergit:baseline` et `mergit:deps` visent la production. Sur **D**, seule
`HOST_REMOTE_DIR` sert réellement ; `HOST_TARGET_DIR` n'y est lue que par `mergit:check`,
qui vérifie que le dossier existe.

> **Le point qui casse tout si on le rate :** `HOST_REMOTE_DIR` doit désigner **le
> même dépôt** vu de **B** et vu de **D**. Un chemin qui diverge entre les deux
> `.env.local` est la panne la plus fréquente. `mergit:check`, `mergit:merge` et
> `mergit:remote` la détectent et l'annoncent explicitement.

Un relais correspond à **un projet** : `HOST_REMOTE_DIR` pointe directement sur le
dépôt bare, pas sur un dossier qui en contiendrait plusieurs. Pour déployer deux
projets, prévoyez deux chemins distincts.

### Récapitulatif de mise en place

Le bundle doit être installé et activé dans **deux** applications : celle du poste de
dév — qui devient la copie décompressée **B** après transfert — et celle de la
production **D**. Comme `mergit:pack` embarque `vendor/`, le bundle arrive de lui-même
dans **B** ; en **D**, il arrive par `mergit:deps`.

| | À faire | Une fois pour toutes |
|---|---|---|
| **A** | `composer require`, activer le bundle dans `config/bundles.php` | oui |
| **B** | renseigner `HOST_REMOTE_DIR` et `HOST_TARGET_DIR` dans le `.env.local` | à refaire si le `.env.local` n'est pas transporté |
| **D** | renseigner `HOST_REMOTE_DIR` dans le `.env.local`, activer le bundle | oui |

Le `.env.local` de **B** n'est pas celui de **A** : s'il est ignoré par git, il ne
part pas forcément dans l'archive. Vérifiez-le après chaque décompression — c'est
`mergit:check` qui le dit le plus vite.

Une production encore vierge n'a ni `vendor/` ni `bin/console` : `mergit:baseline` la
peuple depuis le relais et `mergit:deps` y dépose les dépendances, tous deux lancés
depuis **B**. Ce n'est qu'ensuite que **D** peut exécuter ses propres commandes.

## Les commandes

### `mergit:pack` — poste de dév

Archive l'intégralité du projet dans un zip prêt à être transporté sur le serveur.

```bash
php bin/console mergit:pack
php bin/console mergit:pack D:/transferts
php bin/console mergit:pack D:/transferts/livraison-du-jour.zip
```

| Paramètre | Effet |
|---|---|
| `destination` (optionnel) | Dossier de sortie, ou chemin complet du `.zip`. Par défaut : la racine du projet. Un chemin relatif est résolu depuis le projet. |

L'archive contient le **dossier du projet lui-même**, et non son contenu en vrac :

```
monprojet-20260804-153012.zip
  └── monprojet/
        ├── src/
        ├── vendor/
        └── ...
```

Tout est embarqué, sans exception : le code, `vendor/`, `node_modules/` et `.git`.
Le `.git` compte : c'est lui qui permet au `mergit:push` lancé depuis le dossier
décompressé de repartir de l'historique existant, au lieu d'en recréer un neuf à
chaque transfert — ce qui obligerait ensuite chaque fusion à accepter des histoires
non liées.

Deux exceptions, volontaires et annoncées en fin d'exécution : les liens symboliques
(leur cible n'a pas de sens sur une autre machine, et ils feraient boucler le
parcours) et les archives déjà produites par la commande, qui grossiraient sinon à
chaque passage. `-v` en donne le détail.

### `mergit:remote` — dans le dossier décompressé

Branche la copie décompressée sur le relais.

```bash
php bin/console mergit:remote
php bin/console mergit:remote mon-relais
```

| Paramètre | Effet |
|---|---|
| `name` (optionnel) | Nom du remote, même résolution que pour `mergit:push`. |

Le `.git` trouvé dans le dossier décompressé vient du poste de dév : son remote pointe
sur GitHub, ou sur un chemin du poste de dév — jamais sur le relais du serveur. Il
arrive aussi qu'il n'y ait pas de `.git` du tout, supprimé avant la mise en archive ou
après la décompression. La commande traite ces deux cas :

- dépôt présent → l'URL du remote est posée sur `HOST_REMOTE_DIR` ;
- dépôt absent → le dépôt est réinitialisé sur `main`, puis le remote ajouté.

Elle ne commite pas, ne pousse pas, et ne crée pas le relais. Elle dit au passage ce
qu'elle trouve au bout de `HOST_REMOTE_DIR`, ce qui oriente la suite : un relais déjà
peuplé se relit avec `mergit:preview`, un relais absent sera créé par `mergit:push`.

> Un dépôt réinitialisé repart d'une **histoire neuve**. Si le relais a déjà reçu des
> commits, `mergit:push` sera refusé — les deux historiques n'ont aucun ancêtre commun.
> La commande le signale immédiatement plutôt que de laisser le push échouer. Dans ce
> cas, repartez d'une archive `mergit:pack` contenant le `.git` du poste de dév.

### `mergit:preview` — dans le dossier décompressé, avant de pousser

Compare le dossier décompressé au relais et détaille ce que `mergit:push` enverrait.

```bash
php bin/console mergit:preview
```

| Paramètre | Effet |
|---|---|
| `name` (optionnel) | Nom du remote, même résolution que pour `mergit:push`. |

C'est le pendant de `mergit:diff`, un cran plus tôt dans la chaîne : `mergit:diff` se lance
en prod et montre ce que la fusion apporterait, `mergit:preview` se lance sur le serveur
et montre ce que l'envoi déposerait sur le relais — nouveaux fichiers, modifications,
renommages, suppressions.

La comparaison porte sur le **contenu réel du dossier**, et pas seulement sur ce qui y
est commité : c'est bien ce que `mergit:push` enverrait, puisqu'il commence par un
`git add -A`. Le `.gitignore` est respecté, `vendor/` et `node_modules/` restent donc
en dehors. L'inventaire est construit dans un index git jetable : l'index du dépôt
n'est pas modifié, aucun fichier n'est touché.

Deux avertissements valent le détour :

- les fichiers présents sur le relais et absents du dossier partiraient comme des
  **suppressions** — le signe habituel d'une archive incomplète ;
- si le relais a des commits absents du dossier, l'archive décompressée est
  **périmée** et `mergit:push` sera refusé (non fast-forward). Mieux vaut repartir d'un
  `mergit:pack` à jour que de forcer l'envoi.

### `mergit:push` — poste de dév

Commite l'état courant du projet et le pousse vers le relais. Crée le dépôt du
projet et le relais s'ils n'existent pas encore.

```bash
php bin/console mergit:push
php bin/console mergit:push mon-relais -m "Correctif facturation"
```

| Paramètre | Effet |
|---|---|
| `name` (optionnel) | Nom du remote. Par défaut : dernier segment de `HOST_REMOTE_DIR`, sinon le champ `name` du `composer.json`, sinon le nom du dossier. |
| `-m`, `--message` | Message de commit. Par défaut : `Déploiement <date>`. |

Le `.gitignore` du projet est respecté : `vendor/` et `node_modules/` restent en
dehors de Git.

### `mergit:merge` — production

Récupère le relais et fusionne dans la production. Recrée le `.git` et le remote
s'ils ont disparu.

```bash
php bin/console mergit:merge
php bin/console mergit:merge --delete
```

| Paramètre | Effet |
|---|---|
| `name` (optionnel) | Nom du remote, même résolution que pour `mergit:push`. |
| `--delete` | Laisse les suppressions faites en dév se propager. |

**Par défaut, aucune suppression n'est propagée.** Un fichier effacé côté dév est
restauré en production. C'est volontairement conservateur : sur une prod qu'on ne
peut pas restaurer facilement, mieux vaut un fichier orphelin qu'un fichier manquant.
Utilisez `--delete` quand vous voulez réellement aligner la prod.

Les modifications faites directement sur le serveur et non commitées sont
automatiquement enregistrées avant la fusion, sous le message `Delta prod` — sans
quoi Git refuserait de fusionner.

En cas de conflit, la commande liste les fichiers concernés et s'arrête. Éditez-les,
puis lancez `mergit:audit`.

### `mergit:audit` — production, après un conflit

Compte les marqueurs `<<<<<<<` restants, fichier par fichier. Tant qu'il en reste,
elle affiche la liste. Quand tout est résolu, elle crée le commit de fusion final.

```bash
php bin/console mergit:audit
```

### `mergit:deps` — copie des dépendances

Copie en **miroir** les dossiers de dépendances vers la production : ce qui a
disparu de la source disparaît de la destination.

```bash
php bin/console mergit:deps
php bin/console mergit:deps assets-compiles
```

| Paramètre | Effet |
|---|---|
| `dirs` (optionnel, multiple) | Dossiers à copier. Par défaut : `vendor` et `node_modules`. |

### `mergit:baseline` — une seule fois, depuis le dossier décompressé

Prépare une production qui n'a pas encore de dépôt Git : initialisation, remote vers
le relais, première récupération.

```bash
php bin/console mergit:baseline
```

| Paramètre | Effet |
|---|---|
| `name` (optionnel) | Nom du remote, même résolution que pour `mergit:push`. |

C'est la **seule commande du flux prod à ne pas travailler dans le dossier d'où on la
lance** : elle agit sur `HOST_TARGET_DIR`. La raison est mécanique — si la production
a besoin d'une baseline, c'est qu'elle n'a pas encore de dépôt, donc peut-être pas non
plus de `bin/console` ni de `vendor/`. On ne peut pas ouvrir un terminal utile dans un
dossier qui ne contient pas encore l'application. Elle se lance donc depuis la copie
décompressée, et vise la prod.

La suite dépend de ce qu'elle trouve :

- **production vierge** (aucun fichier) — elle reçoit directement le contenu du
  relais et devient un clone à part entière. Rien ne peut être écrasé, puisqu'il n'y
  a rien. Bénéfice durable : les déploiements suivants seront de simples avances
  rapides, sans histoires non liées ni conflit artificiel ;
- **production déjà en service** (des fichiers, mais pas de dépôt) — son état actuel
  est photographié dans un commit `Baseline prod` et devient le point de départ. Rien
  n'est écrasé, et la commande s'arrête là : confronter cet état au relais est le
  travail de `mergit:merge`.

Si la production possède déjà un `.git`, la commande refuse de s'exécuter — la
baseline a déjà été posée, c'est `mergit:merge` qu'il faut lancer, depuis la production.

## Contrôler, relire, revenir en arrière

### `mergit:check` — avant toute opération

Passe l'environnement en revue sans rien appliquer : `git` dans le `PATH`, variables
définies, relais valide, remote aligné sur `HOST_REMOTE_DIR`, fusion restée en
suspens, écart de commits avec le relais.

```bash
php bin/console mergit:check
```

C'est la commande qui attrape la panne la plus fréquente — un `HOST_REMOTE_DIR` qui
diverge entre les deux `.env.local` — avant qu'on ne touche à la production. Elle
sort en échec s'il reste un point bloquant, donc elle s'utilise aussi dans un script.

### `mergit:diff` — relire avant de fusionner

Affiche les commits en attente sur le relais et les fichiers qui seraient ajoutés,
modifiés, renommés ou supprimés. Rien n'est appliqué : la récupération se fait vers
`FETCH_HEAD`, sans toucher à la configuration du dépôt.

```bash
php bin/console mergit:diff
```

| Paramètre | Effet |
|---|---|
| `name` (optionnel) | Nom du remote, même résolution que pour `mergit:push`. |

Les suppressions sont listées à part, avec le rappel que `mergit:merge` les bloque par
défaut.

### `mergit:abort` — sortir d'une fusion en conflit

Abandonne la fusion en cours et remet les fichiers dans l'état qu'ils avaient juste
avant, marqueurs de conflit compris.

```bash
php bin/console mergit:abort
```

Le commit `Delta prod` créé par `mergit:merge` est conservé : il protège les
modifications faites directement sur le serveur.

### `mergit:rollback` — défaire une fusion terminée

Repère le dernier commit de fusion, montre ce qui va être retiré, demande
confirmation, pose un tag `avant-rollback-<horodatage>` puis ramène la production à
son état antérieur.

```bash
php bin/console mergit:rollback
```

L'opération reste réversible grâce au tag. En revanche, seul ce qui est suivi par Git
revient en arrière : les dépendances copiées par `mergit:deps` restent dans la version
déployée. Pour une fusion **non terminée**, c'est `mergit:abort` qu'il faut.

### `mergit:log` — quelle version est en production

Liste les commits de fusion, c'est-à-dire les déploiements, du plus récent au plus
ancien. Le dernier commit du dépôt est rappelé à part, car il peut être postérieur
(un `Delta prod`).

```bash
php bin/console mergit:log
php bin/console mergit:log 30
```

| Paramètre | Effet |
|---|---|
| `limit` (optionnel) | Nombre de déploiements affichés. Par défaut : `10`. |

## Qui tourne où

| | Emplacement | Se lance depuis là |
|---|---|---|
| **A** | poste de dév | `mergit:pack` |
| **B** | dossier décompressé sur le serveur | `mergit:remote`, `mergit:preview`, `mergit:push`, `mergit:baseline`, `mergit:deps` |
| **C** | dépôt relais *bare* (`HOST_REMOTE_DIR`) | rien — c'est une destination |
| **D** | racine de la prod (`HOST_TARGET_DIR`) | `mergit:check`, `mergit:diff`, `mergit:merge`, `mergit:audit`, `mergit:abort`, `mergit:rollback`, `mergit:log` |

Chaque commande travaille dans le dossier d'où on la lance, à deux exceptions près
qui se lancent depuis **B** mais écrivent dans **D** : `mergit:deps`, qui copie les
dépendances, et `mergit:baseline`, parce qu'une prod encore vierge n'a pas de
`bin/console` à exécuter.

## Premier déploiement

```bash
# A — poste de dév
php bin/console mergit:pack       # archive de transfert

# B — serveur, dans le dossier décompressé
php bin/console mergit:remote     # y a-t-il un relais au bout de HOST_REMOTE_DIR ?
php bin/console mergit:preview    # relecture de ce qui partirait
php bin/console mergit:push       # crée le relais au besoin, et envoie
php bin/console mergit:baseline   # prépare la prod (agit sur D)
php bin/console mergit:deps       # copie vendor/ et node_modules/ vers D

# D — production
cd D:/inetpub/monprojet
php bin/console mergit:check      # contrôle de l'environnement
php bin/console mergit:diff       # relecture de ce qui va changer
php bin/console mergit:merge
php bin/console mergit:audit      # seulement s'il y a eu des conflits
```

`mergit:baseline` ne sert qu'une fois : les déploiements suivants reprennent la même
séquence sans elle.

En cas de problème : `mergit:abort` pendant une fusion en conflit, `mergit:rollback` une
fois la fusion terminée.

## À plusieurs sur le même relais

Le relais est un dépôt *bare* : il n'a pas de copie de travail, donc il ne fusionne
jamais rien. Il accepte une référence ou il la refuse. **Une divergence entre deux
postes de dév ne peut pas l'abîmer.**

Si un collègue a déjà poussé et que votre archive ne descend pas de son commit, le
push est refusé :

```
 ! [rejected]        HEAD -> main (non-fast-forward)
```

Le refus est atomique : le relais reste exactement dans l'état où il était, sans rien
garder de la tentative. La production peut donc continuer à déployer ce qui s'y
trouve déjà — le blocage d'un poste n'immobilise pas le déploiement.

`mergit:preview`, lancé dans le dossier décompressé, annonce ce refus **avant** qu'il ne
se produise : il compte les commits présents sur le relais et absents de la copie, et
recommande de repartir d'une archive à jour plutôt que de forcer.

### La réconciliation se fait sur le poste de dév

Vous récupérez le travail de votre collègue par votre dépôt habituel (GitHub, GitLab,
un partage réseau…), vous résolvez là où vous avez vos outils, puis vous refaites un
`mergit:pack`. Le push passe alors, et le relais contient les deux contributions.

> **Ne fusionnez pas le relais dans le dossier décompressé.** Mécaniquement, ça
> marche. Mais `mergit:merge` y appliquerait sa protection contre les suppressions —
> conçue pour la production, où un fichier manquant coûte plus cher qu'un fichier
> orphelin. Elle restaurerait silencieusement les fichiers que votre collègue avait
> volontairement supprimés, avant de les repousser sur le relais.

### Le délai est le vrai facteur de risque

Le refus de push, lui, se règle en une commande. Les conflits, eux, grossissent avec
l'attente, et à deux endroits :

- **sur le poste de dév**, à la récupération du travail des autres — c'est du git
  ordinaire, mais plus l'écart entre deux archives est grand, plus la fusion a de
  chances de porter sur les mêmes fichiers ;
- **en production**, entre un correctif appliqué directement sur le serveur et les
  déploiements accumulés. Le correctif devient un commit `Delta prod` ; si le
  déploiement suivant arrive après plusieurs versions d'écart, il touchera plus
  probablement les mêmes lignes :

```
ligne A
<<<<<<< HEAD
HOTFIX prod
=======
ligne B modifiée v3
>>>>>>> relais/main
ligne C
```

D'où la règle qui vaut pour les deux : packez depuis une branche à jour, et déployez
souvent. Un déploiement fréquent est un déploiement sans histoire.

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
- l'extension PHP `zip` (pour `mergit:pack`)
- Symfony 6.4 ou 7.x
- `git` accessible dans le `PATH`, côté dév **et** côté production

## Licence

Distribué sous [EUPL-1.2](LICENSE) — licence publique de l'Union européenne,
homologuée pour les administrations françaises. Usage libre ; toute redistribution
d'une version modifiée doit rester sous la même licence, avec mention des
modifications.

Copyright (c) 2026 Communauté d'agglomération du Saint-Quentinois
