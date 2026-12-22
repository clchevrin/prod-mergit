# Déployer, pas à pas

[Documentation](README.md) › Déployer, pas à pas

Cette page suit une livraison du poste de dév jusqu'à la production. Elle suppose le bundle
[installé](installation.md) dans l'application.

## En bref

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

Le premier déploiement et les suivants suivent la même séquence : `mergit:merge` reconnaît une prod nouvelle,
une prod en service sans historique git, ou une prod déjà versionnée.

## 1. Préparer l'archive, sur le poste de dév

Une fois par projet, `mergit:init` écrit les réglages du projet (et les chemins du serveur, si vous les
connaissez déjà). Avant chaque livraison :

1. commitez et poussez votre travail : `mergit:pack` signale ce qui ne l'est pas, sans s'arrêter ;
2. après un pull qui a changé un fichier de lock, lancez `composer install` (ou `npm install`,
   `php bin/console importmap:install`) : `mergit:pack` refuse un dossier de dépendances qui ne correspond pas à
   son fichier de lock ;
3. lancez `mergit:pack`.

```bash
php bin/console mergit:pack
```

L'archive (`monprojet-20261208-153012.zip`) contient le dossier du projet entier, `.git` et dépendances compris.
La commande finit par les étapes suivantes à mener sur le serveur. Le détail : [`mergit:pack`](commandes/pack.md).

## 2. Transporter et décompresser

Déposez l'archive sur le serveur et décompressez-la, hors de la prod et hors du relais : elle contient un dossier
`monprojet/`, le **dossier décompressé (B)**. Toutes les commandes qui suivent se lancent depuis ce dossier.

Si son `.env.local` ne contient pas encore les chemins du serveur, `mergit:init` les demande
([chemins du serveur](configuration.md#chemins-du-serveur)).

## 3. Contrôler

```bash
php bin/console mergit:check
```

La commande passe tout en revue sans rien écrire : git, PHP, variables, relais, dépendances, état de la prod. Elle
sort en échec s'il reste un point bloquant. Le détail : [`mergit:check`](commandes/check.md).

## 4. Simuler

```bash
php bin/console mergit:merge --dry-run
```

La simulation dépose la livraison sur une référence temporaire du relais, calcule la fusion dans la prod sans
toucher à ses fichiers, puis affiche le rapport :

- la **nature de la prod** : nouvelle, en service sans historique git, ou versionnée ; une faute de frappe dans
  `MERGIT_TARGET_DIR` se voit ici (« nouvelle prod — le dossier n'existe pas : il sera créé… ») ;
- les ajouts, modifications, renommages et **suppressions** ;
- les **conflits prévus** : les fichiers modifiés à la fois en dév et sur le serveur, dans la même zone.

Relisez-le : un rapport qui annonce 50 fichiers modifiés quand vous en avez changé 2 signale une archive qui n'est
pas à jour.

## 5. Fusionner

```bash
php bin/console mergit:merge -m "Correctif contact"
```

Les questions viennent toutes en `[o/N]`, dans cet ordre :

1. `Livrer quand même ?`, seulement si l'archive ne contient pas la dernière livraison
   ([garde-fou](travail-en-equipe.md#le-garde-fou-source-head)) ;
2. `Est-ce volontaire ? Les remplacer ?`, seulement si la livraison remplacerait des fichiers que le
   `.gitignore` de la prod protège ([`.gitignore` de la prod](configuration.md#le-gitignore-de-la-prod)) ;
3. puis le rapport de la simulation s'affiche, et `Lancer la fusion dans <prod> ?` ;
4. `Appliquer les N suppression(s) ?`, s'il y en a ;
5. après une fusion sans conflit, la copie de chaque dossier de dépendances qui a changé
   (`Copier vendor/ dans la prod ?`), `cache:clear`, `asset-map:compile` si la prod a un `importmap.php`, puis
   chaque commande `post_deploy`.

Le résultat vient en dernier : `[OK]` si tout ce qui a été accepté a réussi, `[ERROR]` sinon. Le détail :
[`mergit:merge`](commandes/merge.md).

## 6. Boucler une fusion en conflit

Quand la fusion s'arrête sur des conflits, la commande liste les fichiers à arbitrer (`chemin absolu:ligne`,
cliquable dans PhpStorm) et renvoie vers l'audit :

```bash
php bin/console mergit:audit
```

Arbitrez les marqueurs dans les fichiers, répondez aux questions sur les autres conflits, puis relancez l'audit
jusqu'à ce que plus rien n'attende : il crée alors le commit de déploiement, puis propose dépendances, cache,
assets et commandes `post_deploy`. Il se lance aussi depuis la prod. Le détail : [`mergit:audit`](commandes/audit.md).

## 7. Vérifier

```bash
php bin/console mergit:log
```

Le dernier déploiement est en tête, avec le commit de dév dont il vient. Chaque commande a aussi laissé un
[journal](journal.md), annoncé en fin de course par son code.

## En cas de problème

| Situation | Commande |
|---|---|
| Une fusion en conflit à abandonner | `php bin/console mergit:merge --abort` |
| Un déploiement terminé à défaire | `php bin/console mergit:rollback` |
| Un rollback à défaire | `php bin/console mergit:rollback --annuler` |
| Un message à comprendre | [Dépannage](depannage.md), et le journal de la commande |

## Premier déploiement

`mergit:merge` reconnaît trois situations, et l'annonce dans le rapport avant toute question :

- **prod nouvelle** (dossier absent ou vide) : le dossier est créé si besoin, puis le relais y est cloné ;
- **prod en service sans historique git** : son état est photographié (`Baseline prod`), rien n'est écrasé ;
  chaque fichier présent des deux côtés avec un contenu différent sera en conflit ;
- **prod versionnée** : les modifications faites sur le serveur sont commitées (`Delta prod`), puis la livraison
  est fusionnée.

Le relais est créé au premier `mergit:merge`, s'il n'existe pas.
