# mergit:pack

[Documentation](../README.md) › [Commandes](../README.md#les-commandes) › `mergit:pack`

Archive l'intégralité du projet dans un zip prêt à être transporté sur le serveur.

**Où la lancer** : sur le poste de dév, à la racine du projet.

## Synopsis

```bash
php bin/console mergit:pack [--max-size[=MAX-SIZE]] [--exclude[=EXCLUDE]] [--no-config] [--] [<destination>]
```

| Argument, option | Effet |
|---|---|
| `destination` | Dossier de sortie, ou chemin complet du `.zip`. Par défaut : la racine du projet. |
| `--max-size` | Remplace `pack.max_size` pour ce lancement ; `0` lève la limite. Sans valeur : celle du YAML. |
| `--exclude` | **S'ajoute** à `pack.exclude` (répétable). Sans valeur : ignorée. |
| `--no-config` | Ignore le YAML : seules les options comptent. |

Rien de renseigné (ni option, ni YAML) : pas de limite de taille, pas d'exclusion.

## Exemples

```bash
php bin/console mergit:pack
php bin/console mergit:pack D:/transferts
php bin/console mergit:pack D:/transferts/livraison-du-jour.zip
php bin/console mergit:pack --exclude=public/uploads --max-size=1G
php bin/console mergit:pack --no-config
```

## Déroulé

1. **Contrôles du projet**, avant d'écrire quoi que ce soit : le `.gitignore` ignore les dossiers de dépendances
   ([configuration](../configuration.md#le-gitignore-du-projet)), les exclusions sont acceptables, chaque dossier
   de dépendances correspond à son fichier de lock.
2. **Fins de ligne** : si le `.gitattributes` du projet ne les règle pas, la commande propose la règle.
3. **Archive** : écrite sous un nom provisoire, contrôlée (taille maximale), puis renommée ; les archives
   précédentes de la destination sont alors supprimées.
4. **Récapitulatif** : chemin de l'archive, dossier racine interne, nombre de fichiers, taille. Puis ce qui est
   resté hors du zip, les paquets en dépôt `path` qui ont changé, et le travail pas encore partagé.
5. **Étapes suivantes** : ce qu'il reste à faire sur le serveur.

## Ce que contient l'archive

L'archive contient le **dossier du projet lui-même** (`monprojet-20261208-153012.zip` → `monprojet/…`), et tout ce
qu'il contient : le code, `vendor/`, `node_modules/` et `.git`. Le `.git` compte : c'est grâce à lui que la
livraison vérifie que l'archive contient la dernière livraison
([garde-fou](../travail-en-equipe.md#le-garde-fou-source-head)). Le `.env.local` du poste part aussi : c'est le
`.gitignore` qui décide de ce qui est livré, pas l'archive.

Sont laissés de côté, et annoncés en fin d'exécution : les exclusions, les liens symboliques et les archives déjà
produites, où qu'elles soient dans le projet.

## Réglages et options

Défaut < YAML < options : une option remplace ou complète le YAML pour ce seul lancement.

| Lancement (YAML : `var/cache`, `var/log`, `500M`) | Exclusions | Taille max |
|---|---|---|
| `mergit:pack` | les 2 du YAML | 500M |
| `mergit:pack --exclude=public/uploads` | les 2 + `public/uploads` | 500M |
| `mergit:pack --max-size=0` | les 2 du YAML | aucune |
| `mergit:pack --no-config --exclude=var/log` | `var/log` | aucune |

## Exclusions refusées

Refusées avant d'écrire quoi que ce soit :

- `.git`, `vendor`, `node_modules`, `assets/vendor`, un de leurs sous-dossiers ou un dossier qui les contient : le
  serveur en a besoin (garde-fou, dépendances) ;
- tout chemin présent dans le projet que le **`.gitignore` n'ignore pas** : il fait partie de ce qui est livré.
  Exclure `docs` alors qu'il n'est pas ignoré le ferait passer pour supprimé : la livraison suivante proposerait
  de le supprimer de la prod. Un chemin absent du projet (`.idea` sur un poste qui n'en a pas) n'a rien à
  vérifier.

## Taille maximale

Elle se mesure sur le zip écrit, pas sur les fichiers : un `vendor/` de 400 Mo en pèse souvent 120 une fois
compressé. Au-delà, l'archive est supprimée, la commande échoue et liste ce qui pèse le plus :

```
[ERROR] L'archive fait 612.4 Mo, au-delà de la limite de 500.0 Mo (configuration) : elle a été supprimée.
Le plus lourd, une fois compressé:
 * public/ — 402.8 Mo
 * vendor/ — 121.3 Mo
 * var/ — 64.0 Mo
 …
```

## Archives précédentes

Si la destination contient déjà des archives de ce projet, la commande les annonce (nom, taille, date), puis la
nouvelle les remplace toutes. Elles ne sont supprimées qu'une fois celle-ci complète et acceptée. Pour en garder
une, déplacez-la.

## Paquets en dépôt path

Un paquet qui n'est qu'un lien dans `vendor/` part avec ses fichiers, sans son `.git`, son `vendor/` ni son
`node_modules/`. S'il a changé depuis son installation, la commande ne s'arrête pas, mais rappelle le
`composer update` à lancer : sans lui, la prod garderait l'ancienne version
([installation](../installation.md#développer-le-bundle-à-côté-dune-application)).

## Dépendances installées

Chaque dossier de dépendances doit contenir ce qu'attend son fichier de lock : la prod l'archive sous la version de
ce fichier, et les livraisons suivantes le croiraient à jour. Cas concret : un collègue ajoute dompdf
(`composer require`) et pousse `composer.lock` ; vous le récupérez, oubliez `composer install`, et livrez le
premier. La commande compare le fichier de lock au relevé que tient l'outil d'installation, et refuse l'archive en
cas d'écart :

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

Un paquet de dév n'est attendu que s'il a été installé (pas après `composer install --no-dev`) ; un paquet npm
facultatif ou de dév peut manquer. Sans fichier de lock ou sans relevé (npm 6, yarn), le dossier est annoncé
« non vérifiable » et l'archive part. `mergit:check` et `mergit:merge` refont ce contrôle sur le serveur
([dépendances](../dependances.md)).

## Fins de ligne

Sans règle commune dans le dépôt, un poste réglé autrement que les autres (`core.autocrlf`) enregistre en CRLF le
fichier qu'il retouche : celui-ci paraît modifié en entier, et la fusion en prod y verrait un conflit sur des lignes
que personne n'a touchées. Si le `.gitattributes` du projet ne règle pas les fins de ligne, ou s'il n'existe pas, la
commande propose de l'écrire (`[O/n]`, conseillé, pas obligatoire). Les lignes sont celles du `.gitattributes` de ce
paquet (`* text=auto eol=lf`, CRLF pour `.bat`, `.cmd` et `.ps1`, binaires), placées en tête d'un fichier
existant : les lignes du projet gardent le dernier mot.

Après un « oui », l'archive attend : la règle doit d'abord partir dans le dépôt, pour protéger les commits de
chacun.

```
Étapes suivantes:
  1. réenregistrer en LF ce que le dépôt contient encore en CRLF (sans effet s'il n'y en a pas) :
       git add --renormalize .
  2. commiter le tout, .gitattributes compris, puis pousser
  3. relancer mergit:pack
```

Après un « non », et en `-n`, l'archive est faite ; la proposition revient au pack suivant. C'est sur le poste
qu'elle se fait, pas sur le serveur : la règle doit être dans le dépôt, et une livraison faite ensuite d'un poste
qui ne l'a pas proposerait de la supprimer de la prod.

## Travail pas encore partagé

En fin d'archive, la commande signale les changements pas encore commités et les commits pas encore poussés. Elle
ne s'arrête pas : commiter et pousser avant de livrer est une règle d'équipe, qu'elle rappelle au moment où elle
compte. Cas concret : Alice livre une correction du titre de la page d'accueil sans la commiter ; Bob, à jour du
dépôt, livre le lendemain une autre modification du même template, et le titre d'Alice disparaît de la prod sans
que rien ne le signale.

```
[WARNING] Changements pas encore commités, que l'archive emporte quand même : templates/home/index.html.twig.
          Ils iront en prod sans être dans le dépôt : la livraison suivante d'un collègue les annulerait.
          Commitez-les et poussez-les, puis refaites l'archive.
```

Les commits pas encore poussés sont comptés d'après le dernier fetch, quand la branche suit une branche distante :

```
[WARNING] 1 commit(s) pas encore poussé(s) sur origin/main, que l'archive emporte quand même.
          Un collègue qui livrera ensuite sans eux aura la question « Livrer quand même ? » : poussez-les.
```

## Étapes suivantes

Une fois l'archive prête, la commande rappelle la suite, sur le serveur :

1. déposer l'archive sur le serveur et la décompresser ;
2. dans le dossier décompressé, renseigner `MERGIT_RELAY_DIR` et `MERGIT_TARGET_DIR` dans son `.env.local`
   (`mergit:init` pose les questions), puis lancer `mergit:check`, `mergit:merge --dry-run`, `mergit:merge`, et
   `mergit:audit` seulement en cas de conflit.

## Verbosité

`-v` ajoute le détail des éléments laissés hors du zip (20 au plus par liste) ; `-vv`, ce que le `.gitignore` fait
de chaque chemin contrôlé (`vendor/ : ignoré`) et les listes complètes. Voir [Journal et verbosité](../journal.md).

## Voir aussi

- [Déployer, pas à pas](../deploiement.md)
- [Dépendances](../dependances.md)
- [Travail en équipe](../travail-en-equipe.md)
