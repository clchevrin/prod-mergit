# Configuration

[Documentation](README.md) › Configuration

## Deux sortes de réglages

La configuration se partage selon ce qui la fait changer :

- les **chemins** changent d'un serveur à l'autre : ils vivent dans le `.env.local` du dossier décompressé ;
- les **réglages** changent avec le projet : ils vivent dans un YAML versionné, le même partout.

`mergit:init` écrit les deux, par questions ([`mergit:init`](commandes/init.md)). Le projet n'a besoin d'aucune
autre configuration, mais son [`.gitignore`](#le-gitignore-du-projet) décide de ce qui est livré.

## Chemins du serveur

### Les deux variables

Deux variables, dans le `.env.local` du **dossier décompressé (B)**, jamais dans un fichier versionné : une
recette et une prod sur deux serveurs n'ont pas les mêmes chemins, et déplacer le relais ne doit pas demander
une nouvelle livraison.

| Variable | Rôle | Exemple |
|---|---|---|
| `MERGIT_RELAY_DIR` | Relais *bare* (**C**) : un dossier dédié, absent ou vide la première fois. `mergit:merge` le crée. | `C:/git/relay` |
| `MERGIT_TARGET_DIR` | Racine de la production (**D**). | `C:/var/www` |

```dotenv
# .env.local du dossier décompressé
MERGIT_RELAY_DIR='C:/git/relay'
MERGIT_TARGET_DIR='C:/var/www'
```

`mergit:pack` emporte tout le projet, `.env.local` du poste de dév compris : le `.env.local` de B est une copie
de celui du poste. Les deux lignes peuvent donc être renseignées une fois pour toutes sur le poste, ou dans B
après décompression. `mergit:init` les écrit pour vous, et `mergit:check` dit tout de suite s'il en manque.

### Depuis la production

Depuis la production, aucune variable n'est nécessaire : sans `MERGIT_TARGET_DIR`, `check`, `audit`,
`rollback`, `log` et `merge --abort` travaillent sur le dossier courant, **s'il s'agit d'une prod déployée par
mergit**. mergit la marque à l'installation, à la `Baseline prod` et à chaque fusion
(`git config mergit.prod true`, dans la configuration locale du dépôt : rien n'est versionné).

Ailleurs (poste de dév, dossier décompressé dont le `.env.local` n'est pas renseigné), ces commandes s'arrêtent
et disent quoi renseigner :

```
MERGIT_TARGET_DIR est absente, et ce dossier n'est pas une prod déployée par mergit.
 - Dossier décompressé : renseignez MERGIT_RELAY_DIR et MERGIT_TARGET_DIR dans son .env.local.
 - Poste de dév : seul mergit:pack s’y lance.
```

### Un relais par projet

Un relais correspond à **un projet** : `MERGIT_RELAY_DIR` désigne directement le dépôt bare. Pour deux projets,
deux chemins.

Le relais, la prod et le dossier décompressé sont trois dossiers **séparés** : placés l'un dans l'autre, mergit
prendrait les fichiers de l'un pour ceux de l'autre. `init`, `check` et `merge` le refusent.

## Réglages du projet

Fichier facultatif et versionné, `config/packages/prod_mergit.yaml` : le même sur le poste et sur tous les
serveurs. `mergit:init` l'écrit pour vous.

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

### Les clés

| Clé | Par défaut | Effet |
|---|---|---|
| `pack.max_size` | aucune limite | Taille maximale du zip, comme dans php.ini (`800K`, `500M`, `2G`). Voir [taille maximale](commandes/pack.md#taille-maximale). |
| `pack.exclude` | rien | Chemins relatifs à la racine, dossiers ou fichiers, casse ignorée, sans joker (`*`, `?`). Voir [exclusions refusées](commandes/pack.md#exclusions-refusées). |
| `dependencies.keep` | tout garder | Nombre de versions gardées par dossier de dépendances (au moins 1). Voir [archives gardées](dependances.md#archives-gardées). |
| `post_deploy` | rien | Commandes du `bin/console` de la prod, avec leurs arguments. Voir [après la fusion](commandes/merge.md#après-la-fusion). |

Les options de `mergit:pack` priment sur le YAML pour un lancement : `--max-size` remplace `pack.max_size`,
`--exclude` s'ajoute à `pack.exclude`, `--no-config` ignore tout le fichier.

Les commandes `post_deploy` s'écrivent sans `php bin/console`, leurs arguments séparés par des espaces, sans
guillemets : un argument ne peut donc pas contenir d'espace.

### Valeurs refusées

Une clé inconnue ou une valeur refusée (exclusion de `vendor`, `keep: 0`…) arrête la construction du conteneur
avec un message qui la désigne : toutes les commandes de l'application s'arrêtent, pas seulement celles de mergit.

## Le .gitignore du projet

Le projet n'a pas besoin d'être un dépôt git : `mergit:merge` crée lui-même le dépôt dans le dossier
décompressé. En revanche, c'est son **`.gitignore`** qui décide de ce qui est livré.

Les dossiers de dépendances qu'utilise le projet (`vendor/`, `node_modules/`, `assets/vendor/`, dès que le
dossier ou son fichier de lock existe) doivent y être ignorés : ils ne passent pas par git, mergit les archive à
part en prod ([dépendances](dependances.md)). `mergit:pack`, `mergit:merge` et `mergit:check` s'arrêtent sinon,
en donnant les lignes à ajouter :

```
Le .gitignore du projet n'ignore pas vendor/.
… Ajoutez au .gitignore :
  /vendor/
```

Le `.gitignore` du skeleton Symfony convient. Pour le reste (`var/`, `.env.local`…), mergit ne vérifie rien :
c'est le choix du projet.

## Le .gitignore de la prod

Dès qu'une prod existe, c'est **son** `.gitignore` qui dit quels fichiers lui appartiennent. Cas concret : en
dév, la ligne `/.env.local` disparaît du `.gitignore`. Le `.env.local` du poste entre alors dans la livraison, et
remplacerait celui du serveur. Git n'en garde aucune copie : `mergit:merge` demande donc avant.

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

Sans fichier en danger, les lignes absentes sont seulement affichées. Une nouvelle prod n'a rien à protéger :
tout est copié. Un fichier que la dév ignore aussi, mais ajouté de force à git (`git add --force`), est livré
sans question.

## Les fins de ligne

Sans règle commune dans le dépôt, un poste réglé autrement que les autres (`core.autocrlf`) enregistre en CRLF le
fichier qu'il retouche : celui-ci paraît modifié en entier, et la fusion en prod y verrait un conflit sur des
lignes que personne n'a touchées. `mergit:pack` propose d'écrire la règle dans le `.gitattributes` du projet s'il
n'en a pas ([fins de ligne](commandes/pack.md#fins-de-ligne)).
