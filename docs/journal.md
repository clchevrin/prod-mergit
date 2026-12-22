# Journal et verbosité

[Documentation](README.md) › Journal et verbosité

## Le journal

Chaque commande tient un journal et l'annonce en fin de course, qu'elle réussisse ou non, par son code et son
fichier :

```
Journal 7F3A2C : …/var/log/mergit/2026-12-15_141020_merge_7F3A2C.log
```

Il est dans `var/log/mergit/` du dossier **d'où la commande est lancée** (dossier décompressé, poste ou prod). Le
code suffit pour le retrouver : il est dans le nom du fichier.

### Ce qu'il contient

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

### Bon à savoir

- Les 50 plus récents sont gardés.
- Ils ne sont jamais livrés en prod, même si le projet n'ignore pas `var/` : un `.gitignore` est déposé dans leur
  dossier.
- Les mots de passe des URL (`mysql://user:***`) et les variables `…PASSWORD`, `…SECRET`, `…TOKEN`, `…API_KEY` sont
  masqués. Un secret affiché autrement par une commande `post_deploy` y resterait : relisez un journal avant de le
  transmettre.
- Un journal impossible à écrire n'empêche pas la commande de tourner ; il n'est alors pas annoncé.

## Verbosité

Les options de verbosité de Symfony valent pour toutes les commandes :

| Niveau | Ce qui s'affiche |
|---|---|
| normal | Les étapes et leur résultat |
| `-v` | En plus, chaque commande `git` exécutée et son dossier |
| `-vv` | En plus, la sortie de chaque commande `git` et de `bin/console` |
| `-q` | Seulement les erreurs, sur la sortie d'erreur ; les questions `[o/N]` prennent « non » |
| `--silent` | Rien, pas même les erreurs : seul le code de retour renseigne |

`mergit:pack` ajoute à `-v` le détail des éléments laissés hors du zip (20 au plus par liste), et à `-vv` ce que le
`.gitignore` fait de chaque chemin contrôlé (`vendor/ : ignoré`) et les listes complètes.
