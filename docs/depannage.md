# Dépannage

[Documentation](README.md) › Dépannage

Avant tout : chaque commande annonce son [journal](journal.md) en fin de course, par son code (`Journal 7F3A2C : …`).
Il contient le détail de chaque commande git et de chaque commande lancée dans la prod ; transmettez-le avec la
question, après l'avoir relu.

## git introuvable, trop ancien ou trop récent

```
Exécution impossible : git est introuvable. Vérifiez que git.exe est installé et présent dans le PATH.
Exécution impossible : Git 2.37.1 détecté, 2.38 minimum requis. Vérifiez que git.exe est à jour.
Exécution impossible : Git 3.0.0 détecté, cette version de mergit couvre git 2.38 à 2.x. Mettez mergit à jour, ou installez un git 2.x.
```

mergit a besoin de git 2.38 à 2.x ([prérequis](installation.md#prérequis)). Avec git 3, seules `mergit:init`,
`mergit:check` et `mergit:merge` s'arrêtent : elles passent par le relais. `mergit:audit`, `mergit:rollback` et
`mergit:log`, qui ne touchent que la prod, continuent.

## Extension zip absente

```
L'extension PHP « zip » est requise pour créer l'archive. Activez « extension=zip » dans le php.ini, puis relancez.
```

Décommentez `extension=zip` dans le `php.ini` du PHP qui lance la commande (`php --ini` le désigne).

## La commande ne trouve pas la prod

```
MERGIT_TARGET_DIR est absente, et ce dossier n'est pas une prod déployée par mergit.
 - Dossier décompressé : renseignez MERGIT_RELAY_DIR et MERGIT_TARGET_DIR dans son .env.local.
 - Poste de dév : seul mergit:pack s’y lance.
```

Dans le dossier décompressé, lancez `mergit:init`. Dans la prod, ce message veut dire qu'elle n'a pas encore été
déployée par mergit : le premier déploiement se lance depuis un dossier décompressé
([depuis la production](configuration.md#depuis-la-production)).

## Le .gitignore n'ignore pas les dépendances

```
Le .gitignore du projet n'ignore pas vendor/.
… Ajoutez au .gitignore :
  /vendor/
```

Ajoutez les lignes données au `.gitignore` du projet, commitez, puis relancez
([le .gitignore du projet](configuration.md#le-gitignore-du-projet)).

## Un dossier de dépendances ne correspond pas à son fichier de lock

```
[ERROR] vendor/ ne correspond pas à composer.lock :
         - dompdf/dompdf : absent
```

Sur le poste de dév, lancez la commande indiquée (`composer install`, `npm install`,
`php bin/console importmap:install`), puis refaites l'archive ([dépendances](dependances.md#vérifiées-avant-de-partir)).

## Livrer quand même ?

L'archive ne contient pas la dernière livraison : elle vient d'une branche ou d'un poste en retard, ou l'historique
a été réécrit (squash, rebase, amend). Dans le doute, répondez non, et comparez avec `mergit:merge --dry-run`
([le garde-fou](travail-en-equipe.md#le-garde-fou-source-head)).

## Git refuse de travailler dans ce dossier

Le dossier appartient à un autre compte Windows (installé par un collègue, ou depuis un terminal administrateur).
mergit propose de l'autoriser pour votre compte ([autre compte](travail-en-equipe.md#un-dossier-créé-par-un-autre-compte-windows)).

## Une fusion attend ses arbitrages

```
[WARNING] Une fusion attend ses arbitrages : « mergit:audit » pour la boucler, « mergit:merge --abort » pour l’abandonner.
```

Tant qu'une fusion en conflit n'est pas bouclée, aucune nouvelle livraison ne passe. Arbitrez avec
[`mergit:audit`](commandes/audit.md), ou abandonnez-la avec `mergit:merge --abort`.

## Un dossier de dépendances n'a pas pu être déplacé

```
vendor/ n'a pas pu être déplacé : un de ses fichiers est sans doute ouvert par le site.
Arrêtez le pool IIS de l'application, puis relancez « mergit:merge » depuis le dossier décompressé.
```

Windows refuse de déplacer un dossier dont un fichier est ouvert. L'ancienne version est remise en place : arrêtez
le pool IIS de l'application, relancez la commande indiquée, puis redémarrez le pool.

## ParseError à l'audit

```
ParseError … syntax error, unexpected token "<<"
```

Un marqueur de conflit empêche `bin/console` de démarrer dans la prod. Lancez l'audit depuis le dossier décompressé
([`mergit:audit`](commandes/audit.md#lancer-laudit-depuis-le-dossier-décompressé)).

## vendor/ absent de la prod

```
Le code est en place, mais vendor/ est absent de la prod, ou vide : le site ne peut pas démarrer.
Pour le copier, lancez « mergit:merge » depuis le dossier décompressé.
```

La copie de `vendor/` a été refusée ou a échoué. Relancez `mergit:merge` depuis le dossier décompressé : la prod
étant à jour, il ne propose que les dépendances.

## Une commande de fin de déploiement a échoué

```
Le code est en place, mais tout n'a pas réussi. En échec :
 - php bin/console cache:clear
```

La fusion est faite ; une commande acceptée ensuite (`cache:clear`, `asset-map:compile`, `post_deploy`) a échoué.
La cause tient en une ou deux lignes sous la commande, sa sortie complète est dans le journal, et à l'écran en `-vv`.
Corrigez, puis lancez la commande à la main dans la prod.

## La version qu'attend le code est introuvable

Pour un dossier de dépendances, la version qu'attend le code n'est ni dans le dossier décompressé, ni dans
`.mergit/deps/`. Lancée depuis la prod, la commande renvoie vers `mergit:merge` depuis un dossier décompressé ;
depuis un dossier décompressé qui n'a pas cette version, refaites l'archive après `composer install`
([dépendances](dependances.md)).

## Deux livraisons en même temps

L'une est refusée (« Relancez »), ou les deux s'arrêtent pendant la simulation : relancez-les l'une après l'autre
([travail en équipe](travail-en-equipe.md#deux-livraisons-en-même-temps)).

## Un dépôt abîmé

```
Le relais est abîmé (…) :
  C:/git/relay

Renommez ce dossier, puis relancez : mergit recréera le relais et y remettra la dernière livraison connue de la prod.
```

Les fichiers internes de git ont été effacés. Le message dit quel dossier déplacer ou supprimer ; la commande
suivante le reconstruit ([la production](production.md#si-quelque-chose-a-été-supprimé-ou-abîmé)).

## L'archive dépasse la taille maximale

La commande supprime l'archive et liste ce qui pèse le plus. Excluez ce qui n'a pas à partir (s'il est ignoré par
le `.gitignore`), ou relevez la limite pour ce lancement : `--max-size=1G`, ou `--max-size=0` pour la lever
([taille maximale](commandes/pack.md#taille-maximale)).

## Limites connues

- **git 3** n'est pas pris en charge : une version de mergit suivra sa sortie.
- **Lancé depuis la prod**, un rollback ou un audit qui remplace `vendor/` le fait sous la commande en cours, qui
  tourne sur ce même `vendor/` : une erreur PHP à la fermeture reste possible. Quand `composer.lock` change, lancez-les
  depuis un dossier décompressé.
- **Les commandes `post_deploy`** prennent leurs arguments séparés par des espaces, sans guillemets : un argument ne
  peut pas contenir d'espace.
- **Un rollback ramène le code, pas la base de données** ([`mergit:rollback`](commandes/rollback.md)).
- **Un marqueur de conflit oublié en dév** part en prod si le serveur n'a pas touché au fichier : mergit ne le
  cherche que dans les fusions en conflit.
