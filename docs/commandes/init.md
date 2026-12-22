# mergit:init

[Documentation](../README.md) › [Commandes](../README.md#les-commandes) › `mergit:init`

Renseigne, par questions, les chemins du serveur (`.env.local`) et les réglages du projet
(`config/packages/prod_mergit.yaml`), puis les écrit après confirmation.

**Où la lancer** : sur le poste de dév ou dans le dossier décompressé. Refusée dans une prod, et en mode non
interactif (`-n`).

## Synopsis

```bash
php bin/console mergit:init
```

Pas d'argument ni d'option propre.

## Les questions

1. **Chemins du serveur** : relais et prod. Chaque réponse est contrôlée (chemin absolu, relais absent, vide ou
   bare, prod différente de ce dossier, dossiers non imbriqués). Sans réponse, la variable est écrite vide :
   pratique sur le poste quand on ne les connaît pas encore.
2. **Réglages du projet** : `max_size`, exclusions, `keep`, `post_deploy`, contrôlés avec les mêmes règles que le
   reste (exclusion ignorée par le `.gitignore`, `keep` au moins 1…). Les listes se saisissent séparées par `|`
   (`var/cache | var/log`), les commandes sans `php bin/console`.

Chaque question propose la valeur en place :

| Saisie | Effet |
|---|---|
| Entrée | garde la valeur proposée |
| `-` | vide la valeur |
| `?` | affiche un exemple et le format attendu, puis repose la question |

## Ce qui est écrit

- **`.env.local`** : seules les lignes `MERGIT_RELAY_DIR` et `MERGIT_TARGET_DIR` changent, remplacées sur place ou
  ajoutées ; le fichier est créé s'il manque. Les chemins sont écrits avec des `/` et entre apostrophes.
- **`config/packages/prod_mergit.yaml`** : le fichier complet s'affiche avant la confirmation. S'il existe déjà, il
  est **réécrit** : les commentaires ajoutés à la main sont perdus.

Après confirmation, les deux fichiers sont écrits même si toutes les réponses sont vides (variables vides,
réglages par défaut). Relancez la commande pour modifier une valeur.

## Voir aussi

- [Configuration](../configuration.md) : le rôle de chaque variable et de chaque réglage
- [`mergit:check`](check.md) : contrôle la configuration
