# Catalogues

![Language](https://img.shields.io/badge/language-English-blue)

A **catalogue** is a set of media that follow the same rules : what it takes, what it keeps, and who may read it. Each media belongs to one catalogue, and only one.

## An example

The catalogue of the posters takes images of 10 MiB at most, makes two sizes of them, and keeps for a month what is thrown away :

```php
use oihana\medias\Catalogue ;
use oihana\medias\enums\MediaConfig ;

$posters = Catalogue::fromArray
([
    MediaConfig::KEY        => 'posters' ,
    MediaConfig::NAME       => 'Posters' ,
    MediaConfig::MIME_TYPES => [ 'image/*' ] ,
    MediaConfig::MAX_BYTES  => 10485760 ,
    MediaConfig::MAX_PIXELS => 40000000 ,
    MediaConfig::TRASH_DAYS => 30 ,
    MediaConfig::SIZES      =>
    [
        [ MediaConfig::NAME => 'thumb'  , MediaConfig::WIDTH => 160 , MediaConfig::HEIGHT => 160 , MediaConfig::FIT => 'cover' ] ,
        [ MediaConfig::NAME => 'medium' , MediaConfig::WIDTH => 640 ] ,
    ] ,
]) ;

$posters->admits( 'image/png'       ) ; // true
$posters->admits( 'application/pdf' ) ; // false
```

A declaration the library cannot read is refused when the application starts. It is never guessed.

## The rules

### What it takes

| Key | Purpose |
|---|---|
| `mimeTypes` | The types it takes : `application/pdf`, `image/png`, or a whole family, `image/*`, `audio/*`, `video/*`. `image/*` leaves out the SVG, which must be named : `image/svg+xml` |
| `maxBytes` | The largest weight of a file, in bytes |
| `maxPixels` | The largest number of pixels of an image. Required as soon as the catalogue takes images |
| `maxTotalBytes` | The largest weight of the whole catalogue, its trash included |
| `duplicates` | What to do with a file already there : `allow` (the default) writes one more record, `refuse` refuses the sending, `reuse` returns the record that exists |
| `embeds` | The sites whose videos or sounds the catalogue takes by their address : `youtube`, `vimeo`, `soundcloud`. None by default |
| `photoData` | What is kept of the information a photo holds (see below) |

### The copies of the images

| Key | Purpose |
|---|---|
| `sizes` | The sizes of the copies. `fit` is `contain` (the whole image, the default) or `cover` (the image cropped) |
| `copies` | When to make them : `demand` (when first asked for, the default), `upload` (after the sending, by a scheduled task), `none` (never) |
| `formats` | The formats of the copies, in the preferred order. WebP by default |
| `quality` | The quality of the copies, 80 by default |

A copy is never larger than the original. A new catalogue of images must name its sizes, or say `copies = none`.

### The reading and the life of a media

| Key | Purpose |
|---|---|
| `public` | The published media of the catalogue are read without an account |
| `autoPublish` | A file is published as soon as it enters. Needs `public` |
| `security` | What may leave by a share link. Nothing by default : see [Links](links.md#what-the-catalogue-allows) |
| `storage` | The [storage](storages.md) where the files are kept |
| `trashDays` | The number of days spent in the trash, 30 by default |

### What a reader sees

| Key | Purpose |
|---|---|
| `key` | The identifier : lowercase letters, digits, underscores. It never changes |
| `name` | The technical name. The key, when nothing is said |
| `alternateName`, `description` | A text, or a text by language : `[ 'en' => 'Posters' , 'fr' => 'Affiches' ]` |
| `color`, `order` | The color (`#RRGGBB`) and the rank among the other catalogues |
| `captures` | What the application offers to record on the spot, with the longest duration in seconds : `[ [ 'additionalType' => 'voice' , 'maxDuration' => 120 ] ]`. The kinds are `voice`, `video` and `photo` |

### The flags

| Key | Purpose |
|---|---|
| `active` | `false` for an archived catalogue : it is still read, it takes nothing new |
| `system` | The application needs it : it is neither archived nor destroyed |
| `protected` | Its rules no longer change through a route, only through the [command](commands.md) |

## The information a photo holds

A photo taken with a phone often tells where and when it was taken. For each piece of information, the catalogue chooses a rule :

| Rule | Effect |
|---|---|
| `keep` | The information is kept, unless the sending asks to remove it |
| `ask` | It is removed, unless the sending asks to keep it |
| `drop` | It is never kept |

The pieces of information are `author`, `camera`, `caption`, `dateCreated`, `keywords` and `location`. Everything is kept by default, but the position (`location`), which follows the rule `ask`.

## What a sending checks

Every file goes through `MediaRecorder`, wherever it comes from. The checks are made in this order, and the first that fails refuses the file :

1. the catalogue exists ;
2. the file is not empty, and does not exceed the weight allowed ;
3. its type, **read in its content** and not in its name, is accepted ;
4. a SVG holds neither code nor anything loaded from elsewhere ;
5. an image does not have too many pixels ;
6. the hash of the file (SHA-256) is computed, and the rule of the duplicates applies ;
7. there is enough room, in the catalogue and on the disk ;
8. the file is stored under its hash, then its record is written.

```php
use oihana\medias\exceptions\MediaRejectedException ;

try
{
    $media = $recorder->record( 'posters' , '/tmp/fair.png' , 'uploaded' , [ 'name' => 'Spring fair' ] ) ;
}
catch ( MediaRejectedException $refusal )
{
    $refusal->reason ; // 'typeNotAllowed', 'tooLarge', 'duplicate'…
}
```

The file given is neither moved nor removed : the caller cleans its own temporary directory. `check()` makes the same checks and writes nothing.

The reasons of a refusal are the constants of `oihana\medias\enums\MediaRejection`.

## The known types

`MediaTypes` holds the list of the types the media library can serve : images, documents, sounds, videos, and ZIP archives. An application may narrow it (`types`) or extend it (`extraTypes`). An HTML page, a script, a program or a document with macros can never enter it.

## Where the catalogues live

| Way | When to choose it |
|---|---|
| In the code, `new Catalogues( [ … ] )` | A trial, or a small application |
| In the configuration, `Catalogues::fromConfig( $config[ 'medias' ] )` | Catalogues that only change with a deployment |
| In the database, `Catalogues::fromDocuments( $documents )` | Catalogues an administrator makes and changes, without a deployment |

The same declaration in TOML :

```toml
[[medias.catalogues]]
key        = "posters"
name       = "Posters"
mimeTypes  = [ "image/*" ]
maxBytes   = 10485760
maxPixels  = 40000000

[[medias.catalogues.sizes]]
name   = "thumb"
width  = 160
height = 160
fit    = "cover"
```

`MediaCatalogues` writes the catalogues of the database. `MediaCataloguesController` serves and changes them through routes.

> A rule that changes never breaks what exists : a media its catalogue would no longer take can still be read, and keeps its links. The rule applies to what comes next. `GET /medias?admitted=false` lists these media.

## See also

- Sources : [`Catalogue`](../../src/oihana/medias/Catalogue.php), [`Catalogues`](../../src/oihana/medias/Catalogues.php), [`MediaRecorder`](../../src/oihana/medias/MediaRecorder.php), [`MediaTypes`](../../src/oihana/medias/MediaTypes.php).
- [Storages](storages.md) · [Security and rights](security.md) · [Contents](README.md)
