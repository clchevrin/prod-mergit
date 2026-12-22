# mergit:rollback

[Documentation](../README.md) › [Commandes](../README.md#les-commandes) › `mergit:rollback`

Ramène la prod à l'état d'avant le dernier déploiement ; `--annuler` revient sur le dernier rollback.

**Où la lancer** : dans le dossier décompressé ou dans la prod.

## Synopsis

```bash
php bin/console mergit:rollback [--annuler]
```

| Option | Effet |
|---|---|
| `--annuler` | Revient sur le dernier rollback (tag `avant-rollback-…`). |

## Exemples

```bash
php bin/console mergit:rollback
php bin/console mergit:rollback --annuler
```

## Déroulé

1. L'état visé est le premier parent de la dernière fusion ; ce qui sera quitté est listé, puis la confirmation
   demandée. Si l'archive d'une dépendance a été supprimée à la main : choix entre **annuler le rollback** (par
   défaut) et **ramener le code en gardant les dépendances actuelles**.
2. Les fichiers suivis modifiés sur le serveur sont commités (`Delta prod`).
3. Les dépendances reviennent à la version qu'attend le code visé, depuis leurs archives. Elles passent avant le
   code : si le site garde un fichier de `vendor/` ouvert, la commande s'arrête sans avoir touché au code. Arrêtez le
   pool IIS de l'application, puis relancez-la.
4. Un tag `avant-rollback-AAAAMMJJ-HHMMSS` garde l'état quitté, puis le code revient à l'état visé.
5. `cache:clear` et `asset-map:compile` sont proposés. Les commandes `post_deploy` ne le sont pas : **un rollback
   ramène le code, pas la base de données**. Après une migration Doctrine, le schéma reste dans son nouvel état ;
   c'est à vous de décider s'il faut la défaire (`doctrine:migrations:migrate prev`), avant le rollback, tant que le
   code qui la connaît est encore en place.

Le résultat vient en dernier, `[OK]` ou `[ERROR]` ([détails](merge.md#ok-ou-error)).

## Seul le code revient en arrière

Ce que le serveur a produit garde son état actuel, dans un dossier ignoré par git ou non : un document déposé,
remplacé ou supprimé par un agent depuis le déploiement reste tel quel. mergit les reconnaît à ce qu'ils ne sont
dans aucune livraison, et les liste :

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

## Revenir sur un rollback

`--annuler` revient sur le dernier rollback (au tag `avant-rollback-…`), en posant à son tour un tag
`avant-annulation-…`. Les documents changés entre-temps restent à jour. Rien n'est jamais perdu : chaque état
quitté reste dans un tag.

## Pourquoi pas git revert

Une fusion annulée par revert reste « déjà fusionnée » : la livraison suivante ne réappliquerait pas son contenu.
Le rollback déplace donc la branche de la prod, et garde l'état quitté dans un tag.

## Depuis la prod ou depuis le dossier décompressé

Lancé depuis la prod, un rollback qui remplace `vendor/` le fait sous la commande en cours, qui tourne sur ce même
`vendor/` : une erreur PHP à la fermeture reste possible. Quand `composer.lock` diffère entre la version quittée et
la version visée, préférez le lancer depuis un dossier décompressé.

## Voir aussi

- [Dépendances](../dependances.md#retour-arrière) : archives introuvables, version gardée
- [`mergit:log`](log.md) : les rollbacks et leurs tags
