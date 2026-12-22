# Dépendances

[Documentation](README.md) › Dépendances

Les dossiers de dépendances ne passent pas par git : ils sont lourds, et le serveur ne peut pas les réinstaller. mergit
les copie depuis le dossier décompressé, après confirmation, et les archive dans la prod à chaque version de leur
fichier de lock. Un rollback les retrouve.

## Les dossiers concernés

| Dossier | Fichier de lock | Relevé de l'installation | Commande d'installation |
|---|---|---|---|
| `vendor/` | `composer.lock` | `vendor/composer/installed.json` | `composer install` |
| `node_modules/` | `package-lock.json` | `node_modules/.package-lock.json` (npm 7 et plus) | `npm install` |
| `assets/vendor/` | `importmap.php` | `assets/vendor/installed.php` | `php bin/console importmap:install` |

Seuls les dossiers présents dans le projet sont pris en compte. Ils doivent être ignorés par le `.gitignore` du
projet ([configuration](configuration.md#le-gitignore-du-projet)), et `mergit:pack` refuse de les exclure de
l'archive.

## Vérifiées avant de partir

Chaque dossier doit contenir ce qu'attend son fichier de lock : la prod l'archive sous la version de ce fichier, et
les livraisons suivantes le croiraient à jour. Cas concret : un collègue ajoute dompdf (`composer require`) et pousse
`composer.lock` ; vous le récupérez, oubliez `composer install`, et livrez le premier. Votre `vendor/`, sans dompdf,
partirait en prod sous la version du nouveau `composer.lock`.

mergit compare donc le fichier de lock au relevé que tient l'outil d'installation, paquet par paquet :

- paquet absent, ou installé dans une autre version ;
- autre commit d'une même branche (`dev-main`, par exemple), sauf pour un paquet en dépôt `path` ;
- paquet installé mais plus dans `composer.lock` (Composer seulement).

Un paquet de dév n'est attendu que s'il a été installé (pas après `composer install --no-dev`) ; un paquet npm
facultatif ou de dév peut manquer ; pour `importmap.php`, seules comptent les entrées téléchargées (avec une
version). Sans fichier de lock ou sans relevé (npm 6, yarn), le dossier est « non vérifiable » : rien n'est affirmé,
et la livraison part.

| Commande | En cas d'écart |
|---|---|
| `mergit:pack` | refuse l'archive |
| `mergit:check` | point bloquant |
| `mergit:merge` | s'arrête avant toute écriture, `--dry-run` compris |

```
[ERROR] vendor/ ne correspond pas à composer.lock :
         - dompdf/dompdf : absent
        Livré tel quel, le dossier serait archivé en prod sous la version de son fichier de lock, et les
        livraisons suivantes le croiraient à jour.
        Lancez « composer install », puis relancez mergit:pack.
```

## La version d'un dossier

La version qu'attend le code est l'empreinte git de son fichier de lock (ses 12 premiers caractères) : la même sur le
poste et sur le serveur, quelles que soient les fins de ligne. Le registre `.mergit/deps/installed.json` note la
version en place dans la prod. La copie n'est proposée que si les deux diffèrent, avec la raison :

- « absent de la prod » ;
- « composer.lock modifié » ;
- « version en place inconnue ».

## La copie dans la prod

```
Dépendances:
   vendor/ — composer.lock modifié → copie recommandée
 Copier vendor/ dans la prod ? [o/N]
```

- La copie est **archivée** (`.mergit/deps/vendor-3f9a2c1d0b4e.zip`), extraite à côté, puis mise en place **par
  renommage** : le site ne tourne jamais sur un dossier à moitié copié. Trois livraisons dont une seule change
  `composer.lock` donnent deux archives.
- Si un fichier du dossier est ouvert par le site, le renommage échoue. La commande le dit, et remet l'ancienne
  version :

  ```
  vendor/ n'a pas pu être déplacé : un de ses fichiers est sans doute ouvert par le site.
  Arrêtez le pool IIS de l'application, puis relancez « mergit:merge » depuis le dossier décompressé.
  ```

- `vendor/` est mis en place **en dernier**, après `node_modules/` et `assets/vendor/` : lancée depuis la prod, la
  commande tourne elle-même sur ce `vendor/`, et tout ce qui suit tourne dans des processus séparés, qui démarrent
  sur le nouveau.

## Archives gardées

Sans réglage, toutes les archives sont gardées dans `.mergit/deps/`. Avec `dependencies.keep: 3`, seules les 3
versions les plus récentes de chaque dossier restent après une mise en place ; la version en place et celle qu'elle
remplace ne sont jamais supprimées. Une archive peut aussi être supprimée à la main : la version est alors perdue
pour le rollback, qui le dira au lieu d'échouer ([retour arrière](#retour-arrière)).

## Fusion en conflit

Quand la fusion s'arrête sur des conflits, `mergit:merge` archive déjà dans `.mergit/deps/` de la prod les
dépendances de la livraison, sans rien remplacer. `mergit:audit` les y trouve à la fin des arbitrages, même lancé
depuis la prod, qui ne sait pas où est le dossier décompressé.

## Retour arrière

`mergit:rollback` ramène chaque dossier à la version qu'attend le code visé, depuis ses archives, et seulement s'il
doit changer. Les dépendances passent avant le code : si le site garde un fichier de `vendor/` ouvert, la commande
s'arrête sans avoir touché au code.

Si l'archive voulue a disparu (supprimée à la main, ou par `keep`), deux choix sont proposés :

- **annuler le rollback**, par défaut et en `-n` ;
- **ramener le code en gardant les dépendances actuelles**.

## vendor/ absent ou pas à jour

| À la fin du déploiement | Résultat |
|---|---|
| `vendor/` absent de la prod, ou vide | `[ERROR]`, code retour 1 : le site ne peut pas démarrer |
| `vendor/` présent, mais pas à la version attendue | `[OK]` : un « non » à la copie est un choix, elle sera proposée à la prochaine fusion |

## Paquets en dépôt path

Un paquet Composer installé depuis un dossier du poste (dépôt `path`) n'est qu'un lien dans `vendor/` : `mergit:pack`
suit le lien et met ses fichiers dans l'archive, et l'archive de `vendor/` en prod les contient aussi
([`mergit:pack`](commandes/pack.md#paquets-en-dépôt-path)).

## Venir de la 0.x

Un dossier de dépendances copié par l'ancien `mergit:deps` est inconnu du registre : au premier déploiement en 1.0, il
est archivé sous la version d'avant le déploiement avant d'être remplacé, pour que le premier rollback le retrouve.
