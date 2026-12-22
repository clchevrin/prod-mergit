# mergit:check

[Documentation](../README.md) › [Commandes](../README.md#les-commandes) › `mergit:check`

Passe en revue la configuration et l'état du déploiement (relais, archive, prod, dépendances), **sans rien
écrire** d'autre que son journal : ni fetch, ni init, ni remote.

**Où la lancer** : dans le dossier décompressé, dans la prod, ou sur le poste de dév.

## Synopsis

```bash
php bin/console mergit:check
```

Pas d'argument ni d'option propre.

## Ce qui est contrôlé

- git (2.38 à 2.x), PHP, extension zip ;
- depuis le dossier décompressé : `MERGIT_RELAY_DIR` renseignée, dossiers séparés, relais valide (ou absent : il
  sera créé), dernière livraison, dépendances ignorées par le `.gitignore` et conformes à leur fichier de lock,
  historique de l'archive (un projet sans git est normal), garde-fou `Source-HEAD` ;
- la production : nouvelle, en service sans historique, ou versionnée (dernier commit), fusion en attente,
  modifications non commitées, remote aligné ;
- les dépendances (à jour, copie à venir, version introuvable), les archives, `bin/console`.

## Points bloquants et points d'attention

La commande sort en échec s'il reste un point **bloquant**, ce qui la rend utilisable dans un script :

- relais invalide, ou placé dans la prod ;
- dépendances qui ne correspondent pas à leur fichier de lock (avec la commande à lancer sur le poste) ;
- fusion qui attend ses arbitrages dans la prod ;
- dossier appartenant à un autre compte Windows : `mergit:check` ne pose pas la question, il le signale
  ([autre compte](../travail-en-equipe.md#un-dossier-créé-par-un-autre-compte-windows)) ;
- extension zip absente…

Les **points d'attention** n'empêchent pas de déployer : archive dont l'historique ne contient pas la dernière
livraison (`mergit:merge` posera la question), modifications faites sur le serveur, `bin/console` ou `vendor/`
absent de la prod…

## Sur le poste de dév

Lancée sur le poste de dév, elle contrôle le projet (`.gitignore`, exclusions de `mergit:pack`, dépendances) et
signale en bloquant les deux chemins du serveur absents : c'est attendu, ils se renseignent dans le dossier
décompressé.

## Voir aussi

- [`mergit:merge`](merge.md), qui refait ses propres contrôles avant d'écrire quoi que ce soit
- [Dépannage](../depannage.md)
