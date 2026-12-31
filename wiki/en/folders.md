# Folders and trash

![Language](https://img.shields.io/badge/language-English-blue)

## The folders

Each catalogue has its own tree of folders. A media is in a folder, or at the root of its catalogue.

```http
POST /medias/folders

{ "catalogue" : "posters" , "name" : "Spring" , "isPartOf" : "100" }
```

`isPartOf` is the key of the parent folder ; without it, the folder is at the root. The record of a folder or of a media also gives its path, `ancestors`, from the root to the parent.

The rules of the tree :

| Action | Answer |
|---|---|
| Two folders of the same name in the same parent (whatever the case) | `409` |
| A folder placed in itself, or in one of its descendants | `422` |
| The removal of a folder that still holds a folder or a media | `409` : empty it first |

### Two people at the same moment

These rules also hold when two people act at the same moment. The library checks the rule and writes the record in one transaction : the second person waits for the first, then receives the answer that suits the tree as it now is.

Example : Lea places “Photos” in “Posters” while Paul places “Posters” in “Photos”. The first move is made ; the second is refused, with `foreignFolder` in `reason`.

| What two people do at the same time | What the second one receives |
|---|---|
| They make a folder of the same name in the same place | `409`, `nameTaken` |
| One removes a folder, the other files a media or makes a folder in it | `409`, `notEmpty`, for who removes ; `422`, `foreignFolder`, for who files or makes |
| One removes a folder, the other takes a media of this folder out of the trash | `409`, `notEmpty`, for who removes ; otherwise the media comes back to the root |

For this, `MediaFolders` receives a transaction (see the settings below). Without it, the rules are checked just before writing, and two simultaneous actions may still both pass.

### A folder that changes during an upload

A large file takes time to enter : the antivirus reads it, its picture is prepared. Meanwhile, someone else may move or remove the folder.

Example : Paul sends a film to “Photos”. During the upload, Lea acts on this folder.

| What Lea does | What becomes of Paul's film |
|---|---|
| She moves “Photos” | It enters, and its path is the one of the new place |
| She closes or opens “Photos” | It enters, closed or open as its folder is |
| She removes “Photos” | It does not enter : `422`, with `foreignFolder` in `reason`, and its file is erased |

When the folder is removed, a file received through a [deposit link](links.md#the-deposit-link) stays in the waiting room, with the reason `folderGone`. An imported media joins the list of the refusals, and the import goes on.

The project has three things to set :

- `MediasController`, `MediaAttachmentsController`, `MediaImporter` and `MediaDepositExaminer` receive a `MediaPurger`. Without it, the media stays in a folder that no longer exists.
- `MediaFolders` receives a transaction. The rules of the tree are checked there, and the record is written, in one go.
- This transaction declares the collections of the folders, of the media, of the shares and of the share links : removing a folder also removes its shares and its links. It also declares the collection of the links between the records and the media, when there are some : throwing a media away checks that no record uses it.

To list a folder :

```http
GET /medias?filter={"key":"isPartOf","val":"200"}
```

This request needs the model to declare `isPartOf` among its filters (`AQL::FILTERS`, from `oihana/php-arango`).

## The closed folders

A **closed folder** is only read by the people it was shared with, one by one. Neither the right to read the catalogue, nor a share made higher, nor owning a media opens it.

Example : Lea closes the folder “Contracts”, and now manages it. Paul could read the whole catalogue ; this folder is gone from the list, and a direct request answers as if nothing existed. Lea then shares the folder with Paul, who can enter it again. The others stay out.

`GET /medias/folders/200?closing=true` tells, before closing, what closing would hide.

A person who has the right `closed.admin` administers these folders **without being able to read them** : they see their name and their weight, may name someone other than themselves, and may empty them into the trash.

## Moving to another catalogue

`POST /medias/42/move` moves a media to another catalogue. It is the same record and the same file, but the rules are those of the catalogue it goes to : a type it does not take is refused. The media loses its shares and its share links, since they were given under other rules.

## The trash

```text
DELETE /medias/42         the media goes to the trash
GET    /medias/trash      the trash, with the day of the erasure
POST   /medias/trash/42   the media comes out of it
DELETE /medias/trash/42   the media is erased for good
```

A media in the trash disappears from every other reading. It stays there for the number of days of its catalogue (`trashDays`), then the [purge command](commands.md) erases it, and its file with it when no other record shares it.

A media taken out of the trash while the purge runs is kept, with its links and its file : the command tells it, "kept, out of the trash meanwhile". Thrown away again, it has all its days before it. When the purge came first, `POST /medias/trash/42` answers `404`.

## A media used elsewhere

Throwing away the logo of a shop would remove this logo from the record of the shop. The media library therefore refuses a first time :

```json
{ "status" : "error" , "code" : 409 , "reason" : "used" }
```

The rule also holds at the same moment. Example : Lea chooses “logo.png” for a shop while Paul throws it away. When Lea comes first, Paul receives `used` ; otherwise, Lea receives `unknownMedia`. This needs the transaction of `MediaFolders`, and the one of `MediaAttacher` (see [Properties](properties.md#two-images-chosen-at-the-same-moment)).

If the person confirms, the application asks again with `?force=true`. This confirmation is not enough when the media is required (`requiredProperty`) : it must then be replaced. See [Properties](properties.md).

`GET /medias/42/usages` tells where a media is used.

### The media no record shows

A shop closes and its record is deleted. Its logo stays in the catalogue : nothing is thrown away by itself. To find such logos again, the application filters the list :

```text
GET /medias?filter={"key":"used","val":false}     the media no record shows
GET /medias?filter={"key":"used","val":true}      the others
```

The filter and the refusal above follow the same rule : a media is used when a record still there shows it.

> 🚨 A media no record shows is not always a media nobody needs. A PDF shared with a colleague, or an image whose public address was copied into an email, is shown by no record. Look before throwing it away.

The application declares the filter, and the count beside it, in the model of its media, with the collection of the links between its records and the media :

```php
AQL::FILTERS =>
[
    MediaProp::USED => fn( array $init , array &$binds , string $docRef ) :string
        => mediaUsedCondition( 'shop_has_media' , $init , $docRef ) ,
]
```

`mediaUsedExpression()` gives the value alone, `true` or `false`, for a facet that counts both.

## See also

- Sources : [`MediaFolders`](../../src/oihana/medias/MediaFolders.php), [`MediaClosedFolders`](../../src/oihana/medias/MediaClosedFolders.php), [`MediaMover`](../../src/oihana/medias/MediaMover.php), [`MediaPurger`](../../src/oihana/medias/MediaPurger.php), [`MediaFoldersController`](../../src/oihana/medias/controllers/MediaFoldersController.php).
- [Shares](shares.md) · [Security and rights](security.md) · [Contents](README.md)
