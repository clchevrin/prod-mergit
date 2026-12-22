# Travail en équipe

[Documentation](README.md) › Travail en équipe

Plusieurs postes de dév, un dépôt git commun, un relais par projet sur chaque serveur : celui qui livre a raison sur
ce qu'il déploie.
Les désaccords entre développeurs se règlent en amont, dans le dépôt commun ; mergit veille à ce qu'une livraison
n'en défasse pas une autre sans le dire.

## Bonnes pratiques

1. **Commitez et poussez avant `mergit:pack`.** Une correction livrée sans commit disparaît à la livraison suivante
   d'un collègue. `mergit:pack` le rappelle ([travail pas encore partagé](commandes/pack.md#travail-pas-encore-partagé)).
2. **Après un pull qui change un fichier de lock, installez** (`composer install`, `npm install`,
   `php bin/console importmap:install`) : `mergit:pack` refuse sinon
   ([dépendances installées](commandes/pack.md#dépendances-installées)).
3. **Une règle de fins de ligne commune** dans le `.gitattributes` : `mergit:pack` la propose
   ([fins de ligne](commandes/pack.md#fins-de-ligne)).
4. **Livrez depuis la branche principale**, une fois la pull request fusionnée en « Create a merge commit » ; ne
   modifiez pas (amend, rebase) un commit déjà livré ([garde-fou](#le-garde-fou-source-head)).
5. **Livrez depuis un clone git**, pas depuis un « Download ZIP » ni une copie sans `.git`
   ([livraison sans .git](#une-livraison-sans-git)).
6. **Une seule personne livre à la fois** sur un relais ([deux livraisons en même temps](#deux-livraisons-en-même-temps)).
7. **Relisez le rapport de `mergit:merge --dry-run`** : un rapport qui annonce 50 fichiers modifiés quand vous en
   avez changé 2 signale une archive qui n'est pas à jour.
8. **Relisez vos fichiers avant de livrer** : un marqueur de conflit oublié en dév (`<<<<<<<`) part tel quel en prod
   si le serveur n'a pas touché au fichier ; mergit ne le cherche que dans les fusions en conflit.

## Le garde-fou Source-HEAD

Chaque livraison note dans le trailer `Source-HEAD` le commit de dév dont l'archive est issue. À la livraison
suivante, `mergit:merge` vérifie que l'historique de la nouvelle archive contient ce commit. Les deux historiques
restent séparés : aucun commit de dév n'entre dans le git de la prod ; seuls cet identifiant et le `.git` qu'emporte
l'archive les relient.

Cas concret : un premier poste livre une v2 (ajoute `Export.php`, modifie `ContactController.php`). Un autre poste
packe ensuite depuis une branche qui n'a pas la v2. Sans contrôle, sa livraison annulerait la modification du
contrôleur sans rien dire. Avec :

```
Ce dossier connaît le commit de dév de la dernière livraison (abc1234), sans l'avoir dans son historique.
Deux explications possibles :
 - ce commit a été réécrit (squash d'une pull request, rebase, amend) : son contenu est sans doute là ;
 - l'archive vient d'une branche ou d'un poste qui ne l'a pas fusionné : livrer annulerait ses changements.
Dans le doute, répondez non et comparez avec « mergit:merge --dry-run ».

 Livrer quand même ? [o/N]
```

### Quand la question est posée

- L'archive connaît le commit de la dernière livraison sans l'avoir dans son historique : c'est le message ci-dessus.
- L'archive ne connaît pas du tout ce commit : poste qui n'a pas récupéré la dernière livraison, ou `.git` recréé.
  La question est la même.

« non » par défaut, et en `-n` ; `--dry-run` ne la pose pas, et son rapport montre ce que la livraison changerait.
Le garde-fou ne bloque pas : un historique réécrit après une livraison laisserait sinon la suivante sans issue.
`mergit:check` signale le cas comme point d'attention.

### Ne pas avoir la question

- Livrez depuis la branche principale une fois la pull request fusionnée, et préférez « Create a merge commit » à
  « Squash and merge » ou « Rebase and merge », qui remplacent les commits de la branche.
- Ne modifiez pas (amend, rebase) un commit déjà livré.

Pour revenir en arrière, c'est `mergit:rollback` en prod, ou un `git revert` en dév, qui garde l'historique et passe
le garde-fou sans question.

## Une livraison sans .git

Un projet livré sans git n'a rien à vérifier : c'est un fonctionnement normal, et seul le rapport du `--dry-run`
montre alors ce qui changerait. Si la dernière livraison venait d'un projet versionné et que la nouvelle archive n'a
pas de `.git`, la commande l'annonce et demande de relire le rapport avec attention ; la livraison **suivante** ne
pourra pas être vérifiée non plus. Livrez depuis un clone git, pas depuis un « Download ZIP » ni une copie sans
`.git`.

## Deux livraisons en même temps

Deux `mergit:merge` lancés au même moment sur le même relais ne se marchent pas dessus : rien n'est appliqué en
double. Selon le moment, l'un des deux est refusé (« relancez »), ou les deux s'arrêtent pendant la simulation :
relancez-les l'un après l'autre.

## Un dossier créé par un autre compte Windows

Par sécurité, git refuse de travailler dans un dossier qui appartient à un autre compte. Cas concret : un collègue a
installé la prod avec son compte, ou depuis un terminal administrateur, et vous livrez la suite avec le vôtre. La
commande donne la raison, puis demande :

```
Git refuse de travailler dans ce dossier, parce qu'il appartient à un autre compte :
  C:/var/www
…
Autoriser git à travailler dans ce dossier avec votre compte ? [o/N]
```

- **Oui** : mergit le note dans la configuration git de votre compte (`safe.directory`), pour ce seul dossier, et
  continue. La question ne revient plus.
- **Non** (et en `-n`) : la commande s'arrête, la prod n'a pas bougé.

La prod, le relais et le dossier décompressé ont chacun leur question, s'ils sont concernés. `mergit:check` ne
demande rien : il signale le dossier comme point bloquant.
