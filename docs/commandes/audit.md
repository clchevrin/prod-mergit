# mergit:audit

[Documentation](../README.md) › [Commandes](../README.md#les-commandes) › `mergit:audit`

Boucle une fusion restée en conflit dans la prod : liste ce qui reste à arbitrer, fait trancher les conflits sans
marqueur, puis crée le commit de déploiement quand plus rien n'attend.

**Où la lancer** : dans le dossier décompressé ou dans la prod.

## Synopsis

```bash
php bin/console mergit:audit
```

Pas d'argument ni d'option propre. À relancer après chaque série d'arbitrages.

## La prod auditée

L'audit porte **toujours sur la prod**, d'où qu'on le lance : depuis le dossier décompressé, celle de
`MERGIT_TARGET_DIR` ; depuis la prod, le dossier courant. Pratique quand on arbitre les marqueurs avec un éditeur
ouvert sur le serveur : le terminal est déjà au bon endroit.

## Ce qui reste à arbitrer

### Les marqueurs

Les marqueurs `<<<<<<<`, `=======` et `>>>>>>>` sont à arbitrer dans les fichiers, désignés par `chemin
absolu:ligne`. Un seul oublié suffit pour que la fusion reste ouverte. Une page d'aide ou un test qui en cite n'est
pas pris pour un conflit : mergit compare avec les versions d'origine du fichier.

### Les autres conflits

Ils n'ont aucune marque dans le fichier : une question par fichier.

| Conflit | Choix |
|---|---|
| supprimé en dév, modifié en prod | garder la version prod · le supprimer, comme en dév · plus tard |
| supprimé en prod, modifié en dév | le laisser supprimé, comme en prod · reprendre la version dév · plus tard |
| binaire modifié des deux côtés | garder la version prod · prendre la version dév · plus tard |
| renommé des deux côtés, sous deux noms | garder le nom de la prod · prendre le nom de la dév · plus tard |

Sous le nom choisi, git a déjà réuni les changements des deux côtés ; s'ils touchent la même ligne, il reste des
marqueurs à arbitrer.

« plus tard » est la réponse par défaut, et celle de `-n`. Tant que quelque chose attend, l'audit liste ce qui
reste ; on le relance après chaque série d'arbitrages.

## Quand tout est arbitré

Le commit de déploiement est créé avec le message préparé par `mergit:merge`. **Seuls les fichiers de la fusion
sont indexés** : un document déposé en prod pendant l'arbitrage n'entre pas dans le commit de déploiement (un
rollback l'effacerait sinon) ; il partira au prochain `Delta prod`.

Viennent ensuite dépendances, cache, assets et commandes `post_deploy`, comme après `mergit:merge`
([après la fusion](merge.md#après-la-fusion)), et le résultat, `[OK]` ou `[ERROR]`. Les dépendances viennent des
archives que `mergit:merge` a préparées dans la prod au moment du conflit : l'audit les trouve même lancé depuis la
prod, qui ne sait pas où est B.

## Lancer l'audit depuis le dossier décompressé

Si un marqueur casse le démarrage de `bin/console` dans la prod, aucune commande n'y démarre plus ; Symfony
répond :

```
ParseError … syntax error, unexpected token "<<"
```

C'est le cas d'un conflit dans `src/Kernel.php` ou dans un fichier de `config/` et, en `APP_ENV=dev`, dans
n'importe quelle classe de `src/` (un contrôleur suffit) : Symfony y reconstruit son conteneur dès qu'un fichier
change. L'audit se lance alors depuis le dossier décompressé, dont le code n'a pas de marqueurs. Depuis la prod,
c'est aussi la version de mergit installée en prod qui tourne, pas celle de la livraison.

## Voir aussi

- [`mergit:merge`](merge.md) : `--abort` pour abandonner la fusion au lieu de la boucler
- [Dépannage](../depannage.md)
