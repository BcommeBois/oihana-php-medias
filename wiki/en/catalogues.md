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
| `conversions` | The images the catalogue keeps in another type than the one received (see below). None by default |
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
| `security` | What may leave by a share link, nothing by default ; and the examination of the files by an antivirus, on by default : see [Links](links.md#what-the-catalogue-allows) |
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

## Keeping an image in another type

A catalogue of logos may want a single light format, whatever the one people have at hand. Lea sends `logo.png` ; the catalogue keeps `logo.webp`.

```php
use oihana\medias\Catalogue ;

$logos = Catalogue::fromArray
([
    'key'         => 'logos' ,
    'mimeTypes'   => [ 'image/svg+xml' , 'image/webp' ] ,
    'maxBytes'    => 2097152 ,
    'maxPixels'   => 20000000 ,
    'conversions' =>
    [
        [ 'from' => 'image/png'  , 'to' => 'image/webp' , 'lossless' => true ] ,
        [ 'from' => 'image/jpeg' , 'to' => 'image/webp' , 'quality'  => 90   ] ,
    ] ,
]) ;

$logos->received() ; // [ 'image/svg+xml' , 'image/webp' , 'image/png' , 'image/jpeg' ]
```

| Key | Purpose |
|---|---|
| `from` | The type received : an image made of pixels, by its full name. Neither `image/*` nor a SVG |
| `to` | The type kept : `image/webp`, `image/png` or `image/jpeg`. It must be in `mimeTypes` |
| `lossless` | `true` keeps every point of the image. To choose for a logo or a drawing ; a photo would weigh far more |
| `quality` | Else, the quality, from 1 to 100. 80 by default |

A PNG is always kept without loss, a JPEG never is.

What to know :

- A type named in `from` may be sent, even when it is not in `mimeTypes`. An application then offers both : `received()` gives the list.
- The file received is not kept. Of an animated image, only the first image stays.
- The record describes the file kept : its type, its weight, its hash. The extension of its name follows : `logo.png` becomes `logo.webp`.
- The information of a photo is read before the conversion, then kept in the record by the rule `photoData`. The new file holds none of it.
- `maxBytes` holds for the file received and for the file kept.
- A JPEG has no transparency : what was transparent becomes white.
- The rule holds for what enters next. The media already there stay as they are, and a media moved from another catalogue is not converted : it is refused when its type is not in `mimeTypes`.

The command writes it too :

```bash
bin/console.php command:medias:catalogues change logos --convert image/png=image/webp:lossless --convert image/jpeg=image/webp:90
```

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
3. its type, **read in its content** and not in its name, is accepted. A SVG that starts with a comment or an empty line is recognized ;
4. a SVG holds neither code nor anything loaded from elsewhere ;
5. an image does not have too many pixels ;
6. when the catalogue keeps it in another type, the image is converted : what follows is about the new file ;
7. the hash of the file (SHA-256) is computed, and the rule of the duplicates applies ;
8. there is enough room, in the catalogue and on the disk ;
9. the file is stored under its hash, then its record is written.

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

### The same file sent twice at the same moment

Example : Lea and Paul send the same “plan.pdf” at the same moment, to a catalogue set to `reuse`. There is a single record : the second sending gets the one of the first. With `refuse`, the second sending is refused (`duplicate`). A double click of the same person gives the same result.

For this, `MediaRecorder` receives a transaction, which reserves the collection of the media :

```php
$recorder = new MediaRecorder
(
    $catalogues , $storages , $model ,
    atomic : fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'medias' ] )
) ;
```

The rule of the duplicates is applied a second time in it, just before the record is written. The antivirus, the conversion and the storage of the file stay outside : a long sending keeps nobody waiting. `MediaEmbedRecorder` receives the same transaction, for the address of a video.

Never call `record()` in a transaction that already reserves this collection : the second one would wait for the first, without end.

Without a transaction, two simultaneous sendings may write two records.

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

### Two people at the same moment

Changing a catalogue writes its whole record again. Example : Paul forbids the download in “Posters” while Lea changes its colour. Both changes are kept.

Two changes that do not go together are not both written. Example : Lea asks for the files to be published as soon as they are sent, and Paul makes the catalogue not public. The first one is made, the second is refused (`422`), because such a catalogue must be public.

For this, `MediaCatalogues` receives a transaction, which reserves the collection of the catalogues and the one of the properties :

```php
$catalogues = new MediaCatalogues
(
    $model , $medias , $storages , $properties ,
    atomic : fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'medias_catalogues' , 'medias_properties' ] )
) ;
```

Without it, the last change written may undo the other.

## The curve of a catalogue

The [doctor](commands.md#the-doctor) measures every catalogue when it runs. `MediaCataloguesController::history()` gives these measures, and `MediaStoragesController::history()` those of a storage :

```
GET /medias/catalogues/posters/history?by=month&since=2030-02-01
```

```json
[
  { "date" : "2030-02-01" , "usedBytes" : 2147483648 , "mediaCount" : 610 , "trashCount" : 4 , "trashBytes" : 9437184  , "addedCount" : 22  } ,
  { "date" : "2030-03-01" , "usedBytes" : 6227702579 , "mediaCount" : 748 , "trashCount" : 6 , "trashBytes" : 12582912 , "addedCount" : 140 }
]
```

| Parameter | What it says |
|---|---|
| `by` | `day` (by default), `week` or `month`. `date` is the first day of the period : a week starts on Monday |
| `since`, `until` | Days, as `2030-02-01`. The one of `until` is not read |

- The weights and the counts are those of the last measure of the period. The media added (`addedCount`) add up.
- A period without a measure is missing : it is not worth zero.
- `since` and `until` cut where they fall : with `by=month`, a month that began before `since` only tells its measures from that day.
- A catalogue destroyed then made again with the same key starts afresh : the measures older than it are not read.

To open these routes, give the controllers the journal, and the timezone the days are cut in :

```php
MediaCataloguesController::JOURNAL => MediaHistory::class ,
ControllerParam::TIMEZONE          => 'Europe/Paris' ,
```

Reading the curve of a catalogue takes the right of the route and the capability `manage.<key>` ; that of a storage, the right of the route. The key `history` of `can` tells whether the caller reads it.

## See also

- Sources : [`Catalogue`](../../src/oihana/medias/Catalogue.php), [`Catalogues`](../../src/oihana/medias/Catalogues.php), [`MediaRecorder`](../../src/oihana/medias/MediaRecorder.php), [`MediaTypes`](../../src/oihana/medias/MediaTypes.php).
- [Storages](storages.md) · [Security and rights](security.md) · [Contents](README.md)
