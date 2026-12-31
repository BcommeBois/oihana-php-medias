# Shares

![Language](https://img.shields.io/badge/language-English-blue)

A **share** opens a folder, with everything it holds, or a single media, to a user or to everyone who has a role. It gives a precise access to someone who does not read the catalogue.

To open a folder to a person **without an account**, see [Links](links.md).

## An example

Lea shares the folder “Spring” with Paul, who may see it until the end of the month :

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

Paul now sees the folder and its files, and nothing else of the catalogue : the path shown starts at the shared folder.

## The roles of a share

| Role | What it allows |
|---|---|
| `view` | See and download |
| `contribute` | See, send files, and change those one has sent |
| `manage` | Everything a manager of the catalogue may do, but on this object only |

Two options are added : `allFiles` extends `contribute` to every file of the folder, and `canShare` allows sharing in turn.

An object is shared only once with the same recipient. A second share is refused (`409`, `alreadyShared`) : the first one is changed instead.

**Nobody gives more than they have.** A person who received `contribute` cannot give `manage` : the answer is `403`, `tooMuch`.

### The last manager of a closed folder

A [closed folder](folders.md#the-closed-folders) always keeps someone who manages it. Removing the last `manage` share, lowering its role or giving it an end date is refused : `409`, `lastManager`.

Example : Lea and Paul manage “Contracts”, and each removes their own share at the same moment. The first removal is made ; the second is refused, and the folder keeps a manager.

For the rule to hold in this case, `MediaShares` receives a transaction, which reserves the collection of the shares :

```php
$shares = new MediaShares
(
    $edges , $ends , $collections , $memberships ,
    atomic : fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'medias_shares' ] )
) ;
```

Without it, both removals may pass, and nobody manages the folder any more.

## The routes

| Route | Effect |
|---|---|
| `GET`, `POST /medias/folders/{id}/shares` | Read or make the shares of a folder |
| `GET`, `POST /medias/{id}/shares` | Read or make the shares of a media |
| `PATCH /medias/shares/{id}` | Change the role or the end date |
| `DELETE /medias/shares/{id}` | Remove the share |
| `POST /medias/shares/{id}/notify` | Send the email again |

`MediaSharesController` answers them, and the reasons of a refusal are in `oihana\medias\enums\MediaShareRefusal`. `MeMediaSharesController` gives everyone the shares they received.

## The email

`MediaShareNotifier` writes to the recipient. The library cannot send an email : the application gives it a class that follows the interface `oihana\medias\interfaces\MediaMailer`. Without it, no email leaves, and the share still works.

## In the database

A share is an edge, from the object to its recipient. Two indexes are advised : a **unique** index on `[ _from , _to ]`, which ensures a single share by recipient, and an index on `[ expires ]`, read by the purge of the ended shares.

## See also

- Sources : [`MediaShares`](../../src/oihana/medias/MediaShares.php), [`MediaShareNotifier`](../../src/oihana/medias/MediaShareNotifier.php), [`MediaSharesController`](../../src/oihana/medias/controllers/MediaSharesController.php).
- [Links](links.md) · [Folders and trash](folders.md) · [Contents](README.md)
