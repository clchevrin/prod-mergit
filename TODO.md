# TODO — refonte prod-mergit v1.0.0

Ce fichier sert de point de reprise pour une nouvelle session : il contient tout ce qui a
été décidé (30/11/2026, complété le 08/12/2026). **Les 6 lots sont codés et testés**
(08/12/2026) ; le lot 7 (21/12/2026) reprend les retours d'un bac à sable à plusieurs postes
(décisions 38 à 42). Reste : relecture d'ensemble par la développeuse, commits, tag `v1.0.0`.
La v1.0.0 compte comme première version : aucune compatibilité avec la 0.x n'est assurée.

## Règles de travail

- Lire ce fichier en entier avant de toucher au code.
- Code compatible **PHPStan niveau max** (`composer analyse`) ; tests PHPUnit écrits **et lancés**
  à chaque lot (`composer test`, environ 25 min et 175 tests en v1.0.0 : la suite monte de vrais
  dépôts git ; l'outil terminal du MCP rend la main avant la fin, lancer en arrière-plan avec
  la sortie dans un fichier et attendre la ligne « Time: » ; pour itérer, `--filter` sur les
  classes touchées).
- Synthèse des changements dans la réponse, pas dans les fichiers de code.
- Style PHP compact : PHPDoc sur une ligne (`/** … */`) quand elle tient en une phrase ou
  un seul tag ; méthode dont le corps n'est qu'un `return` sur une ligne ; constructeur à
  corps vide en `) {}` ; au-delà d'environ 160 caractères, forme multiligne.
- Jamais de commit à la place de la développeuse : donner la commande, proposer un message
  de commit prêt à l'emploi à la fin de chaque lot.
- Les anciennes commandes sont supprimées (lot 5). Tant que la v1.0.0 n'est pas relue,
  commitée et taguée, ne pas installer le paquet sur un serveur : rester en `v0.3.0`.
- Écritures via le MCP PhpStorm : une à la fois (en parallèle, PhpStorm peut les bloquer).
- Terminal PhpStorm = PowerShell (pas de `&&`, utiliser `;`).

## Environnement constaté

- Poste de dév : Git 2.42, PHP 8.2.12. Serveurs : Git « sûrement la dernière version ».
- Tags existants : `v0.1.0`, `v0.2.0`, `v0.3.0` → cette refonte sort en **v1.0.0**.
- PHPStan 2.3 installé ; configuration versionnée dans `phpstan.neon.dist` (`phpstan.neon` est
  ignoré par git, réservé aux surcharges locales). Niveau max, sans baseline depuis le lot 5.

## Pourquoi la refonte

13 commandes aujourd'hui, réparties entre la copie décompressée (B) et la prod (D), avec
une variable `MERGIT_RELAY_DIR` à garder identique dans deux `.env.local` (panne la plus
fréquente). Cible : **6 commandes**, toute la configuration dans B seulement.

Rappel des emplacements : A = poste de dév, B = dossier décompressé sur le serveur,
C = relais bare (`MERGIT_RELAY_DIR`), D = prod (`MERGIT_TARGET_DIR`).

## Commandes cibles

| Commande | Rôle |
|---|---|
| `mergit:pack` | zip du projet complet, `.git` compris (inchangée) |
| `mergit:check` | vérifie la configuration, n'applique rien |
| `mergit:merge` | tout le flux B → C → D ; options `--dry-run` (remplace diff/preview), `--abort`, `-m` |
| `mergit:audit` | suivi des conflits puis commit normé |
| `mergit:rollback` | retour arrière avec tag ; `--annuler` pour revenir en avant |
| `mergit:log` | historique des déploiements |

Supprimées au lot 5 : `remote`, `preview`, `push`, `baseline`, `deps`, `diff`, `abort`.

Toutes les commandes ciblent `MERGIT_TARGET_DIR`, ou le dossier courant si la variable est
absente : `audit`, `log`, `rollback` fonctionnent donc aussi bien depuis B que depuis D.
Toutes respectent la verbosité (`-v` : commandes git exécutées ; `-vv` : leur sortie).

## Décisions validées

1. **Version de git** : toute commande lit `git --version` ; en dessous de **2.38**
   (requis par `git merge-tree --write-tree`) ou git introuvable → arrêt avec
   « Exécution impossible : Git X détecté, 2.38 minimum requis. Vérifiez que git.exe est à jour. »
2. **Suppressions propagées par défaut**, mais avec confirmation explicite
   (`Appliquer les 14 suppressions ? [o/N]`). Réponse non → fichiers conservés
   (logique « no-delete » actuelle : `checkout HEAD -- <fichier>` pendant la fusion).
   Cas concret : archive où manque `templates/pdf/` → sans confirmation, la prod
   perdrait ces fichiers.
