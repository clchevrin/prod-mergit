# prod-mergit

[![PHP 8.2 et plus](https://img.shields.io/badge/PHP-8.2%20et%20plus-777bb4)](#prérequis)
[![Symfony 7.4](https://img.shields.io/badge/Symfony-7.4-000000)](#prérequis)
[![git 2.38 à 2.x](https://img.shields.io/badge/git-2.38%20%C3%A0%202.x-f05032)](#prérequis)

Déployer une application Symfony sur un serveur coupé du réseau, sans copier-coller à l'aveugle.

Certaines productions n'ont ni SSH, ni accès Internet, ni chaîne d'intégration : le seul canal
est une archive déposée à la main sur le serveur. `prod-mergit` se sert de git comme moteur de
mise à jour dans ce contexte. Le code transite par un **dépôt relais** posé sur le serveur. La
fusion dans la production se **simule** d'abord, puis s'applique **après confirmation**, avec un
suivi des conflits et un **retour arrière**. Les dépendances (`vendor/`, …) sont archivées à
chaque version.

Sept commandes console : `mergit:init` pour configurer (poste de dév ou serveur) ; `mergit:pack`
sur le poste de dév ; `mergit:check`, `mergit:merge`,
`mergit:audit`, `mergit:rollback` et `mergit:log` sur le serveur.

## Comment ça marche

Quatre emplacements interviennent :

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

- **La livraison part de B**, le dossier décompressé : les deux chemins propres au serveur vivent
  dans son `.env.local`. `mergit:audit`, `mergit:rollback` et `mergit:log` se lancent depuis B
  comme depuis la production elle-même : ils travaillent toujours sur la prod. Les réglages du
  projet (taille de l'archive, exclusions, …) sont dans un YAML versionné.
- **Le code passe par git** : chaque livraison est un commit sur le relais, chaque déploiement
  un commit de fusion dans la production. Ce que contient B fait foi, `.gitignore` respecté.
- **Les dépendances passent à côté** : `vendor/`, `node_modules/` et `assets/vendor/` sont
  copiés depuis B, après confirmation, et archivés en prod à chaque version de leur fichier de
  lock. Un rollback les retrouve.

## Installation

Le paquet n'est pas publié sur Packagist. Déclarez le dépôt dans le `composer.json` de
l'application :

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

Pour développer le bundle en parallèle d'une application, un dépôt de type `path` évite tout
aller-retour par le dépôt distant :

```json
{
    "repositories": [
        { "type": "path", "url": "../chemin/vers/prod-mergit", "options": { "symlink": false } }
    ]
}
```

Après une modification du paquet, commitez-la, puis lancez `composer update` sur lui : la prod ne remplace
`vendor/` que si `composer.lock` a changé, et c'est ce commit que Composer y note. `mergit:pack` le
rappelle quand un paquet a changé depuis son installation. Avec `"symlink": true`, `vendor/` ne contient
qu'un lien vers le dossier du paquet ; `mergit:pack` met ses fichiers dans l'archive.

### Activation du bundle

Le paquet n'a pas de recipe Flex : la ligne est à ajouter à la main.

```php
// config/bundles.php
return [
    // ...
    Clchevrin\ProdMergit\ProdMergitBundle::class => ['all' => true],
];
```

```bash
php bin/console list mergit
```

Comme `mergit:pack` embarque `vendor/`, le bundle arrive de lui-même dans le dossier décompressé,
puis dans la production avec la copie des dépendances.

### Configuration

La configuration se partage selon ce qui la fait changer : les **chemins** changent d'un serveur à
l'autre, les **réglages** changent avec le projet.

#### Chemins du serveur : `.env.local` de B

Deux variables, dans le `.env.local` du **dossier décompressé (B)** — jamais dans un fichier
versionné : une recette et une prod sur deux serveurs n'ont pas les mêmes chemins, et déplacer le
relais ne doit pas demander une nouvelle livraison.

| Variable | Rôle | Exemple |
|---|---|---|
| `MERGIT_RELAY_DIR` | Relais *bare* (**C**) : un dossier dédié, absent ou vide la première fois. `mergit:merge` le crée. | `C:/git/relay` |
| `MERGIT_TARGET_DIR` | Racine de la production (**D**). | `C:/var/www` |

`mergit:pack` emporte tout le projet, `.env.local` du poste de dév compris : le `.env.local` de B
est une copie de celui du poste. Les deux lignes peuvent donc être renseignées une fois pour toutes
sur le poste, ou dans B après décompression. `mergit:init` les écrit pour vous, et `mergit:check`
dit tout de suite s'il en manque.

Depuis la production, aucune variable n'est nécessaire : sans `MERGIT_TARGET_DIR`, `check`,
`audit`, `rollback`, `log` et `merge --abort` travaillent sur le dossier courant, **s'il s'agit
d'une prod déployée par mergit**. mergit la marque à l'installation, à la « Baseline prod » et à
chaque fusion (`git config mergit.prod true`, dans la configuration locale du dépôt : rien n'est
versionné). Ailleurs (poste de dév, dossier décompressé dont le `.env.local` n'est pas renseigné),
ces commandes s'arrêtent et disent quoi renseigner.

Un relais correspond à **un projet** : `MERGIT_RELAY_DIR` désigne directement le dépôt bare. Pour
deux projets, deux chemins.

Le relais, la prod et le dossier décompressé sont trois dossiers **séparés** : placés l'un dans l'autre,
mergit prendrait les fichiers de l'un pour ceux de l'autre. `init`, `check` et `merge` le refusent.

#### Le `.gitignore` du projet

Le projet n'a pas besoin d'être un dépôt git : `mergit:merge` crée lui-même le dépôt dans le
dossier décompressé. En revanche, c'est son **`.gitignore`** qui décide de ce qui est livré.

Les dossiers de dépendances qu'utilise le projet (`vendor/`, `node_modules/`, `assets/vendor/`,
dès que le dossier ou son fichier lock existe) doivent y être ignorés : ils ne passent pas par
git, mergit les archive à part en prod. `mergit:pack`, `mergit:merge` et `mergit:check`
s'arrêtent sinon, en donnant les lignes à ajouter :

```
Le .gitignore du projet n'ignore pas vendor/.
… Ajoutez au .gitignore :
  /vendor/
```

Le `.gitignore` du skeleton Symfony convient. Pour le reste (`var/`, `.env.local`…), mergit ne
vérifie rien : c'est le choix du projet.

#### Le `.gitignore` de la prod

Dès qu'une prod existe, c'est **son** `.gitignore` qui dit quels fichiers lui appartiennent. Cas concret :
en dév, la ligne `/.env.local` disparaît du `.gitignore`. Le `.env.local` du poste entre alors dans la
livraison, et remplacerait celui du serveur. Git n'en garde aucune copie : `mergit:merge` demande donc
avant.

```
Lignes du .gitignore de la prod absentes de la livraison :
 * /.env.local
La livraison remplacerait ces fichiers, sans retour arrière possible :
 * .env.local
 Est-ce volontaire ? Les remplacer ? [o/N]
```

- **Oui** : les fichiers de la livraison remplacent ceux de la prod, et sont désormais versionnés.
- **Non** (et en `-n`) : la prod garde les siens, le reste est livré. La réponse est retenue dans
  `.mergit/gitignore`, en prod : la question ne revient pas, et le rapport rappelle ce qui est gardé. Pour
  changer d'avis, supprimez le fichier du serveur : la livraison suivante apportera le sien.

Sans fichier en danger, les lignes absentes sont seulement affichées. Une nouvelle prod n'a rien à
protéger : tout est copié. Un fichier que la dév ignore aussi, mais ajouté de force à git
(`git add --force`), est livré sans question.

#### Réglages du projet : `config/packages/prod_mergit.yaml`

Facultatif et versionné : le même sur le poste et sur tous les serveurs. `mergit:init` l'écrit
pour vous.

```yaml
# config/packages/prod_mergit.yaml
prod_mergit:
    pack:
        max_size: 500M          # au-delà, l'archive est supprimée et mergit:pack échoue
        exclude:                # laissés hors de l'archive (ignorés par le .gitignore)
            - var/cache
            - var/log
    dependencies:
        keep: 3                 # versions gardées par dossier dans .mergit/deps
    post_deploy:                # proposées en [o/N] après la fusion, dans l'ordre
        - doctrine:migrations:migrate
```

| Clé | Par défaut | Effet |
|---|---|---|
| `pack.max_size` | aucune limite | Taille maximale du zip, comme dans php.ini (`800K`, `500M`, `2G`). |
| `pack.exclude` | rien | Chemins relatifs à la racine, dossiers ou fichiers, casse ignorée, sans joker (`*`, `?`). |
| `dependencies.keep` | tout garder | Nombre de versions gardées par dossier de dépendances (au moins 1). |
| `post_deploy` | rien | Commandes du `bin/console` de la prod, avec leurs arguments. |

Une clé inconnue ou une valeur refusée (exclusion de `vendor`, `keep: 0`…) arrête la construction
du conteneur avec un message qui la désigne.

### Prérequis

- PHP 8.2 ou supérieur, avec l'extension `zip` (archives de transfert et de dépendances) ;
- Symfony 7.4 ;
- **git 2.38 à 2.x** sur le serveur. En dessous, la simulation n'existe pas (`git merge-tree
  --write-tree`) et chaque commande s'arrête d'emblée. Au-delà, git 3 n'ouvrira plus le relais par son
  seul chemin : `init`, `check` et `merge` s'arrêtent en le disant ; `audit`, `rollback` et `log`, qui ne
  touchent que la prod, continuent. Une version de mergit pour git 3 suivra sa sortie.

## Déployer, pas à pas

```bash
# A — poste de dév
php bin/console mergit:init                          # une fois : réglages, et chemins si connus
php bin/console mergit:pack

# B — serveur, dans le dossier décompressé
php bin/console mergit:init                          # si les chemins du serveur manquent
php bin/console mergit:check                         # rien ne bloque ?
php bin/console mergit:merge --dry-run               # ce que la fusion changerait
php bin/console mergit:merge -m "Correctif contact"  # fusion, dépendances, cache, assets
php bin/console mergit:audit                         # seulement si des conflits attendent
```

Le premier déploiement et les suivants suivent la même séquence : `mergit:merge` reconnaît une
prod nouvelle, une prod en service sans historique git, ou une prod déjà versionnée.

En cas de problème : `mergit:merge --abort` pendant une fusion en conflit, `mergit:rollback` une
fois la fusion terminée.

## Les commandes

Chaque question est posée en `[o/N]` : « non » par défaut, et d'office en mode non interactif
(`-n`). **Rien de ce qui modifie le relais ou la production n'est appliqué sans un « o ».** Seule
exception, la proposition d'un `.gitattributes` par `mergit:pack`, en `[O/n]` : elle n'écrit que dans
le projet du poste (et en `-n`, rien n'est écrit).

### `mergit:init` — poste de dév ou dossier décompressé

Pose les questions de configuration, puis écrit après confirmation. Refusée dans une prod, et en
`-n`.

1. **Chemins du serveur** : relais et prod. Chaque réponse est contrôlée (chemin absolu, relais
   absent, vide ou bare, prod différente de ce dossier). Sans réponse, la variable est écrite vide :
   pratique sur le poste quand on ne les connaît pas encore. Dans `.env.local`, seules ces deux
   lignes changent (remplacées sur place, ou ajoutées) ; le fichier est créé s'il manque. Les
   chemins sont écrits avec des `/` et entre apostrophes.
2. **Réglages du projet** : `max_size`, exclusions, `keep`, `post_deploy`, contrôlés avec les mêmes
   règles que le reste (exclusion ignorée par le `.gitignore`, `keep` au moins 1…). Les listes se
   saisissent séparées par `|` (`var/cache | var/log`), les commandes sans `php bin/console`. Le fichier complet s'affiche avant la confirmation ; s'il
   existe déjà, il est **réécrit** (les commentaires ajoutés à la main sont perdus).

Chaque question propose la valeur en place : Entrée la garde, `-` la vide, `?` affiche un exemple et
le format attendu, puis repose la question.

### `mergit:pack` — poste de dév

Archive l'intégralité du projet dans un zip prêt à être transporté sur le serveur.

```bash
php bin/console mergit:pack
php bin/console mergit:pack D:/transferts
php bin/console mergit:pack D:/transferts/livraison-du-jour.zip
php bin/console mergit:pack --exclude=public/uploads --max-size=1G
php bin/console mergit:pack --no-config
```

| Paramètre | Effet |
|---|---|
| `destination` (optionnel) | Dossier de sortie, ou chemin complet du `.zip`. Par défaut : la racine du projet. |
| `--max-size` | Remplace `pack.max_size` pour ce lancement ; `0` lève la limite. Sans valeur : celle du YAML. |
| `--exclude` | **S'ajoute** à `pack.exclude` (répétable). Sans valeur : ignorée. |
| `--no-config` | Ignore le YAML : seules les options comptent. |

Rien de renseigné (ni option, ni YAML) : pas de limite de taille, pas d'exclusion.

L'archive contient le **dossier du projet lui-même** (`monprojet-20261208-153012.zip` →
`monprojet/…`), et tout ce qu'il contient : le code, `vendor/`, `node_modules/` et `.git`. Le
`.git` compte : c'est grâce à lui que la livraison vérifie que l'archive contient la dernière
livraison (voir [À plusieurs sur le même relais](#à-plusieurs-sur-le-même-relais)). Sont laissés
de côté, et annoncés en fin d'exécution : les exclusions, les liens et les archives déjà produites, où
qu'elles soient dans le projet.

**Archives précédentes.** Si la destination contient déjà des archives de ce projet, la commande les annonce
(nom, taille, date), puis la nouvelle les remplace toutes. Elles ne sont supprimées qu'une fois celle-ci
complète et acceptée. Pour en garder une, déplacez-la.

**Paquets en dépôt `path`.** Un paquet qui n'est qu'un lien dans `vendor/` part avec ses fichiers, sans son
`.git`, son `vendor/` ni son `node_modules/`. S'il a changé depuis son installation, la commande ne s'arrête
pas, mais rappelle le `composer update` à lancer : sans lui, la prod garderait l'ancienne version.

**Dépendances installées.** Chaque dossier de dépendances doit contenir ce qu'attend son fichier de lock :
la prod l'archive sous la version de ce fichier, et les livraisons suivantes le croiraient à jour. Cas
concret : un collègue ajoute dompdf (`composer require`) et pousse `composer.lock` ; vous le récupérez,
oubliez `composer install`, et livrez le premier. La commande compare le fichier de lock au relevé que
tient l'outil d'installation, et refuse l'archive en cas d'écart :

| Dossier | Fichier de lock | Relevé de l'installation | À lancer |
|---|---|---|---|
| `vendor/` | `composer.lock` | `vendor/composer/installed.json` | `composer install` |
| `node_modules/` | `package-lock.json` | `node_modules/.package-lock.json` (npm 7 et plus) | `npm install` |
| `assets/vendor/` | `importmap.php` | `assets/vendor/installed.php` | `php bin/console importmap:install` |

```
[ERROR] vendor/ ne correspond pas à composer.lock :
         - dompdf/dompdf : absent
        Livré tel quel, le dossier serait archivé en prod sous la version de son fichier de lock, et les
        livraisons suivantes le croiraient à jour.
        Lancez « composer install », puis relancez mergit:pack.
```

Un paquet de dév n'est attendu que s'il a été installé (pas après `composer install --no-dev`) ; un paquet
npm facultatif ou de dév peut manquer. Sans fichier de lock ou sans relevé (npm 6, yarn), le dossier est
annoncé « non vérifiable » et l'archive part. `mergit:check` et `mergit:merge` refont ce contrôle sur le
serveur.

**Fins de ligne.** Sans règle commune dans le dépôt, un poste réglé autrement que les autres
(`core.autocrlf`) enregistre en CRLF le fichier qu'il retouche : celui-ci paraît modifié en entier, et la
fusion en prod y verrait un conflit sur des lignes que personne n'a touchées. Si le `.gitattributes` du
projet ne règle pas les fins de ligne, ou s'il n'existe pas, la commande propose de l'écrire (`[O/n]`,
conseillé, pas obligatoire). Les lignes sont celles du `.gitattributes` de ce paquet (`* text=auto eol=lf`,
CRLF pour `.bat`, `.cmd` et `.ps1`, binaires), placées en tête d'un fichier existant : les lignes du
projet gardent le dernier mot. Après un « oui », l'archive attend : la règle doit d'abord partir dans le
dépôt, pour protéger les commits de chacun.

```
Étapes suivantes:
  1. réenregistrer en LF ce que le dépôt contient encore en CRLF (sans effet s'il n'y en a pas) :
       git add --renormalize .
  2. commiter le tout, .gitattributes compris, puis pousser
  3. relancer mergit:pack
```

Après un « non », et en `-n`, l'archive est faite ; la proposition revient au pack suivant. C'est sur le
poste qu'elle se fait, pas sur le serveur : la règle doit être dans le dépôt, et une livraison faite
ensuite d'un poste qui ne l'a pas proposerait de la supprimer de la prod.

**Travail pas encore partagé.** En fin d'archive, la commande signale les changements pas encore commités et
les commits pas encore poussés. Elle ne s'arrête pas : commiter et pousser avant de livrer est une règle
d'équipe, qu'elle rappelle au moment où elle compte. Cas concret : Alice livre une correction du titre de la
page d'accueil sans la commiter ; Bob, à jour du dépôt, livre le lendemain une autre modification du même
template, et le titre d'Alice disparaît de la prod sans que rien ne le signale.

```
[WARNING] Changements pas encore commités, que l'archive emporte quand même : templates/home/index.html.twig.
          Ils iront en prod sans être dans le dépôt : la livraison suivante d'un collègue les annulerait.
          Commitez-les et poussez-les, puis refaites l'archive.
```

| Lancement (YAML : `var/cache`, `var/log`, `500M`) | Exclusions | Taille max |
|---|---|---|
| `mergit:pack` | les 2 du YAML | 500M |
| `mergit:pack --exclude=public/uploads` | les 2 + `public/uploads` | 500M |
| `mergit:pack --max-size=0` | les 2 du YAML | aucune |
| `mergit:pack --no-config --exclude=var/log` | `var/log` | aucune |

**Exclusions refusées**, avant d'écrire quoi que ce soit :

- `.git`, `vendor`, `node_modules`, `assets/vendor`, un de leurs sous-dossiers ou un dossier qui
  les contient : le serveur en a besoin (garde-fou, dépendances) ;
- tout chemin présent dans le projet que le **`.gitignore` n'ignore pas** : il fait partie de ce
  qui est livré. Exclure `docs` alors qu'il n'est pas ignoré le ferait passer pour supprimé : la
  livraison suivante proposerait de le supprimer de la prod. Un chemin absent du projet (`.idea`
  sur un poste qui n'en a pas) n'a rien à vérifier.

**Taille maximale.** Elle se mesure sur le zip écrit, pas sur les fichiers : un `vendor/` de
400 Mo en pèse souvent 120 une fois compressé. Au-delà, l'archive est supprimée, la commande
échoue et liste ce qui pèse le plus :

```
[ERROR] L'archive fait 612.4 Mo, au-delà de la limite de 500.0 Mo (configuration) : elle a été supprimée.
Le plus lourd, une fois compressé:
 * public/ — 402.8 Mo
 * vendor/ — 121.3 Mo
 * var/ — 64.0 Mo
 …
```

### `mergit:check` — dossier décompressé ou production

Passe tout en revue **sans rien écrire** d'autre que son journal (ni fetch, ni init, ni remote) :

- git (2.38 à 2.x), PHP, extension zip ;
- depuis B : `MERGIT_RELAY_DIR` renseignée, dossiers séparés, relais valide (ou absent : il sera créé), dernière
  livraison, dépendances ignorées par le `.gitignore` et conformes à leur fichier de lock, historique de
  l'archive (un projet sans git est normal), garde-fou `Source-HEAD` ;
- la production : nouvelle, en service sans historique, ou versionnée (dernier commit), fusion en
  attente, modifications non commitées, remote aligné ;
- les dépendances (à jour, copie à venir, version introuvable), les archives, `bin/console`.

Elle sort en échec s'il reste un point **bloquant** (relais invalide ou placé dans la prod, dépendances
qui ne correspondent pas à leur fichier de lock, fusion en attente, dossier d'un autre compte…), ce qui la
rend utilisable dans un script ; les points d'attention (archive dont l'historique ne contient pas la
dernière livraison, modifications faites sur le serveur…) n'empêchent pas de déployer.

Lancée sur le poste de dév, elle contrôle le projet (`.gitignore`, exclusions de `pack`) et
signale en bloquant les deux chemins du serveur absents : c'est attendu, ils se renseignent dans
le dossier décompressé.

### `mergit:merge` — dossier décompressé

```bash
php bin/console mergit:merge --dry-run
php bin/console mergit:merge -m "Correctif contact"
php bin/console mergit:merge --abort
```

| Option | Effet |
|---|---|
| `--dry-run` | Simulation seule : le rapport, puis arrêt. |
| `-m`, `--message` | Ajouté au titre de la livraison et du déploiement. |
| `--abort` | Abandonne une fusion restée en conflit (après confirmation). |

Déroulé :

1. **Contrôles** : git, variables, dossiers séparés, aucune fusion en attente en prod, dépendances
   ignorées par le `.gitignore` de B et conformes à leur fichier de lock (voir `mergit:pack`).
2. **Préparation** de B (`.git` créé s'il manque) et du relais (créé s'il manque).
3. **Garde-fou** : l'archive doit contenir la dernière livraison ; sinon, `Livrer quand même ? [o/N]`
   (voir [À plusieurs sur le même relais](#à-plusieurs-sur-le-même-relais)).
4. **Livraison** : d'abord la question sur les fichiers que la prod protège, s'il y en a en danger
   (voir [Le `.gitignore` de la prod](#le-gitignore-de-la-prod)). Puis un commit construit *à côté* de B
   (ni HEAD ni index ne bougent), déposé sur une référence temporaire du relais. `main` n'est pas touché
   à ce stade.
5. **Simulation** dans la prod (`git merge-tree`) et **rapport** : nature de la prod, ajouts,
   modifications, renommages, **suppressions**, **conflits prévus**. `--dry-run` s'arrête là.
6. `Lancer la fusion dans <prod> ? [o/N]`, puis `Appliquer les N suppression(s) ? [o/N]`.
7. La livraison passe sur `main` du relais ; puis, selon la prod :
   - **nouvelle** (dossier absent ou vide) : le dossier est créé si besoin, puis le relais y est
     cloné ;
   - **en service sans historique** : son état est photographié (`Baseline prod`), rien n'est
     écrasé ; chaque fichier présent des deux côtés avec un contenu différent sera en conflit ;
   - **versionnée** : les modifications faites sur le serveur sont commitées (`Delta prod`).
8. **Fusion**. Sans conflit : commit `Déploiement 2026-12-08 09:10 — <message>`, avec les
   trailers `Source-HEAD` (HEAD de dév d'origine) et `Livraison`. Avec conflits : les dépendances
   de la livraison sont **archivées dans la prod** (rien n'est remplacé), puis viennent la liste
   (`chemin absolu:ligne`, cliquable dans PhpStorm) et un renvoi vers `mergit:audit`.
9. **Dépendances, cache, assets, `post_deploy`** (voir plus bas).

Le rapport annonce toujours la nature de la prod, **avant** la question : une faute de frappe
dans `MERGIT_TARGET_DIR` se voit (« nouvelle prod — le dossier n'existe pas : il sera créé… »).

**Suppressions.** Un fichier absent du dossier décompressé est une suppression : voulue s'il a
été retiré du projet, symptôme d'une archive incomplète sinon. Elles sont listées une à une et
confirmées à part ; refusées, les fichiers restent en prod. Un fichier renommé en dév n'est pas
une suppression.

**Conflits.** Les marqueurs n'apparaissent que là où dév **et** prod ont modifié la même zone :
un fichier modifié seulement en dév est appliqué directement. La relecture complète, c'est le
rapport, avant la fusion.

#### Dépendances, cache, assets, `post_deploy`

Pour chaque dossier présent — `vendor/` (d'après `composer.lock`), `node_modules/`
(`package-lock.json`), `assets/vendor/` (`importmap.php`) — la version qu'attend le code est
l'empreinte git de son fichier de lock : la même sur le poste et sur le serveur, quelles que
soient les fins de ligne.

```
Dépendances:
   vendor/ — composer.lock modifié → copie recommandée
 Copier vendor/ dans la prod ? [o/N]
```

- La question n'est posée que si la version en place diffère (registre
  `.mergit/deps/installed.json`) : « absent de la prod », « composer.lock modifié » ou « version
  en place inconnue ».
- La copie est **archivée** (`.mergit/deps/vendor-3f9a2c1d0b4e.zip`), extraite à côté, puis mise
  en place **par renommage** : le site ne tourne jamais sur un dossier à moitié copié. Trois
  livraisons dont une seule change `composer.lock` donnent deux archives.
- Si un fichier du dossier est ouvert par le site, le renommage échoue : la commande le dit
  (« arrêtez le pool IIS de l'application, puis relancez ») et remet l'ancienne version.
- `vendor/` est mis en place **en dernier**, après `node_modules/` et `assets/vendor/` : lancée
  depuis la prod, la commande tourne elle-même sur ce `vendor/`, et tout ce qui suit tourne dans
  des processus séparés, qui démarrent sur le nouveau.
- Avec `dependencies.keep: 3`, seules les 3 versions les plus récentes de chaque dossier restent
  dans `.mergit/deps` après une mise en place ; la version en place et celle qu'elle remplace ne
  sont jamais supprimées. Un rollback plus ancien tombe dans le cas « archive introuvable »
  (voir `mergit:rollback`).
- Puis `Vider le cache de la prod (cache:clear) ? [o/N]`. Les dossiers de `var/cache` sont d'abord
  supprimés : `cache:clear` est elle-même une commande Symfony, et en `APP_ENV=prod` elle ne démarre
  pas sur le cache d'une version dont un paquet vient de disparaître.
- Puis `Recompiler les assets dans public/ (asset-map:compile) ? [o/N]` — seulement si la prod a
  un `importmap.php`, recommandé quand `importmap.php` ou `assets/` ont changé. Après le cache : la
  compilation lit la configuration qu'il contient.
- Enfin chaque commande `post_deploy`, dans l'ordre : `Lancer « php bin/console
  doctrine:migrations:migrate » dans la prod ? [o/N]`. Une commande qui échoue arrête les
  suivantes : une migration ratée ne doit pas être suivie d'un traitement qui compte sur elle.

Toutes ces commandes sont lancées avec le `bin/console` de la prod, `--no-interaction` (la
question a déjà été posée), et **sans** les variables chargées depuis le `.env.local` de B : un
`APP_ENV=dev` dans B ne doit pas décider du cache de la prod.

Quand la prod est déjà à jour, `mergit:merge` ne propose que les dépendances restées en retard.

**`[OK]` ou `[ERROR]`.** Le résultat s'affiche en dernier, pour `merge`, `audit` et `rollback`. `[OK]`
veut dire que tout ce qui a été accepté a réussi ; répondre non est un choix, pas un échec.

| À la fin | Résultat |
|---|---|
| tout ce qui a été accepté a réussi | `[OK]` |
| une commande acceptée a échoué | `[ERROR]`, code retour 1 |
| `vendor/` absent de la prod, ou vide | `[ERROR]`, code retour 1 : le site ne peut pas démarrer |
| `vendor/` présent, mais pas à la version attendue | `[OK]` : la copie sera proposée à la prochaine fusion |

Sous la commande qui échoue, la cause tient en une ou deux lignes. Sa sortie complète est dans le
journal, et à l'écran en `-vv`.

### `mergit:audit` — dossier décompressé ou production

Boucle une fusion restée en conflit. Elle audite **toujours la prod**, d'où qu'on la lance : depuis
B, celle de `MERGIT_TARGET_DIR` ; depuis la prod, le dossier courant. Pratique quand on arbitre
les marqueurs avec un éditeur ouvert sur le serveur : le terminal est déjà au bon endroit.

```bash
php bin/console mergit:audit
```

Une exception : si un marqueur casse le démarrage de `bin/console` dans la prod, aucune commande
n'y démarre plus ; Symfony répond `ParseError … syntax error, unexpected token "<<"`. C'est le cas
d'un conflit dans `src/Kernel.php` ou dans un fichier de `config/` et, en `APP_ENV=dev`, dans
n'importe quelle classe de `src/` (un contrôleur suffit) : Symfony y reconstruit son conteneur dès
qu'un fichier change. L'audit se lance alors depuis B, dont le code n'a pas de marqueurs. Depuis la
prod, c'est aussi la version de mergit installée en prod qui tourne, pas celle de la livraison.

- **Marqueurs** `<<<<<<<`, `=======` et `>>>>>>>` : à arbitrer dans les fichiers, désignés par `chemin
  absolu:ligne`. Un seul oublié suffit pour que la fusion reste ouverte. Une page d'aide ou un test qui
  en cite n'est pas pris pour un conflit : mergit compare avec les versions d'origine du fichier.
- **Autres conflits** : aucune marque dans le fichier, donc une question par fichier.

| Conflit | Choix |
|---|---|
| supprimé en dév, modifié en prod | garder la version prod · le supprimer, comme en dév · plus tard |
| supprimé en prod, modifié en dév | le laisser supprimé, comme en prod · reprendre la version dév · plus tard |
| binaire modifié des deux côtés | garder la version prod · prendre la version dév · plus tard |
| renommé des deux côtés, sous deux noms | garder le nom de la prod · prendre le nom de la dév · plus tard |

Sous le nom choisi, git a déjà réuni les changements des deux côtés ; s'ils touchent la même ligne, il
reste des marqueurs à arbitrer.

« plus tard » est la réponse par défaut, et celle de `-n`. Tant que quelque chose attend,
l'audit liste ce qui reste ; on le relance après chaque série d'arbitrages.

Quand plus rien n'attend, le commit de déploiement est créé avec le message préparé par
`mergit:merge`. **Seuls les fichiers de la fusion sont indexés** : un document déposé en prod
pendant l'arbitrage n'entre pas dans le commit de déploiement (un rollback l'effacerait sinon) ;
il partira au prochain `Delta prod`. Viennent ensuite dépendances, cache, assets et commandes
`post_deploy`, comme après `mergit:merge`. Les dépendances viennent des archives que
`mergit:merge` a préparées dans la prod au moment du conflit : l'audit les trouve même lancé depuis
la prod, qui ne sait pas où est B.

### `mergit:rollback` — dossier décompressé ou production

Ramène la prod à l'état d'avant le dernier déploiement.

```bash
php bin/console mergit:rollback
php bin/console mergit:rollback --annuler
```

1. L'état visé est le premier parent de la dernière fusion ; ce qui sera quitté est listé, puis la
   confirmation demandée. Si l'archive d'une dépendance a été supprimée à la main : choix entre
   **annuler le rollback** (par défaut) et **ramener le code en gardant les dépendances actuelles**.
2. Les fichiers suivis modifiés sur le serveur sont commités (`Delta prod`).
3. Les dépendances reviennent à la version qu'attend le code visé, depuis leurs archives. Elles
   passent avant le code : si le site garde un fichier de `vendor/` ouvert, la commande s'arrête
   sans avoir touché au code. Arrêtez le pool IIS de l'application, puis relancez-la.
4. Un tag `avant-rollback-AAAAMMJJ-HHMMSS` garde l'état quitté, puis le code revient à l'état visé.
5. `cache:clear` et `asset-map:compile` sont proposés. Les commandes `post_deploy` ne le sont
   pas : **un rollback ramène le code, pas la base de données**. Après une migration Doctrine, le
   schéma reste dans son nouvel état ; c'est à vous de décider s'il faut la défaire
   (`doctrine:migrations:migrate prev`), avant le rollback, tant que le code qui la connaît est
   encore en place.

**Seul le code revient en arrière.** Ce que le serveur a produit garde son état actuel, dans un dossier
ignoré par git ou non : un document déposé, remplacé ou supprimé par un agent depuis le déploiement reste
tel quel. mergit les reconnaît à ce qu'ils ne sont dans aucune livraison, et les liste :

```
Fichiers du serveur, laissés en place:
 * files/contrat.pdf
 * files/planning.pdf
```

| Fichier | Après le retour arrière |
|---|---|
| apporté par une livraison | revient avec le code, même s'il a été corrigé sur le serveur (le tag garde la correction) |
| jamais livré (document déposé, correctif fait en prod dans un nouveau fichier) | ne bouge pas |
| que le `.gitignore` de l'état visé ignore | ne bouge pas |
| retiré du projet, puis recréé à la main sur le serveur | garde la version du serveur |

Si des agents modifient des fichiers livrés, ajoutez leur dossier au `.gitignore`.

`--annuler` revient sur le dernier rollback (au tag `avant-rollback-…`), en posant à son tour un
tag `avant-annulation-…`. Les documents changés entre-temps restent à jour. Rien n'est jamais perdu :
chaque état quitté reste dans un tag.

Pourquoi pas `git revert` : une fusion annulée par revert reste « déjà fusionnée », et la livraison
suivante ne réappliquerait pas son contenu.

### `mergit:log` — dossier décompressé ou production

```bash
php bin/console mergit:log
php bin/console mergit:log 30
```

La ligne principale de la prod, du plus récent au plus ancien :

| Type | Ce que c'est |
|---|---|
| Déploiement | commit de fusion, avec le HEAD de dév d'origine (colonne « Source (dév) ») |
| Delta prod | modifications faites sur le serveur, commitées avant une fusion ou un rollback |
| Baseline | état d'une prod en service, photographié avant son premier déploiement |
| Livraison | prod installée par clone du relais |

Puis les retours arrière (tags `avant-rollback-…`, `avant-annulation-…`) et, s'il y en a une, la
fusion qui attend ses arbitrages.

## À plusieurs sur le même relais

Chaque livraison note dans le trailer `Source-HEAD` le commit de dév dont l'archive est issue.
À la livraison suivante, `mergit:merge` vérifie que l'historique de la nouvelle archive contient
ce commit. Les deux historiques restent séparés : aucun commit de dév n'entre dans le git de la
prod ; seuls cet identifiant et le `.git` qu'emporte l'archive les relient.

Cas concret : un premier poste livre une v2 (ajoute `Export.php`, modifie
`ContactController.php`). Un autre poste packe ensuite depuis une branche qui n'a pas la v2. Sans contrôle, sa livraison
annulerait la modification du contrôleur sans rien dire. Avec :

```
Ce dossier connaît le commit de dév de la dernière livraison (abc1234), sans l'avoir dans son historique.
Deux explications possibles :
 - ce commit a été réécrit (squash d'une pull request, rebase, amend) : son contenu est sans doute là ;
 - l'archive vient d'une branche ou d'un poste qui ne l'a pas fusionné : livrer annulerait ses changements.
Dans le doute, répondez non et comparez avec « mergit:merge --dry-run ».

 Livrer quand même ? [o/N]
```

La question est la même quand l'archive ne connaît pas du tout ce commit : poste qui n'a pas récupéré
la dernière livraison, ou `.git` recréé. « non » par défaut, et en `-n` ; `--dry-run` ne la pose pas,
et son rapport montre ce que la livraison changerait. Le garde-fou ne bloque pas : un historique
réécrit après une livraison laisserait sinon la suivante sans issue. Pour ne pas avoir la question :

- livrer depuis la branche principale une fois la pull request fusionnée, et préférer « Create a merge
  commit » à « Squash and merge » ou « Rebase and merge », qui remplacent les commits de la branche ;
- ne pas modifier (amend, rebase) un commit déjà livré.

Pour revenir en arrière, c'est `mergit:rollback` en prod, ou un `git revert` en dév — qui garde
l'historique et passe le garde-fou sans question.

Un projet livré sans git n'a rien à vérifier : c'est un fonctionnement normal, et seul le rapport
du `--dry-run` montre alors ce qui changerait. Si la dernière livraison venait d'un projet
versionné et que la nouvelle archive n'a pas de `.git`, la commande l'annonce et demande de relire
le rapport avec attention ; la livraison **suivante** ne pourra pas être vérifiée non plus. Livrez
depuis un clone git, pas depuis un « Download ZIP » ni une copie sans `.git`.

Deux `mergit:merge` lancés au même moment sur le même relais ne se marchent pas dessus : rien n'est
appliqué en double. Selon le moment, l'un des deux est refusé (« relancez »), ou les deux s'arrêtent
pendant la simulation : relancez-les l'un après l'autre.

### Un dossier créé par un autre compte Windows

Par sécurité, git refuse de travailler dans un dossier qui appartient à un autre compte. Cas
concret : un collègue a installé la prod avec son compte, ou depuis un terminal administrateur, et
vous livrez la suite avec le vôtre. La commande donne la raison, puis demande :

```
Git refuse de travailler dans ce dossier, parce qu'il appartient à un autre compte :
  C:/var/www
…
Autoriser git à travailler dans ce dossier avec votre compte ? [o/N]
```

- **Oui** : mergit le note dans la configuration git de votre compte (`safe.directory`), pour ce seul
  dossier, et continue. La question ne revient plus.
- **Non** (et en `-n`) : la commande s'arrête, la prod n'a pas bougé.

La prod, le relais et le dossier décompressé ont chacun leur question, s'ils sont concernés.
`mergit:check` ne demande rien : il signale le dossier comme point bloquant.

## Ce que mergit écrit en production

- dans `.git` : les commits `Baseline prod`, `Delta prod` et `Déploiement`, les tags
  `avant-rollback-…` et `avant-annulation-…`, le remote vers le relais, la marque `mergit.prod`
  dans la configuration locale ;
- dans `.mergit/` : la dernière livraison déployée et une copie des livraisons, pour reconstruire un
  historique perdu ; dans `.mergit/gitignore`, les lignes que la prod garde après un « non » (voir
  [Le `.gitignore` de la prod](#le-gitignore-de-la-prod)) ;
- dans `.mergit/deps/` : les archives des dépendances et le registre `installed.json`.
  `.mergit/` est exclu de git (`.git/info/exclude`) : un `Delta prod` n'embarque jamais
  d'archives. Une archive peut être supprimée à la main, ou par `dependencies.keep` : la version
  est alors perdue pour le rollback, qui le dira au lieu d'échouer.

Sur un serveur où git n'a jamais été configuré, les commits de mergit sont signés
`prod-mergit <mergit@localhost>` plutôt que d'échouer sur « Please tell me who you are ».

## Verbosité

| Niveau | Ce qui s'affiche |
|---|---|
| normal | Les étapes et leur résultat |
| `-v` | En plus, chaque commande `git` exécutée et son dossier |
| `-vv` | En plus, la sortie de chaque commande `git` et de `bin/console` |
| `-q` | Seulement les erreurs, sur la sortie d'erreur ; les questions `[o/N]` prennent « non » |
| `--silent` | Rien, pas même les erreurs : seul le code de retour renseigne |

`mergit:pack` ajoute à `-v` le détail des éléments laissés hors du zip (20 au plus par liste), et à
`-vv` ce que le `.gitignore` fait de chaque chemin contrôlé (`vendor/ : ignoré`) et les listes
complètes.

## Si quelque chose a été supprimé ou abîmé

La prod et le relais gardent chacun de quoi reconstruire l'autre. La fusion suivante s'en charge, et
l'annonce dans son rapport.

| Ce qui a disparu | Ce que fait `mergit:merge` |
|---|---|
| `.git` de la prod | l'historique repart de la dernière livraison, notée dans `.mergit/` |
| relais (supprimé ou vidé) | recréé, la dernière livraison est reprise de la prod |
| relais **et** `.git` de la prod | les deux sont refaits depuis la copie `.mergit/livraison.bundle` |
| `.git` **et** `.mergit/` de la prod | l'historique repart de zéro, même si le relais est là : ce qui diffère est en conflit, ce qui a été supprimé en dév reste en prod, rien n'est écrasé |
| `.git` du dossier décompressé | recréé |
| un fichier du projet, effacé en prod | listé dans « Absents de la prod », une question propose de le remettre |
| `vendor/` (supprimé ou vidé), archive abîmée | la copie est proposée, l'archive refaite |
| `.gitignore` de la prod | celui de la livraison s'applique : `vendor/` et `.env.local` n'entrent pas dans git |

Un dépôt **abîmé** (fichiers internes de git effacés) arrête la commande : le message dit quel dossier
déplacer, et la fusion suivante le reconstruit. `mergit:check` le signale avant la livraison.

Si le `.git` de l'archive ne connaît pas du tout la dernière livraison, `mergit:merge` demande
`Livrer quand même ? [o/N]` : soit ce `.git` a été recréé, soit l'archive vient d'un poste en retard.

## Journal : comprendre ce qui s'est passé

Chaque commande tient un journal et l'annonce en fin de course, par son code et son fichier :

```
Journal 7F3A2C : …/var/log/mergit/2026-12-15_141020_merge_7F3A2C.log
```

Il est dans `var/log/mergit/` du dossier **d'où la commande est lancée** (dossier décompressé, poste
ou prod). Le code suffit pour le retrouver : il est dans le nom du fichier.

| Origine | Ce qui est noté |
|---|---|
| `contexte` | commande et options, versions (mergit, PHP, Windows), chemins, réglages, place libre |
| `git` | chaque commande git : code retour, durée, dossier, sortie |
| `console` | chaque commande lancée dans la prod, avec sa sortie complète |
| `affiche`, `réponse` | ce qui s'est affiché (même en `-q`) et les réponses aux questions |
| `info` | détails internes : versions de dépendances attendues et en place, listes complètes |
| `php` | avertissements PHP, même masqués (« Accès refusé » sur un fichier ouvert) |
| `erreur` | l'erreur et sa trace |
| `état` | réglages de git ; après un échec, l'état de chaque dépôt |
| `fin` | code retour et durée. Absente : la commande a été interrompue |

- Les 50 plus récents sont gardés.
- Ils ne sont jamais livrés en prod, même si le projet n'ignore pas `var/` : un `.gitignore` est
  déposé dans leur dossier.
- Les mots de passe des URL (`mysql://user:***`) et les variables `…PASSWORD`, `…SECRET`, `…TOKEN`,
  `…API_KEY` sont masqués. Un secret affiché autrement par une commande `post_deploy` y resterait :
  relisez un journal avant de le transmettre.
- Un journal impossible à écrire n'empêche pas la commande de tourner ; il n'est alors pas annoncé.

## Développement

```bash
composer install
composer analyse   # PHPStan, niveau max
composer test      # PHPUnit
```

La suite monte de vrais dépôts git dans un dossier temporaire (dossier décompressé, relais,
prod) et rejoue les déploiements de bout en bout : comptez une trentaine de minutes sous
Windows. Pour itérer, `vendor/bin/phpunit --filter GitMergeCommandTest`, ou toute la suite sans les
essais de casse, les plus longs : `vendor/bin/phpunit --exclude-group casse`.

## Licence

Distribué sous [EUPL-1.2](LICENSE) — licence publique de l'Union européenne, homologuée pour les
administrations françaises. Usage libre ; toute redistribution d'une version modifiée doit rester
sous la même licence, avec mention des modifications.

Copyright (c) 2026 Communauté d'agglomération du Saint-Quentinois
