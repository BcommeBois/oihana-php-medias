# Dossiers et corbeille

![Langue](https://img.shields.io/badge/langue-Français-blue)

## Les dossiers

Chaque catalogue a son arbre de dossiers. Un média est dans un dossier, ou à la racine de son catalogue.

```http
POST /medias/folders

{ "catalogue" : "posters" , "name" : "Spring" , "isPartOf" : "100" }
```

`isPartOf` est la clé du dossier parent ; sans elle, le dossier est à la racine. La fiche d'un dossier ou d'un média donne aussi son chemin, `ancestors`, de la racine jusqu'au parent.

Les règles de l'arbre :

| Geste | Réponse |
|---|---|
| Deux dossiers du même nom dans le même parent (sans tenir compte des majuscules) | `409` |
| Un dossier placé dans lui-même, ou dans un de ses descendants | `422` |
| La suppression d'un dossier qui contient encore un dossier ou un média | `409` : il faut d'abord le vider |

### Deux personnes au même moment

Ces règles tiennent aussi quand deux personnes agissent au même moment. La bibliothèque vérifie la règle et écrit la fiche dans une seule transaction : la seconde personne attend la première, puis reçoit la réponse qui convient à l'arbre tel qu'il est devenu.

Exemple : Léa place « Photos » dans « Affiches » pendant que Paul place « Affiches » dans « Photos ». Le premier déplacement est fait ; le second est refusé, avec `foreignFolder` dans `reason`.

| Ce que font deux personnes en même temps | Ce que reçoit la seconde |
|---|---|
| Elles créent un dossier du même nom au même endroit | `409`, `nameTaken` |
| L'une supprime un dossier, l'autre y range un média ou y crée un dossier | `409`, `notEmpty`, pour qui supprime ; `422`, `foreignFolder`, pour qui range ou crée |
| L'une supprime un dossier, l'autre sort de la corbeille un média de ce dossier | `409`, `notEmpty`, pour qui supprime ; sinon le média revient à la racine |

Pour cela, `MediaFolders` reçoit une transaction (voir les réglages ci-dessous). Sans elle, les règles sont vérifiées juste avant d'écrire, et deux gestes simultanés peuvent encore passer.

### Un dossier qui change pendant un envoi

Un gros fichier met du temps à entrer : l'antivirus le lit, son image est préparée. Pendant ce temps, une autre personne peut déplacer ou supprimer le dossier.

Exemple : Paul envoie un film dans « Photos ». Pendant l'envoi, Léa agit sur ce dossier.

| Ce que fait Léa | Ce que devient le film de Paul |
|---|---|
| Elle déplace « Photos » | Il entre, et son chemin est celui de la nouvelle place |
| Elle ferme ou rouvre « Photos » | Il entre, et il est fermé ou ouvert comme son dossier |
| Elle supprime « Photos » | Il n'entre pas : `422`, avec `foreignFolder` dans `reason`, et son fichier est effacé |

Quand le dossier est supprimé, un fichier reçu par un [lien de dépôt](links.md#le-lien-de-dépôt) reste dans la salle d'attente, avec la raison `folderGone`. Un média importé rejoint la liste des refus, et l'import continue.

Trois réglages du projet sont nécessaires :

- `MediasController`, `MediaAttachmentsController`, `MediaImporter` et `MediaDepositExaminer` reçoivent un `MediaPurger`. Sans lui, le média reste dans un dossier qui n'existe plus.
- `MediaFolders` reçoit une transaction. Les règles de l'arbre y sont vérifiées, et la fiche y est écrite, en une seule fois.
- Cette transaction déclare les collections des dossiers, des médias, des partages et des liens de partage : supprimer un dossier supprime aussi ses partages et ses liens. Elle déclare aussi la collection des liens entre les fiches et les médias, s'il y en a : jeter un média vérifie qu'aucune fiche ne l'utilise.

Pour lister un dossier :

```http
GET /medias?filter={"key":"isPartOf","val":"200"}
```

Cette requête demande que le modèle déclare `isPartOf` parmi ses filtres (`AQL::FILTERS`, de `oihana/php-arango`).

## Les dossiers fermés

Un **dossier fermé** n'est lu que par les personnes à qui il a été partagé, une par une. Ni le droit de lire le catalogue, ni un partage fait plus haut, ni le fait d'être propriétaire d'un média ne l'ouvrent.

Exemple : Léa ferme le dossier « Contrats » et en prend la gestion. Paul lisait tout le catalogue ; ce dossier disparaît de sa liste, et une demande directe répond comme si rien n'existait. Léa partage ensuite le dossier avec Paul, qui peut de nouveau y entrer. Les autres restent dehors.

`GET /medias/folders/200?closing=true` dit, avant de fermer, ce que la fermeture cacherait.

Une personne qui a le droit `closed.admin` administre ces dossiers **sans pouvoir les lire** : elle voit leur nom et leur poids, peut y nommer quelqu'un d'autre qu'elle-même, et peut les vider dans la corbeille.

## Changer de catalogue

`POST /medias/42/move` déplace un média vers un autre catalogue. C'est la même fiche et le même fichier, mais les règles sont celles du catalogue d'arrivée : un type qu'il ne prend pas est refusé. Le média perd ses partages et ses liens de partage, puisqu'ils avaient été donnés sous d'autres règles.

## La corbeille

```text
DELETE /medias/42         le média va dans la corbeille
GET    /medias/trash      la corbeille, avec le jour de l'effacement
POST   /medias/trash/42   le média en ressort
DELETE /medias/trash/42   le média est effacé pour toujours
```

Un média dans la corbeille disparaît de toutes les autres lectures. Il y reste le nombre de jours de son catalogue (`trashDays`), puis la [commande de purge](commands.md) l'efface, et son fichier avec lui si aucune autre fiche ne le partage.

Un média sorti de la corbeille pendant que la purge travaille est gardé, avec ses liens et son fichier : la commande l'écrit, « kept, out of the trash meanwhile ». S'il est jeté de nouveau, il a un nouveau délai complet. Si la purge est passée la première, `POST /medias/trash/42` répond `404`.

## Un média utilisé ailleurs

Jeter le logo d'un magasin ferait disparaître ce logo de la fiche du magasin. La médiathèque refuse donc une première fois :

```json
{ "status" : "error" , "code" : 409 , "reason" : "used" }
```

La règle tient aussi au même moment. Exemple : Léa choisit « logo.png » pour un magasin pendant que Paul le jette. Si Léa passe la première, Paul reçoit `used` ; sinon, Léa reçoit `unknownMedia`. Il faut pour cela la transaction de `MediaFolders`, et celle de `MediaAttacher` (voir [Propriétés](properties.md#deux-images-choisies-au-même-moment)).

Si la personne confirme, l'application recommence avec `?force=true`. Cette confirmation ne suffit pas quand le média est obligatoire (`requiredProperty`) : il faut alors le remplacer. Voir [Propriétés](properties.md).

`GET /medias/42/usages` dit où un média est utilisé.

### Les médias qu'aucune fiche ne montre

Un magasin ferme et sa fiche est supprimée. Son logo reste dans le catalogue : rien n'est jeté tout seul. Pour retrouver ces logos, l'application filtre la liste :

```text
GET /medias?filter={"key":"used","val":false}     les médias qu'aucune fiche ne montre
GET /medias?filter={"key":"used","val":true}      les autres
```

Le filtre et le refus décrit plus haut suivent la même règle : un média est utilisé quand une fiche qui existe encore le montre.

> 🚨 Un média qu'aucune fiche ne montre n'est pas toujours inutile. Un PDF partagé avec un collègue, ou une image dont l'adresse publique a été copiée dans un courriel, n'est montré par aucune fiche. Il faut regarder avant de le jeter.

L'application déclare le filtre, et le nombre affiché à côté, dans le modèle de ses médias, avec la collection des liens entre ses fiches et les médias :

```php
AQL::FILTERS =>
[
    MediaProp::USED => fn( array $init , array &$binds , string $docRef ) :string
        => mediaUsedCondition( 'shop_has_media' , $init , $docRef ) ,
]
```

`mediaUsedExpression()` donne seulement la valeur, `true` ou `false`, pour une facette qui compte les deux.

## Voir aussi

- Sources : [`MediaFolders`](../../src/oihana/medias/MediaFolders.php), [`MediaClosedFolders`](../../src/oihana/medias/MediaClosedFolders.php), [`MediaMover`](../../src/oihana/medias/MediaMover.php), [`MediaPurger`](../../src/oihana/medias/MediaPurger.php), [`MediaFoldersController`](../../src/oihana/medias/controllers/MediaFoldersController.php).
- [Partages](shares.md) · [Sécurité et droits](security.md) · [Sommaire](README.md)
