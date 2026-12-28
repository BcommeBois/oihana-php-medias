# Security and rights

![Language](https://img.shields.io/badge/language-English-blue)

One rule comes before all the others : **what is not allowed is closed**. A person without a right reads an empty list. A media they cannot read answers `404`, exactly as a media that does not exist : the answer does not give its existence away.

## The rights of a catalogue

Each catalogue has four rights, which carry its key :

| Right | What it allows | Function |
|---|---|---|
| `catalogue.posters` | Read the catalogue | `mediaCatalogueCapability()` |
| `upload.posters` | Send a file into it | `mediaUploadCapability()` |
| `manage.posters` | Change, move, throw away, erase | `mediaManageCapability()` |
| `publish.posters` | Publish, that is, let read without an account | `mediaPublishCapability()` |

A right does not give another one : reading a catalogue does not allow sending a file into it.

## The rights of the whole media library

| Right | What it allows |
|---|---|
| `content.original` | Read the original of an image that has copies. Without it, only the copies are read |
| `location.read` | See the position of a photo |
| `rights.update` | Write the license, the credit, the copyright holder and the end of the rights |
| `rules.update` | Change the rules of a catalogue, or the room of a storage |
| `storage.update` | Change the storage of a catalogue |
| `closed.admin` | Administer the closed folders, without reading them |
| `links.admin` | See and remove every share link |

## Giving a right

The rights are checked by [Casbin](https://casbin.org/), through `CapabilityEnforcerInterface` of `oihana/php-auth`. One line says : this person, in this domain, on this object, may do this action.

```php
$casbin->addPolicy( 'lea' , 'api' , '/medias' , 'PARAM:upload.posters'    , 'allow' ) ;
$casbin->addPolicy( 'lea' , 'api' , '/medias' , 'FIELDS:content.original' , 'allow' ) ;
```

The action carries a prefix :

- `PARAM:` for the four rights of a catalogue, `closed.admin` and `links.admin` ;
- `FIELDS:` for `content.original`, `location.read`, `rights.update`, `rules.update` and `storage.update`.

The object (`/medias`) is the one the controller declares :

```php
ControllerParam::CAPABILITIES => [ Capability::OBJECT => '/medias' ] ,
```

> ⚠️ A container that gives no `CapabilityEnforcerInterface` opens nothing : every list is empty, and every sending is refused.

These rights come on top of the check of the routes of the application, they do not replace it.

## What opens a media

`MediaAccess` brings together the three ways to reach a media :

1. the **right** on its catalogue ;
2. a **share**, received in one's own name or through a role : see [Shares](shares.md) ;
3. a **personal tie with the media** : being its owner (`owner`) or its author (`author`), or having contributed to it.

A closed folder only listens to the shares made directly to a person : see [The closed folders](folders.md#the-closed-folders).

## What protects a sending

- **The type is read in the content.** A program renamed `photo.png` is refused.
- **The dangerous types are forbidden for good** : HTML page, script, program, document with macros. No configuration allows them.
- **A SVG is inspected.** When it holds code or loads something from elsewhere, it is refused (`unsafeSvg`), and the answer lists what was found (`threats`). It is never changed.
- **An image is measured before it is opened.** An image tiny in weight but huge in pixels cannot exhaust the memory.
- **The position of a photo is removed**, unless asked otherwise.
- **An antivirus examines the file** before it enters, when the application gives one : see below.

## The antivirus

`MediaFileExaminer` has a file sent by someone who has an account examined. The application gives it to `MediaRecorder` for the files, to `MediaSubtitler` for the subtitles, and to `MediaMover` for the moves. Without it, these files are not examined.

```php
use oihana\medias\ClamavScanner ;
use oihana\medias\MediaFileExaminer ;
use oihana\medias\MediaMover ;
use oihana\medias\MediaRecorder ;
use oihana\medias\MediaSubtitler ;

$examiner = new MediaFileExaminer( $catalogues , new ClamavScanner( timeout : 30 ) , $logger ) ;

$recorder  = new MediaRecorder ( $catalogues , $storages , $model , examiner : $examiner ) ;
$subtitler = new MediaSubtitler( $storages , examiner : $examiner ) ;
$mover     = new MediaMover    ( $catalogues , $model , storages : $storages , examiner : $examiner ) ;
```

The person waits for the answer of the antivirus : give it a short time (`timeout`).

| What the antivirus says | What becomes of the file |
|---|---|
| It is clean | It enters |
| It is infected | It is refused : `422`, `infected`. The log of the application tells what was found |
| It could not read it whole (a document with a password, for example) | It enters, and the log of the application says so |
| Nothing : the antivirus does not answer | It is refused : `503`, `scannerUnavailable`. The person may send it again later |

A catalogue may do without it, with `scan` set to `false` in its [security](links.md#what-the-catalogue-allows). Two rules stay :

- **A file received by a deposit link is always examined**, with stricter rules : see [The deposit link](links.md#the-deposit-link).
- **A media that goes from a catalogue without examination to one with it is examined then**, with its subtitles. The first catalogue is no way round the antivirus.

A file already there is not examined again.

## The secrets

| Secret | Used for | When it changes |
|---|---|---|
| The one of `MediaLinks` | The signed links | Every signed link stops |
| The one of `MediaShareLinkSigner` | The share links | Every address already sent stops |

Keep them out of the code repository. An empty secret turns the feature off.

## See also

- Sources : [`MediaAccess`](../../src/oihana/medias/MediaAccess.php), [`MediaCapability`](../../src/oihana/medias/enums/MediaCapability.php), [`MediaCatalogueRights`](../../src/oihana/medias/MediaCatalogueRights.php), [`MediaTypes`](../../src/oihana/medias/MediaTypes.php).
- [Links](links.md) · [Shares](shares.md) · [Contents](README.md)