3. **`diff` = `merge --dry-run`**. Ne jamais pousser sur `main` du relais pour retirer
   ensuite (ce serait réécrire l'ancêtre de la prod). Procédure :
   - commit de livraison poussé sur une référence temporaire `refs/mergit/apercu` ;
   - la prod la récupère et simule avec `git merge-tree --write-tree` (résultat + conflits
     sans toucher aux fichiers) ;
   - les modifications de prod non commitées sont incluses via un commit temporaire
     (index jetable `GIT_INDEX_FILE` + `write-tree` + `commit-tree`, HEAD non déplacé) ;
   - la référence temporaire est supprimée en fin de dry-run.
4. **Garde-fou multi-poste** (problème existant, aggravé par la commande unique) :
   aujourd'hui `push` fait un `reset --soft` sur le sommet du relais, donc le push est
   toujours un fast-forward. Cas concret : Clément livre une v2 (ajoute `Export.php`,
   modifie `ContactController.php`) ; un autre poste packe depuis une branche sans la v2
   → son commit annule silencieusement la modification du contrôleur, et la prod se
   retrouve à moitié dans chaque version.
   Solution : chaque commit de livraison porte le trailer `Source-HEAD: <sha du HEAD de B>`.
   Au merge suivant, vérifier `git merge-base --is-ancestor <Source-HEAD précédent> HEAD`
   dans B ; sinon arrêt : « l'archive ne contient pas la livraison du JJ/MM — récupérez-la
   en dév puis refaites un pack ». Si B n'a pas de `.git` : avertissement, vérification
   impossible. Dernière livraison sans trailer (envoyée avant la v1) : rien à comparer.
   **Sans échappatoire** (pas de `--force`) : pour revenir en arrière, rollback en prod ou
   revert en dév (le revert garde l'historique et passe le garde-fou).
5. **Rollback** = `reset --hard` vers le premier parent de la dernière fusion, avec tag
   `avant-rollback-<horodatage>` posé avant (comportement actuel, à conserver).
   - **Pas de checkout** de commit (HEAD détaché : un « Delta prod » fait ensuite serait
     perdu au retour).
   - **Pas de `git revert`** (une fusion annulée par revert reste « déjà fusionnée » : le
     merge suivant ne réappliquerait pas son contenu).
   - `--annuler` : `reset --hard` sur le dernier tag `avant-rollback-*`.
   - Restaure aussi les dépendances (voir point 7). Si la version de dépendances voulue a
     été supprimée à la main : ne pas planter, l'annoncer et **laisser le choix** :
     annuler le rollback, ou ramener le code en gardant le vendor actuel. En `-n` → annuler.
6. **Audit** : ne plus se fier uniquement aux marqueurs `<<<<<<<`. Aujourd'hui, un
   conflit « supprimé en dév / modifié en prod » (aucun marqueur) compte pour 0, puis
   `add -A` garde le fichier sans rien dire ; idem pour les binaires. Lister à part :
   conflits à marqueurs (chemin absolu `:ligne` du premier marqueur, cliquable via
   `<href=file:///…>`), suppressions en conflit (choix garder / supprimer), binaires.
   Quand tout est résolu → commit normé.
7. **Dépendances** :
   - détection automatique dans B : on ne pose la question que pour les dossiers présents
     (pas de variable `MERGIT_DEPS`) :
     | Dossier | Versionné d'après |
     |---|---|
     | `vendor/` | hash de `composer.lock` |
     | `node_modules/` | hash de `package-lock.json` |
     | `assets/vendor/` (AssetMapper / importmap) | hash de `importmap.php` |
     Le nommage par hash du lock évite les doublons (3 livraisons, lock modifié une seule
     fois → 2 archives). Au rollback : lire le lock du commit visé (`git show <sha>:composer.lock`),
     calculer le hash, retrouver l'archive.
   - stockage en **zip** dans `.mergit/deps/` à la racine de la prod
     (ex. `vendor-3f9a2c1.zip`, `assets-vendor-<hash>.zip`). Suppression manuelle
     volontaire possible (la version est alors perdue pour le rollback).
   - `.mergit/` ajouté à `.git/info/exclude` de la prod (sinon le commit « Delta prod »
     embarquerait des centaines de Mo).
   - une question o/N par dossier, avec indication (« composer.lock modifié → copie
     recommandée ») ; copie dans un dossier temporaire puis mise en place par renommage.
   - ensuite : `Recompiler les assets dans public/ (asset-map:compile) ? [o/N]`
     (recommandé si `importmap.php` ou `assets/` ont changé), puis
     `Vider le cache (cache:clear) ? [o/N]` — accord donné pour les deux.
     Exécutés avec le `bin/console` de la prod (cwd = prod). Ordre inversé depuis : décision 28.
8. **Commit normé** : `Déploiement 2026-11-30 16:20 — <message -m>` avec trailers
   `Source-HEAD: <sha>` et `Livraison: <sha du commit relais>`. `log` s'appuie dessus.
9. **Mode non interactif (`-n`)** : toutes les réponses valent « non » → rien n'est
   appliqué sans confirmation humaine.
10. **Prod absente** (décision du 08/12) : la fusion crée le dossier après « Lancer la fusion
    dans <chemin> ? [o/N] ». Le rapport (dry-run compris) annonce toujours la nature de la prod :
    *nouvelle* (dossier inexistant, ou vide) ou *en service* (nombre de fichiers, dernier commit,
    ou « sans historique git »). Cas concret : faute de frappe dans `MERGIT_TARGET_DIR` → le
    rapport dit « nouvelle prod — le dossier n'existe pas », avant toute question.
11. **Audit, conflits sans marqueur** (décision du 08/12) : une question par fichier —
    supprimé en dév : garder la version prod / le supprimer / plus tard ; supprimé en prod :
    le laisser supprimé / reprendre la version dév / plus tard ; binaire : version prod /
    version dév / plus tard. « plus tard » par défaut et en `-n`.
12. **Commit de déploiement** : seuls les fichiers de la fusion sont indexés (pas de `add -A`).
    Cas concret : un agent dépose un PDF pendant l'arbitrage ; avec `add -A`, il entrerait
    dans le commit de déploiement et un rollback (retour au premier parent) l'effacerait du
    disque. Laissé de côté, il part au prochain Delta prod.
13. **`merge --abort`** demande confirmation `[o/N]` : les arbitrages déjà faits seraient perdus.
14. **Version d'une dépendance** (08/12) : les 12 premiers caractères de l'empreinte git du
    fichier de lock dans le code (`git rev-parse <commit>:composer.lock` ; dans B,
    `git hash-object`) : identique sur le poste et le serveur, quelles que soient les fins
    de ligne. Registre `.mergit/deps/installed.json` = version réellement en place ; la copie
    n'est proposée que si elle diffère de celle qu'attend le code.
15. **Premier déploiement en v1** (08/12) : un dossier inconnu du registre (copié par l'ancien
    `mergit:deps`) est archivé sous la version d'avant le déploiement avant d'être remplacé,
    pour que le premier rollback le retrouve.
16. **`bin/console` de la prod** (08/12) : lancé avec le PHP de mergit, cwd = prod, sans les
    variables de `SYMFONY_DOTENV_VARS` ni `APP_ENV` / `APP_DEBUG`. Cas concret : `APP_ENV=dev`
    dans le `.env.local` de B → sans nettoyage, `cache:clear` viderait le cache de dev de la prod.
17. **Rollback** (08/12) : le Delta prod d'avant rollback ne prend que les fichiers suivis
    (`add --update`). Cas concret : un PDF déposé par un agent, commité puis `reset --hard`,
    disparaîtrait du disque ; non suivi, il n'est pas touché. Un dossier de dépendances n'est
    restauré que s'il doit changer : lock identique dans le code quitté et le code visé + version
    en place inconnue (vendor/ d'avant la v1) → rien à faire, aucune alerte.
18. **Configuration** (08/12) : les chemins propres au serveur restent dans le `.env.local` de B,
    renommés `MERGIT_RELAY_DIR` / `MERGIT_TARGET_DIR` (pas de reprise des anciens noms
    `HOST_*`). Les réglages du projet vont dans `config/packages/prod_mergit.yaml`, versionné et
    facultatif. Cas concret écarté : des chemins dans un YAML versionné seraient faux sur l'un
    de deux serveurs (recette, prod), et déplacer le relais demanderait une livraison.
19. **`mergit:pack`** (08/12) : priorité défaut < YAML < option ; `--max-size` remplace
    `pack.max_size` (`0` = pas de limite), `--exclude` s'ajoute à `pack.exclude`, `--no-config`
    ignore tout le YAML. Taille mesurée sur le zip écrit ; au-delà : zip supprimé, échec, liste
    des 5 dossiers les plus lourds compressés. Exclusions refusées : `.git`, `vendor`,
    `node_modules`, `assets/vendor` (et ce qui les recouvre), et tout chemin contenant des
    fichiers versionnés (absents de l'archive, ils seraient proposés à la suppression en prod).
20. **`dependencies.keep`** (08/12) : N versions les plus récentes gardées par dossier après
    chaque mise en place ; jamais la version en place ni celle qu'elle remplace. Absent : tout
    garder (suppression manuelle possible, comme avant).
21. **`post_deploy`** (08/12) : commandes du `bin/console` de la prod proposées en [o/N] après
    assets et cache, dans `merge` et `audit`, jamais au rollback (il ne ramène pas la base).
    Un échec arrête les suivantes.
22. **Audit depuis la prod** (08/12) : quand la fusion s'arrête sur des conflits, `merge` archive
    déjà dans `.mergit/deps` de la prod les dépendances de la livraison (sans rien remplacer) ;
    l'audit les y trouve d'où qu'il soit lancé. `vendor/` est mis en place en dernier (ordre des
    cas de `Dependency`). Si un marqueur empêche `bin/console` de démarrer en prod, l'audit se
    lance depuis B (dit par `merge` et le README).
23. **Projet sans git et `.gitignore`** (08/12) : le projet n'a pas à être un dépôt (`merge` crée
    celui de B). L'enum `Dependency` est la seule liste des dépendances : archivage, chemins que
    `pack` refuse d'exclure (`MergitSettings::protectedPaths()`) et contrôle du `.gitignore` en
    découlent. Chaque dépendance utilisée (dossier ou lock présent) doit être ignorée, sinon arrêt
    de `pack`, `merge` et `check` (`IgnoreChecker`, dépôt git temporaire hors du projet). `var/` et
    `.env.local` ne sont pas vérifiés : choix du projet. Une exclusion de `pack` doit être ignorée
    par le `.gitignore` (remplace la recherche de fichiers versionnés). Garde-fou : « projet livré
    sans historique git » au lieu de « d'avant la v1 ».
24. **Prod marquée** (08/12) : cas concret — `mergit:check` dans un projet de dév sans
    configuration répondait « prod en service sans historique, rien ne bloque ». Install, Baseline
    et fusion posent `git config --local mergit.prod true`. Sans `MERGIT_TARGET_DIR`, `check`,
    `audit`, `log`, `rollback` et `merge --abort` ne travaillent sur le dossier courant que s'il
    est marqué ; sinon arrêt (`NOT_A_PROD`). `check` hors prod = « projet à livrer » : `.gitignore`,
    exclusions de `pack`, relais, et `MERGIT_TARGET_DIR` absente en bloquant.
25. **`mergit:init`** (08/12) : même commande sur le poste et dans B, refusée en prod et en `-n`.
    Chemins (vides = non écrits) dans `.env.local`, modifié ligne à ligne (créé s'il manque,
    valeurs entre apostrophes avec des `/`) ; réglages dans le YAML, réécrit en entier après
    avertissement ; valeurs en place proposées par défaut (Entrée garde, `-` vide) ; listes
    séparées par `|` et aide de chaque question sur `?` (15/12). YAML généré sans `symfony/yaml`. `.env.local` n'est **pas** à
    exclure de l'archive (tout part dans le zip, le `.gitignore` décide de ce qui est livré).
    `dependencies.keep` devient un nœud scalaire validé (`~` accepté).
26. **Journal** (15/12) : un fichier par lancement dans `var/log/mergit/`, avec un code court dans son
    nom, annoncé en fin de commande. Cas concret : « nothing to commit » pendant une fusion, dont la
    cause avait disparu au moment de relancer. Écrit par `GitRunner`, `ProdConsole` et `MergitStyle`,
    pas par les commandes ; branché par `AbstractGitCommand::useJournal()` (`#[Required]`) ;
    `$this->log()` pour un détail interne.
27. **Résistance à la casse** (15/12) : suppressions et dégâts faits hors de mergit, rejoués par
    `BrokenEnvironmentTest`. `ProdHistory` note la dernière livraison dans `.mergit/livraison` et en
    garde une copie (`livraison.bundle`) : `.git` de la prod et relais se reconstruisent l'un l'autre.
    Fichiers effacés en prod listés, remise en place proposée. Dépôt abîmé : arrêt, avec la marche à
    suivre. Git ne remonte jamais au-dessus du dossier demandé (`GIT_CEILING_DIRECTORIES`).
    Le garde-fou `Source-HEAD` (décision « sans échappatoire ») pose désormais la question quand
    l'archive ne connaît pas du tout le commit ; il bloque toujours quand elle le connaît.
28. **Fin de déploiement** (16/12) : `[OK]` veut dire que toutes les étapes acceptées ont réussi. Il
    vient en dernier, posé par `AbstractGitCommand::conclude()` pour `merge`, `audit` et `rollback`.
    Sinon `[ERROR]` et code retour 1 ; la cause tient en une ou deux lignes (`ProdConsole::cause()`),
    le détail est dans le journal. Refuser une étape est un choix, pas un échec. `vendor/` absent ou
    vide à la fin est une erreur ; présent mais pas à jour, c'est le choix de celui qui déploie.
    `cache:clear` passe avant `asset-map:compile`, et les dossiers de `var/cache` sont d'abord
    supprimés (`ProdConsole::dropCache()`). Cas concret : en `APP_ENV=prod`, un rollback retire
    Monolog ; `cache:clear` démarrait sur le cache de la version annulée, échouait, et le site restait
    en erreur 500. Une commande lancée depuis la prod garde le conteneur compilé dont elle se sert :
    Symfony y charge encore un service à la toute fin (erreur fatale sous Windows sans cela).
29. **Rollback : les dépendances avant le code** (17/12). Cas concret : IIS garde un fichier de `vendor/`
    ouvert, et Windows refuse alors de déplacer le dossier. Le code étant déjà revenu en arrière, la
    commande relancée comme demandé annulait un déploiement de plus. Désormais elle s'arrête avant de
    toucher au code. Le message nomme la commande à relancer ; après un audit, c'est `mergit:merge`,
    seule à proposer de nouveau la copie (`DependencyStore::install(…, $retry)`).
30. **Dossier d'un autre compte** (17/12) : git refuse un dépôt créé par un autre compte Windows
    (« detected dubious ownership »). `GitRunner::run()` reconnaît ce refus, nomme les deux comptes quand
    git les donne (2.44), demande l'accord, puis le note avec `git config --global --add safe.directory`.
    La question est branchée par `AbstractGitCommand::useGit()` ; `check` ne la pose pas, il n'écrit rien.
    `git init` et `git clone` acceptent un tel dossier sans rien dire, et le refus viendrait trop tard :
    un dossier sans dépôt est d'abord essayé avec un dépôt vide, aussitôt retiré (`tryFolder()`).
    En test, `GitWorkspaceTestCase::workFromAnotherAccount()` simule l'autre compte et remplace la
    configuration git du poste, qui n'est jamais modifiée.
31. **Le `.gitignore` de la prod fait foi** (17/12). Cas concret : en dév, la ligne `/.env.local` disparaît ;
    le `.env.local` du poste remplaçait celui du serveur, sans retour possible. `ProdIgnore::review()` cherche
    les fichiers de la livraison que la prod ignore, qu'elle a sur le disque et n'a encore reçus d'aucune
    livraison ; question seulement s'il y en a, sinon les lignes absentes sont affichées. « Non » (et `-n`) :
    ils sont retirés de l'arbre livré (`SnapshotWriter::compose()`), donc jamais sur le relais ni dans git, et
    les lignes sont notées dans `.mergit/gitignore`, qui survit à la suppression du `.git`. Aucun cas
    particulier par nom de fichier ; un fichier que la dév ignore aussi (ajouté de force à git) est livré.
32. **Rollback : seul le code revient** (17/12 ; complète 5 et 17). Cas concret : `files/contrat.pdf`, déposé dans
    un dossier non ignoré, est commité par le « Delta prod » suivant ; deux rollbacks l'effaçaient. Un fichier
    changé depuis la fusion annulée et qui n'est dans aucune livraison garde son état actuel
    (`ProdRollback::serverFiles()`) ; de même un fichier que l'état visé ignore, ou recréé à la main. L'état
    visé est composé avec eux (`compose()`), posé par `read-tree --reset -u`, puis la branche y revient : ces
    fichiers ne quittent pas le disque. Pas d'après le `.gitignore` : il change d'une version à l'autre, la
    liste des livraisons non. Un fichier livré puis modifié sur le serveur suit le code (le tag le garde).
33. **Paquets en dépôt `path`** (17/12) : Composer les relie par une jonction sous Windows, que PHP voit « ni
    dossier ni fichier » ; le paquet manquait dans l'archive, sans un mot. `pack` et l'archivage de `vendor/`
    suivent le lien (`PathPackages`), sans `.git`, `vendor/` ni `node_modules/`. `pack` ne s'arrête pas, mais
    signale un paquet changé depuis son installation : Composer note son dernier commit, sans `composer update`
    la prod croit son `vendor/` à jour.
34. **Marqueurs oubliés** (17/12) : seul `<<<<<<<` était cherché, un `>>>>>>>` oublié partait en prod ; à l'inverse,
    un fichier qui en cite un bloquait l'audit pour toujours. `ConflictInspector` compare chaque ligne en forme
    de marqueur aux versions d'origine du fichier : ne comptent que celles en trop.
35. **`pack` remplace les archives précédentes** (17/12), toutes celles du dossier de destination : annoncées, puis
    supprimées une fois la nouvelle complète et acceptée (écrite sous un nom provisoire, `.partiel`). Où qu'elles
    soient dans le projet, elles n'entrent pas dans la nouvelle.
36. **Versions couvertes** (17/12) : PHP 8.2 et plus, Symfony 7.4, git 2.38 à 2.x, en badges dans le README. Pas
    de prise en charge de git 3 avant sa sortie ; `init`, `check` et `merge` s'arrêtent alors en nommant les versions
    couvertes, au lieu de croire le relais abîmé.
37. **Cas rares** (17/12). Fichier renommé sous deux noms en dév et en prod : l'audit ne pouvait plus se terminer ; il
    fait choisir un nom, puis le fichier redevient un conflit ordinaire (`ProdMerger::settleRename()`). Relais,
    prod et dossier décompressé placés l'un dans l'autre : refusés par `init`, `check` et `merge`
    (`MergitContext::overlap()`).
38. **Garde-fou : une question, plus de blocage** (21/12 ; revient sur 4 et 27). Cas concret (bac à sable) : une
    pull request livrée depuis sa branche, puis fusionnée en « Squash and merge » : main contient le code livré
    sous un autre commit, et la livraison suivante était bloquée sans issue (de même après un amend). Quand l'archive
    connaît le commit `Source-HEAD` sans le contenir, `checkSource()` rend `SourceCheck::Diverged` ; `merge` pose la
    même question que pour `Unknown` (« Livrer quand même ? », non par défaut et en `-n`, pas en `--dry-run`),
    `check` en fait un point d'attention. Pas de comparaison du contenu avec la dernière livraison : ce qui se passe
    dans le git de dév (squash, amend, ancienne version recommitée) relève de l'équipe.
39. **Dépendances conformes à leur fichier de lock** (21/12). Cas concret (bac à sable) : `composer.lock` récupéré,
    `composer install` oublié ; le `vendor/` sans le nouveau paquet était archivé sous la version du nouveau lock,
    et la livraison suivante, correcte, le disait « à jour ». `InstalledPackages` compare chaque fichier de lock au
    relevé de l'outil (`Dependency::installedFile()`) : absent, autre version, autre commit d'une même branche (sauf
    paquet `path`), installé en trop (Composer seulement). Paquets de dév selon le `dev` du relevé ; npm : facultatifs
    et de dév peuvent manquer ; importmap : entrées avec version seulement. Sans lock ou sans relevé : « non
    vérifiable », rien n'est affirmé. Écart : refus de `pack`, arrêt de `merge` avant toute écriture (`--dry-run`
    compris), point bloquant de `check`, avec la commande à lancer (`Dependency::installCommand()`).
40. **`pack` signale le travail pas encore partagé** (21/12). Cas concret (bac à sable) : une correction livrée sans
    commit ; la livraison suivante d'un collègue la retirait, et rien ne l'annonçait s'il avait touché le même
    fichier. En fin d'archive, avertissement sans arrêt (`UnsharedWork`) : changements non commités
    (`status --porcelain -z`, archives de `pack` exclues) et commits pas encore poussés (`@{upstream}`, d'après le
    dernier fetch). Commiter et pousser avant de livrer reste une règle d'équipe : la commande la rappelle.
41. **`.gitattributes` proposé par `pack`** (21/12). Cas concret (bac à sable) : un poste en `core.autocrlf=false`
    commite un fichier en CRLF ; il paraît modifié en entier, et la fusion en prod le met tout en conflit. Si aucune
    ligne `*` ne règle `text`, `eol` ou `binary`, `pack` propose la règle de prod-mergit (`LineEndings::RULES`), en
    `[O/n]`, en tête d'un fichier existant ; après « oui », pas d'archive : `git add --renormalize .`, commit et
    push, puis pack. En `-n` ou `-q`, signalé seulement ; la proposition revient à chaque pack. Sur le poste et pas
    sur le serveur : la règle doit être dans le dépôt, et une livraison faite d'un poste qui ne l'a pas proposerait
    de la supprimer.
42. **Laissé aux équipes** (21/12) : marqueurs de conflit oubliés dans un fichier livré sans conflit en prod (pas de
    recherche : au dév de relire avant de livrer) ; livraison sans `.git` (la suivante n'est pas vérifiée : dit dans le
    README) ; livraisons simultanées (rien n'est appliqué en double ; README corrigé : les deux peuvent s'arrêter) ;
    audit lancé depuis la prod et `ParseError` (README : en `APP_ENV=dev`, une classe de `src/` suffit).

## Déroulé cible de `mergit:merge` (lancé depuis B)

1. Contrôles : version de git, variables, B différent de la prod, aucune fusion en cours
   en prod (sinon renvoyer vers `audit` ou `merge --abort`).
2. Préparation de B : `.git` (init sur `main` si absent), remote vers le relais, création
   du relais bare si absent (HEAD du bare sur `main`).
3. Garde-fou `Source-HEAD`, puis fichiers que le `.gitignore` de la prod protège (point 31).
4. Commit de livraison **construit à côté de B** (décision du 30/11, remplace le
   `reset --soft`) : index jetable copié de celui de B + `add -A` (`.gitignore` respecté,
   fichiers suivis de force conservés) + `write-tree` + `commit-tree` ancré sur le sommet
   du relais. HEAD et index de B ne bougent pas : un `--dry-run` puis un `merge` voient la
   même archive (sinon le second consignerait un faux `Source-HEAD`). Dossier identique à la
   dernière livraison → pas de nouveau commit, on relivre celle-ci. Poussé sur
   `refs/mergit/apercu`.
5. Prod : si absente (dossier créé après confirmation) ou vide → clone ; si fichiers sans `.git` → au `--dry-run`, `git init`
   relié au relais puis comparaison à blanc, **sans commit** (décision du 30/11) ; à la
   fusion, commit « Baseline prod » (ancien `mergit:baseline`) ; remote ; récupération de
   la référence temporaire (arrêt si elle a été remplacée entre-temps par un autre envoi).
6. Rapport : ajouts / modifications / suppressions / renommages + conflits prévus.
   `--dry-run` → suppression de la référence temporaire, arrêt.
7. `Lancer la fusion ? [o/N]` puis `Appliquer les N suppressions ? [o/N]`.
8. Promotion de la référence sur `main` du relais ; commit « Delta prod » si besoin ;
   `merge --no-commit --no-ff` (`--allow-unrelated-histories` si pas d'ancêtre commun) ;
   restauration des suppressions refusées ; conflits → liste + renvoi vers `audit` ;
   sinon commit normé.
9. Dépendances, puis cache:clear, puis asset-map:compile (questions du point 7, ordre du point 28).

Rappel à afficher : les marqueurs n'apparaissent que là où dév **et** prod ont modifié la
même zone ; un fichier modifié seulement en dév est appliqué directement. La relecture
complète se fait avec `--dry-run`, avant la fusion.

## Découpage en services

| Service | Rôle |
|---|---|
| `GitRunner` | exécution git (sans timeout), verbosité, contrôle de version, 2.38 à 2.x (extrait de `AbstractGitCommand`) |
| `MergitContext` | chemin du relais, prod ciblée (`MERGIT_TARGET_DIR` ou dossier courant), nom du remote |
| `SnapshotWriter` | photographie d'un dossier en commit (index jetable, `write-tree`, `commit-tree`), sans toucher à HEAD ni à l'index |
| `DeliveryBuilder` | côté B : dépôt, relais, garde-fou `Source-HEAD`, commit de livraison, envoi sur `refs/mergit/apercu`, promotion sur `main` (lot 3) |
| `MergeSimulator` | `merge-tree` + commit temporaire des modifs prod non commitées |
| `ConflictInspector` | marqueurs (`chemin:ligne`), suppressions en conflit, binaires, renommages divergents ; utilisé par `merge` et `audit` |
| `ProdIgnore` | fichiers que la prod protège, lignes qu'elle garde après un « non » (point 31) |
| `PathPackages` | paquets Composer installés depuis un dossier du poste (point 33) |
| `InstalledPackages` | dossiers de dépendances face à leur fichier de lock (point 39) |
| `UnsharedWork` | changements non commités, commits pas encore poussés (point 40) |
| `LineEndings` | règle de fin de ligne du `.gitattributes`, proposée par `pack` (point 41) |
| `DependencyStore` | détection, hash, archive zip, restauration, mise en place par renommage, version manquante |

## Lots

- [x] **Lot 1 — Fondations** : installer PHPStan + `phpstan.neon` niveau max ;
      `GitRunner`, `MergitContext`, `ConflictInspector` + tests.
      Acquis pour la suite :
      - services dans `src/Service/`, modèles dans `src/Model/`, exception `GitUnavailableException` ;
      - chaque commande commence par `$this->useGit($git, $output)` (`$git->useOutput($output)` dans
        `pack` et `check`, point 30) puis `$git->ensureSupported()`
        (attraper `GitUnavailableException` → afficher le message, `FAILURE`) ;
      - `MergitContext::targetIsProject()` sert au contrôle « B différent de la prod » ; sans
        `MERGIT_TARGET_DIR`, la cible est `%kernel.project_dir%` ;
      - `ConflictInspector::inspect()` renvoie un `ConflictReport` : `markers` (`location()` =
        `chemin:ligne`), `deletions` (`deletedIn` : `ConflictSide::Dev|Prod`), `binaries`,
        `resolved` (marqueurs retirés, pas encore indexés), `isSettled()`.
- [x] **Lot 2 — Simulation** : `DeliveryBuilder` (dont `Source-HEAD`) et `MergeSimulator`
      → première commande `merge --dry-run` utilisable.
      Acquis pour la suite :
      - `GitRunner` : `mustRun()` (lève `DeploymentException`, sortie d'erreur de git incluse),
        `initRepository()` (toujours sur `main`), `setRemote()` (crée ou réaligne),
        `identity()` (repli `prod-mergit <mergit@localhost>` quand git ne connaît personne) ;
      - `SnapshotWriter::tree()` / `commit()` (trailers en tableau) ;
      - `DeliveryBuilder` : `prepareSource()`, `prepareRelay()` (refuse un chemin non vide qui
        n'est pas un relais bare), `fetchRelayTip()`, `checkSource()` → `SourceCheck`
        (`Verified`, `FirstDelivery`, `NoTrailer`, `NoHistory`) ou `DeploymentException`,
        `build()` → `Delivery` (`isNew()` faux si rien n'a changé), `publishPreview()`,
        `dropPreview()` ; constantes `PREVIEW_REF`, `SOURCE_TRAILER` ;
      - `MergeSimulator` : `mergeInProgress()`, `simulate()` → `Simulation` (`prodState` :
        `Missing` / `WithoutHistory` / `Versioned`, `added`, `modified`, `deleted`, `renamed`,
        `conflicts`, `unrelated`, `localChanges`, `repositoryCreated`, `isNoop()`) ;
      - `ConflictInspector::predict()` lit la sortie de `merge-tree --write-tree -z` ;
      - `GitMergeCommand` étend `AbstractGitCommand` et s'appuie sur `step()` (titre, spinner,
        « échec » si exception) ; sans `--dry-run` → `FAILURE` avec renvoi vers `--dry-run` ;
      - dans les tests, la promotion sur `main` est simulée par un `push <sha>:refs/heads/main`
        (`deliverAndPromote()`, `promoteAndCloneProd()`).
- [x] **Lot 3 — Fusion** : `merge` complet (confirmations, Delta prod, suppressions,
      conflits, commit normé, `--abort`) + nouvel `audit`.
      Acquis pour la suite :
      - `ProdMerger` (côté prod) : `mergeInProgress()` (déplacé depuis `MergeSimulator`),
        `install()` (crée le dossier au besoin, clone `--origin <remote> --branch main`),
        `recordBaseline()`, `recordLocalChanges()` (Delta prod, null si rien), `merge()`
        (fetch de `main`, `merge --no-commit --no-ff`, message normé déposé dans `MERGE_MSG`),
        `keepDeletedFiles()` (suppressions refusées, renommages exclus), `settle()` (avec
        `Resolution` : `KeepProd`, `TakeDev`, `Later`), `finalize()` (indexation ciblée puis
        `commit --no-edit --cleanup=strip`), `abort()` ; `deploymentMessage()` statique ;
        chemins toujours en `--literal-pathspecs`, listes longues via `--pathspec-from-file` ;
      - `DeliveryBuilder::promote()` : rien à faire si la livraison n'est pas nouvelle ; refus
        du relais → `DeploymentException` « relancez » ;
      - `ProdState` : `Absent`, `Empty` (nouvelles prods, `isNew()`), `WithoutHistory`,
        `Versioned` ; `Simulation::$prodFiles` et `$prodHead` décrivent la prod ;
      - `AbstractGitCommand::confirm()` (`[o/N]`, « o » ou « y », non en `-n`),
        `conflictLines()` et `fileLink()` (`chemin absolu:ligne` cliquable) ;
      - une nouvelle prod installée par clone n'a pas de commit « Déploiement » : son HEAD est
        le commit de livraison (trailer `Source-HEAD` compris) ;
      - les scénarios de l'ancien `DeploymentFlowTest` sont dans `GitMergeCommandTest` ;
        `GitWorkspaceTestCase::conflictingMerge()` monte une fusion en conflit.
- [x] **Lot 4 — Dépendances et rollback** : `DependencyStore`, étape dépendances,
      asset-map:compile, cache:clear ; `rollback` + `--annuler` + choix si version manquante.
      Acquis pour la suite :
      - `Dependency` (enum : `Vendor`, `NodeModules`, `AssetsVendor` ; `lockFile()`,
        `archiveName()`), `DependencyPlan` (`wanted`, `installed`, `presentInProd`, `source`,
        `archived`, `previous` ; `isUpToDate()`, `isAvailable()`) ;
      - `DependencyStore` : `plan($prod, $commit, $source, $before)`, `install()` (zip créé
        depuis B si besoin, extraction dans `.mergit/tmp`, mise en place par renommage, registre,
        `/.mergit/` ajouté à `.git/info/exclude`), `archive()` ;
      - `ProdConsole` : `isAvailable()` (bin/console + vendor/autoload.php), `usesAssetMapper()`
        (importmap.php), `run()` ;
      - `ProdRollback` : `lastMerge()` (`rev-list --first-parent --merges`), `lastRollbackTag()`,
        `resetTo()` ; tags `avant-rollback-AAAAMMJJ-HHMMSS` et `avant-annulation-…` ;
      - `AbstractGitCommand::offerDependencies()` et `offerAssetsAndCache()`, branchés dans
        `merge` (fusion, clone, prod déjà à jour : rattrapage des seules dépendances) et `audit` ;
        `ProdMerger::recordLocalChanges($prod, untracked: false)` pour le rollback ;
      - sans B (commande lancée depuis la prod), les dépendances ne viennent que des archives.
      Limite connue : lancé depuis la prod elle-même, un rollback qui remplace `vendor/` le fait
      sous le processus en cours (les classes déjà chargées restent celles d'avant) ; préférer le
      lancer depuis un dossier décompressé quand composer.lock change.
- [x] **Lot 5 — Finition** : `check` et `log` adaptés ; suppression des 7 anciennes
      commandes et de leurs tests ; mise à jour de `config/services.php`,
      `ProdMergitBundle`, `composer.json` (description) ; README réécrit ; suppression de
      `phpstan-baseline.neon` et de son `includes` (elle doit être vide) ; tag `v1.0.0`
      (à poser par la développeuse après les commits).
      Fait :
      - `check` : lecture seule depuis B ou la prod ; bloquant = relais invalide, archive
        périmée (garde-fou lu directement dans le relais : `checkSource(…, $relayDir)`),
        fusion en attente, extension zip absente ; le reste en points d'attention ;
      - `log` : ligne principale classée (Déploiement, Delta prod, Baseline, Livraison,
        Commit) avec la colonne « Source (dév) », puis les tags de rollback ;
      - `AbstractGitCommand` ramenée à l'affichage, aux questions et à la fin de déploiement ;
        `ProdConsole::assetsChanged()` remplace l'ancien appel git direct ;
      - `pack` : étapes suivantes du nouveau flux ;
      - incohérences relevées en cours de refonte (README, docblocks, `GitPushCommand`) :
        toutes résolues par la suppression des anciennes commandes et la réécriture du README.
- [x] **Lot 6 — Configuration et audit depuis la prod** (décisions 18 à 23).
      Fait :
      - `MergitSettings` (service, valeurs du YAML ; `parseSize()`, `exclusion()`,
        `PROTECTED_PATHS`), arbre `prod_mergit` dans `ProdMergitBundle::configure()`, service
        déclaré dans `loadExtension()` ;
      - `pack` : options `--max-size`, `--exclude`, `--no-config`, contrôle des fichiers
        versionnés (`git ls-files`), taille après écriture, dossiers les plus lourds ;
      - `DependencyStore` : `stage()` (archives préparées au conflit), `plan()` examine aussi un
        dossier dont la version attendue est archivée, `install()` renvoie les archives
        supprimées par `keep` et rafraîchit la date de l'archive mise en place ;
      - `offerAssetsAndCache(…, $postDeploy)` ; arguments d'une commande séparés par des espaces ;
      - README : configuration en deux parties, options de pack, keep, post_deploy, audit depuis
        la prod, rollback et base de données ; section 0.x retirée.
- [x] **Lot 7 — Retours du bac à sable multi-postes** (21/12, décisions 38 à 42).
      Fait :
      - `SourceCheck::Diverged`, `DeliveryBuilder::sourceHead()` ; question dans `merge`, point d'attention
        dans `check` ;
      - `InstalledPackages` (`review()`, `faulty()`, `summary()`, `explain()`, `commands()`), branché dans
        `pack` (étape « Dépendances installées »), `merge` (contrôles) et `check` (« Projet ») ;
        `Dependency::installedFile()`, `installCommand()` ;
      - `UnsharedWork` et `LineEndings` dans `pack` ; `MergitStyle::numbered(…, $from)` ;
      - README : pack (dépendances installées, fins de ligne, travail pas encore partagé), check, merge,
        audit (`ParseError`), « À plusieurs sur le même relais » réécrit.

## Après la v1.0.0 (idées, rien de décidé)

- La suite de tests dure une vingtaine de minutes sous Windows : regrouper certains scénarios
  d'intégration, ou séparer une suite rapide (`--group`) pour itérer.
- Commande lancée depuis la prod qui remplace `vendor/` (audit, rollback) : atténué au lot 6
  (la suite en processus séparés ; vendor/ en dernier, sauf au rollback, point 29) ; reste
  possible une erreur PHP à la fermeture si une classe est chargée depuis le nouveau vendor/.
- `post_deploy` : arguments séparés par des espaces, sans guillemets ; une forme liste
  (`[doctrine:migrations:migrate, --allow-no-migration]`) si un argument en contient.
