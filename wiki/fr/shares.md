# Partages

![Langue](https://img.shields.io/badge/langue-Français-blue)

Un **partage** ouvre un dossier, avec tout ce qu'il contient, ou un seul média, à un utilisateur ou à toutes les personnes d'un rôle. Il sert à donner un accès précis à quelqu'un qui ne lit pas le catalogue.

Pour ouvrir un dossier à une personne **sans compte**, voir [Liens](links.md).

## Un exemple

Léa partage le dossier « Printemps » avec Paul, qui peut le voir jusqu'à la fin du mois :

```php
$folder = $shares->object( 'folder' , '200' ) ;

$shares->create
(
    'folder' , $folder ,
    'user'   , '4711'  ,
    [ 'role' => 'view' , 'expires' => '2030-04-30T22:00:00Z' ] ,
    author : '1203'
) ;
```

Paul voit maintenant le dossier et ses fichiers, et rien d'autre du catalogue : le chemin affiché commence au dossier partagé.

## Les rôles d'un partage

| Rôle | Ce qu'il permet |
|---|---|
| `view` | Voir et télécharger |
| `contribute` | Voir, envoyer des fichiers, et modifier ceux que l'on a envoyés |
| `manage` | Tout ce qu'un gérant du catalogue peut faire, mais sur cet objet seulement |

Deux options s'ajoutent : `allFiles` étend `contribute` à tous les fichiers du dossier, et `canShare` permet de partager à son tour.

Un objet est partagé une seule fois avec un même destinataire. Un second partage est refusé (`409`, `alreadyShared`) : on modifie le premier.

**Personne ne donne plus que ce qu'il a.** Une personne qui a reçu `contribute` ne peut pas donner `manage` : la réponse est `403`, `tooMuch`.

### Le dernier gestionnaire d'un dossier fermé

Un [dossier fermé](folders.md#les-dossiers-fermés) garde toujours une personne qui le gère. Retirer le dernier partage `manage`, réduire son rôle ou lui donner une date de fin est refusé : `409`, `lastManager`.

Exemple : Léa et Paul gèrent « Contrats », et chacun retire son propre partage au même moment. Le premier retrait est fait ; le second est refusé, et le dossier garde un gestionnaire.

Pour que la règle tienne dans ce cas, `MediaShares` reçoit une transaction, qui réserve la collection des partages :

```php
$shares = new MediaShares
(
    $edges , $ends , $collections , $memberships ,
    atomic : fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'medias_shares' ] )
) ;
```

Sans elle, les deux retraits peuvent passer, et plus personne ne gère le dossier.

## Les routes

| Route | Effet |
|---|---|
| `GET`, `POST /medias/folders/{id}/shares` | Lire ou créer les partages d'un dossier |
| `GET`, `POST /medias/{id}/shares` | Lire ou créer les partages d'un média |
| `PATCH /medias/shares/{id}` | Changer le rôle ou la date de fin |
| `DELETE /medias/shares/{id}` | Retirer le partage |
| `POST /medias/shares/{id}/notify` | Renvoyer le courriel |

`MediaSharesController` y répond, et les raisons d'un refus sont dans `oihana\medias\enums\MediaShareRefusal`. `MeMediaSharesController` donne à chacun les partages qu'il a reçus.

## Le courriel

`MediaShareNotifier` écrit au destinataire. La bibliothèque ne sait pas envoyer un courriel : l'application lui donne une classe qui respecte l'interface `oihana\medias\interfaces\MediaMailer`. Sans elle, aucun courriel ne part, et le partage fonctionne quand même.

## Dans la base

Un partage est une arête, de l'objet vers son destinataire. Deux index sont conseillés : un index **unique** sur `[ _from , _to ]`, qui garantit un seul partage par destinataire, et un index sur `[ expires ]`, que lit la purge des partages terminés.

## Voir aussi

- Sources : [`MediaShares`](../../src/oihana/medias/MediaShares.php), [`MediaShareNotifier`](../../src/oihana/medias/MediaShareNotifier.php), [`MediaSharesController`](../../src/oihana/medias/controllers/MediaSharesController.php).
- [Liens](links.md) · [Dossiers et corbeille](folders.md) · [Sommaire](README.md)
