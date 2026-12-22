# La production

[Documentation](README.md) › La production

## Ce que mergit y écrit

- **Dans `.git`** : les commits `Baseline prod`, `Delta prod` et `Déploiement`, les tags `avant-rollback-…` et
  `avant-annulation-…`, le remote vers le relais, la marque `mergit.prod` dans la configuration locale
  ([depuis la production](configuration.md#depuis-la-production)).
- **Dans `.mergit/`** : la dernière livraison déployée et une copie des livraisons, pour reconstruire un historique
  perdu ; dans `.mergit/gitignore`, les lignes que la prod garde après un « non »
  ([`.gitignore` de la prod](configuration.md#le-gitignore-de-la-prod)).
- **Dans `.mergit/deps/`** : les archives des dépendances et le registre `installed.json`
  ([dépendances](dependances.md)).

`.mergit/` est exclu de git (`.git/info/exclude`) : un `Delta prod` n'embarque jamais d'archives. Une archive peut
être supprimée à la main, ou par `dependencies.keep` : la version est alors perdue pour le rollback, qui le dira au
lieu d'échouer.

Sur un serveur où git n'a jamais été configuré, les commits de mergit sont signés `prod-mergit <mergit@localhost>`
plutôt que d'échouer sur « Please tell me who you are ».

## Si quelque chose a été supprimé ou abîmé

La prod et le relais gardent chacun de quoi reconstruire l'autre. La fusion suivante s'en charge, et l'annonce dans
son rapport.

| Ce qui a disparu | Ce que fait `mergit:merge` |
|---|---|
| `.git` de la prod | l'historique repart de la dernière livraison, notée dans `.mergit/` |
| relais (supprimé ou vidé) | recréé, la dernière livraison est reprise de la prod |
| relais **et** `.git` de la prod | les deux sont refaits depuis la copie `.mergit/livraison.bundle` |
| `.git` **et** `.mergit/` de la prod | l'historique repart de zéro, même si le relais est là : ce qui diffère est en conflit, ce qui a été supprimé en dév reste en prod, rien n'est écrasé |
| `.git` du dossier décompressé | recréé |
| un fichier du projet, effacé en prod | listé dans « Absents de la prod », une question propose de le remettre |
| `vendor/` (supprimé ou vidé), archive abîmée | la copie est proposée, l'archive refaite |
| `.gitignore` de la prod | celui de la livraison s'applique : `vendor/` et `.env.local` n'entrent pas dans git |

Un dépôt **abîmé** (fichiers internes de git effacés) arrête la commande : le message dit quel dossier déplacer, et
la fusion suivante le reconstruit. `mergit:check` le signale avant la livraison.

Si le `.git` de l'archive ne connaît pas du tout la dernière livraison, `mergit:merge` demande
`Livrer quand même ? [o/N]` : soit ce `.git` a été recréé, soit l'archive vient d'un poste en retard
([garde-fou](travail-en-equipe.md#le-garde-fou-source-head)).
