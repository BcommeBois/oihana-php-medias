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
- **A file from outside is examined** by an antivirus before it enters : see [The deposit link](links.md#the-deposit-link).

## The secrets

| Secret | Used for | When it changes |
|---|---|---|
| The one of `MediaLinks` | The signed links | Every signed link stops |
| The one of `MediaShareLinkSigner` | The share links | Every address already sent stops |

Keep them out of the code repository. An empty secret turns the feature off.

## See also

- Sources : [`MediaAccess`](../../src/oihana/medias/MediaAccess.php), [`MediaCapability`](../../src/oihana/medias/enums/MediaCapability.php), [`MediaCatalogueRights`](../../src/oihana/medias/MediaCatalogueRights.php), [`MediaTypes`](../../src/oihana/medias/MediaTypes.php).
- [Links](links.md) · [Shares](shares.md) · [Contents](README.md)
