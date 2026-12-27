# oihana/php-medias — Une médiathèque pour les API PHP

![Langue](https://img.shields.io/badge/langue-Français-blue)

`oihana/php-medias` donne à une API une médiathèque complète : elle reçoit des fichiers, les contrôle, les range, en fait des copies réduites, les partage, et les relie aux fiches de l'application. Les fiches sont tenues dans [ArangoDB](https://arangodb.com/), les fichiers sur le disque.

## À quoi elle répond

| Question | Page |
|---|---|
| Comment recevoir une première image ? | [Démarrage](getting-started.md) |
| Quels fichiers accepter, et sous quelles limites ? | [Catalogues](catalogues.md) |
| Où sont rangés les fichiers ? Que se passe-t-il quand le disque se remplit ? | [Stockages](storages.md) |
| Comment ranger, déplacer, jeter ? | [Dossiers et corbeille](folders.md) |
| Comment donner un dossier à un collègue ? | [Partages](shares.md) |
| Et à quelqu'un sans compte ? | [Liens](links.md) |
| Comment donner un logo à un magasin ? | [Propriétés](properties.md) |
| Qui a le droit de faire quoi ? | [Sécurité et droits](security.md) |
| Que lancer sur le serveur ? | [Commandes](commands.md) |
| Comment lancer les essais ? | [Essais](testing.md) |

## Quatre idées pour s'y retrouver

- **Un catalogue porte les règles.** Un média appartient à un seul catalogue, qui dit ce qu'il accepte et qui le lit.
- **Tout est fermé par défaut.** Lire, envoyer, publier, partager vers l'extérieur : chaque chose s'ouvre par une décision.
- **Un refus dit pourquoi.** Chaque réponse d'erreur de la médiathèque peut porter un mot stable, `reason`, que l'application traduit pour la personne.
- **Une règle qui change ne casse pas l'existant.** Elle s'applique aux gestes suivants.

## Ce que l'application apporte

La bibliothèque ne sait ni envoyer un courriel, ni lancer une tâche après la réponse, ni reconnaître un service qui appelle. Elle le demande par trois interfaces, toutes facultatives, de `oihana\medias\interfaces` :

| Interface | Ce qu'elle fait |
|---|---|
| `MediaMailer` | Envoyer un courriel à partir d'un modèle |
| `MediaDeferrer` | Lancer une tâche une fois la réponse partie |
| `MediaCaller` | Dire quel service appelle, quand ce n'est pas une personne |

## Les adresses de ce wiki

La bibliothèque fournit les contrôleurs, l'application déclare les routes. Les adresses citées dans ces pages, `/medias/42` ou `/medias/folders`, sont celles des exemples du code : une application peut en choisir d'autres.

## Voir aussi

- [README du projet](../../README.md) · [Historique des changements](../../CHANGELOG.md) · [Contribuer](../../CONTRIBUTING.md)
- [Référence des classes](https://bcommebois.github.io/oihana-php-medias), en anglais.
- [English documentation](../en/README.md)
