# mergit:merge

[Documentation](../README.md) › [Commandes](../README.md#les-commandes) › `mergit:merge`

Livre le dossier décompressé dans la prod en passant par le relais : simulation, fusion confirmée, puis
dépendances, cache, assets et commandes de fin de déploiement.

**Où la lancer** : dans le dossier décompressé (B). `--abort` se lance aussi depuis la prod.

## Synopsis

```bash
php bin/console mergit:merge [--dry-run] [--abort] [-m|--message MESSAGE]
```

| Option | Effet |
|---|---|
| `--dry-run` | Simulation seule : le rapport, puis arrêt. Rien n'est appliqué à la prod. |
| `-m`, `--message` | Ajouté au titre de la livraison et du déploiement. |
| `--abort` | Abandonne une fusion restée en conflit dans la prod, après confirmation. |

## Exemples

```bash
php bin/console mergit:merge --dry-run
php bin/console mergit:merge -m "Correctif contact"
php bin/console mergit:merge --abort
```

## Déroulé

1. **Contrôles** : git, variables, dossiers séparés, aucune fusion en attente en prod, dépendances ignorées par le
   `.gitignore` de B et conformes à leur fichier de lock ([dépendances](../dependances.md#vérifiées-avant-de-partir)).
   Un écart arrête la commande avant toute écriture, `--dry-run` compris.
2. **Préparation** de B (`.git` créé s'il manque) et du relais (créé s'il manque).
3. **Garde-fou** : l'archive doit contenir la dernière livraison ; sinon, `Livrer quand même ? [o/N]`
   ([travail en équipe](../travail-en-equipe.md#le-garde-fou-source-head)).
4. **Livraison** : d'abord la question sur les fichiers que la prod protège, s'il y en a en danger
   ([`.gitignore` de la prod](../configuration.md#le-gitignore-de-la-prod)). Puis un commit construit *à côté* de B
   (ni HEAD ni index ne bougent), déposé sur une référence temporaire du relais. `main` n'est pas touché à ce stade.
5. **Simulation** dans la prod (`git merge-tree`) et **rapport** : nature de la prod, ajouts, modifications,
   renommages, **suppressions**, **conflits prévus**. `--dry-run` s'arrête là.
6. `Lancer la fusion dans <prod> ? [o/N]`, puis `Appliquer les N suppression(s) ? [o/N]`.
7. La livraison passe sur `main` du relais ; puis, selon la prod :
   - **nouvelle** (dossier absent ou vide) : le dossier est créé si besoin, puis le relais y est cloné ;
   - **en service sans historique** : son état est photographié (`Baseline prod`), rien n'est écrasé ; chaque
     fichier présent des deux côtés avec un contenu différent sera en conflit ;
   - **versionnée** : les modifications faites sur le serveur sont commitées (`Delta prod`).
8. **Fusion**. Sans conflit : commit `Déploiement 2026-12-08 09:10 — <message>`, avec les trailers `Source-HEAD`
   (HEAD de dév d'origine) et `Livraison`. Avec conflits : les dépendances de la livraison sont **archivées dans la
   prod** (rien n'est remplacé), puis viennent la liste (`chemin absolu:ligne`, cliquable dans PhpStorm) et un renvoi
   vers [`mergit:audit`](audit.md).
9. **Dépendances, cache, assets, `post_deploy`** ([après la fusion](#après-la-fusion)).

Quand la prod est déjà à jour, `mergit:merge` ne propose que les dépendances restées en retard.

## Le rapport

Le rapport annonce toujours la nature de la prod, **avant** la question : une faute de frappe dans
`MERGIT_TARGET_DIR` se voit (« nouvelle prod — le dossier n'existe pas : il sera créé… »).

**Suppressions.** Un fichier absent du dossier décompressé est une suppression : voulue s'il a été retiré du
projet, symptôme d'une archive incomplète sinon. Elles sont listées une à une et confirmées à part ; refusées, les
fichiers restent en prod. Un fichier renommé en dév n'est pas une suppression.

**Conflits.** Les marqueurs n'apparaissent que là où dév **et** prod ont modifié la même zone : un fichier modifié
seulement en dév est appliqué directement. La relecture complète, c'est le rapport, avant la fusion.

**Absents de la prod.** Un fichier du projet effacé en prod est listé à part, et une question propose de le remettre
([la production](../production.md#si-quelque-chose-a-été-supprimé-ou-abîmé)).

## Après la fusion

Après une fusion sans conflit (ou à la fin de [`mergit:audit`](audit.md)), les questions s'enchaînent :

```
Dépendances:
   vendor/ — composer.lock modifié → copie recommandée
 Copier vendor/ dans la prod ? [o/N]
```

1. **Dépendances** : une question par dossier dont la version en place diffère de celle qu'attend le code
   (« absent de la prod », « composer.lock modifié » ou « version en place inconnue »). La copie est archivée, puis
   mise en place par renommage ([dépendances](../dependances.md#la-copie-dans-la-prod)).
2. `Vider le cache de la prod (cache:clear) ? [o/N]`. Les dossiers de `var/cache` sont d'abord supprimés :
   `cache:clear` est elle-même une commande Symfony, et en `APP_ENV=prod` elle ne démarre pas sur le cache d'une
   version dont un paquet vient de disparaître.
3. `Recompiler les assets dans public/ (asset-map:compile) ? [o/N]`, seulement si la prod a un `importmap.php` ;
   recommandé quand `importmap.php` ou `assets/` ont changé. Après le cache : la compilation lit la configuration
   qu'il contient.
4. Chaque commande `post_deploy`, dans l'ordre : `Lancer « php bin/console doctrine:migrations:migrate » dans la
   prod ? [o/N]`. Une commande qui échoue arrête les suivantes : une migration ratée ne doit pas être suivie d'un
   traitement qui compte sur elle.

Toutes ces commandes sont lancées avec le `bin/console` de la prod, `--no-interaction` (la question a déjà été
posée), et **sans** les variables chargées depuis le `.env.local` de B : un `APP_ENV=dev` dans B ne doit pas
décider du cache de la prod.

## [OK] ou [ERROR]

Le résultat s'affiche en dernier, pour `merge`, `audit` et `rollback`. `[OK]` veut dire que tout ce qui a été
accepté a réussi ; répondre non est un choix, pas un échec.

| À la fin | Résultat |
|---|---|
| tout ce qui a été accepté a réussi | `[OK]` |
| une commande acceptée a échoué | `[ERROR]`, code retour 1 |
| `vendor/` absent de la prod, ou vide | `[ERROR]`, code retour 1 : le site ne peut pas démarrer |
| `vendor/` présent, mais pas à la version attendue | `[OK]` : la copie sera proposée à la prochaine fusion |

Sous la commande qui échoue, la cause tient en une ou deux lignes. Sa sortie complète est dans le
[journal](../journal.md), et à l'écran en `-vv`.

## Abandonner une fusion en conflit

```bash
php bin/console mergit:merge --abort
```

Abandonne la fusion restée en conflit dans la prod, après confirmation : les arbitrages déjà faits dans les fichiers
sont perdus, le commit `Delta prod` éventuel est conservé. Sans fusion en cours, il n'y a rien à abandonner. Lancée
depuis la prod, la commande n'a besoin d'aucune variable ([depuis la production](../configuration.md#depuis-la-production)).

## Voir aussi

- [Déployer, pas à pas](../deploiement.md)
- [`mergit:audit`](audit.md), [`mergit:rollback`](rollback.md)
- [Travail en équipe](../travail-en-equipe.md) : le garde-fou, les livraisons simultanées
