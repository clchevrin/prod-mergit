# mergit:log

[Documentation](../README.md) › [Commandes](../README.md#les-commandes) › `mergit:log`

Historique de la prod : quelle version tourne, depuis quand, venue de quel commit de dév.

**Où la lancer** : dans le dossier décompressé ou dans la prod.

## Synopsis

```bash
php bin/console mergit:log [<limit>]
```

| Argument | Effet |
|---|---|
| `limit` | Nombre d'entrées affichées. Par défaut : 10. |

## Exemples

```bash
php bin/console mergit:log
php bin/console mergit:log 30
```

## Ce qui s'affiche

La ligne principale de la prod, du plus récent au plus ancien :

| Type | Ce que c'est |
|---|---|
| Déploiement | commit de fusion, avec le HEAD de dév d'origine (colonne « Source (dév) ») |
| Delta prod | modifications faites sur le serveur, commitées avant une fusion ou un rollback |
| Baseline | état d'une prod en service, photographié avant son premier déploiement |
| Livraison | prod installée par clone du relais |

Puis les retours arrière (tags `avant-rollback-…`, `avant-annulation-…`) et, s'il y en a une, la fusion qui attend
ses arbitrages :

```
[WARNING] Une fusion attend ses arbitrages : « mergit:audit » pour la boucler, « mergit:merge --abort » pour l’abandonner.
```

## Voir aussi

- [`mergit:rollback`](rollback.md)
- [La production](../production.md) : ce que mergit écrit dans le `.git` de la prod
