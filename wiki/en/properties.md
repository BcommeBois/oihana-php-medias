# Properties

![Language](https://img.shields.io/badge/language-English-blue)

A **property** links media to a record of the application : the logo of a shop, the photos of a product, the manual of a machine.

## An example

A shop has a logo and photos. Two declarations are needed, one in the code, the other in the data.

**In the code**, the resource : which collection, which model, which routes.

```php
use oihana\medias\MediaResource ;

$shops = MediaResource::fromArray( 'shops' ,
[
    MediaResource::COLLECTION => 'shops' ,
    MediaResource::MODEL      => 'models:shops' ,
    MediaResource::PATH       => '/shops' ,
    MediaResource::FIELDS     => [ 'logo' => false , 'photos' => true ] ,
]) ;
```

`FIELDS` announces what the record shows : `false` for a single media, `true` for a list.

**In the data**, the property and its rules. An administrator may change them without a deployment :

```php
use oihana\medias\enums\MediaPropertyField ;
use oihana\medias\MediaProperty ;

$photos = MediaProperty::fromArray
([
    MediaPropertyField::RESOURCE   => 'shops' ,
    MediaPropertyField::NAME       => 'photos' ,
    MediaPropertyField::MAX        => 20 ,
    MediaPropertyField::CATALOGUES => [ 'posters' ] ,
    MediaPropertyField::MIN_WIDTH  => 800 ,
]) ;

$photos->key()    ; // 'shops.photos'
$photos->isList() ; // true
```

## The rules of a property

| Key | Purpose |
|---|---|
| `max` | `1` for a single media, more for an ordered list |
| `catalogues` | The catalogues the media is chosen from |
| `mimeTypes`, `maxBytes` | Limits narrower than those of the catalogue. Never wider |
| `minWidth`, `minHeight` | Smallest dimensions, against a blurred image. A SVG always passes them |
| `required` | The record needs this media : it is replaced, never taken out |
| `onRemove` | What becomes of the media that leaves (see below) |
| `active` | When `false`, nothing new is linked |
| `system` | The application needs it : neither removed nor closed |

### Two people at the same moment

Changing a property writes its whole record again. Example : Lea changes the largest size of the logo while Paul changes its smallest width. Both limits are kept, when `MediaProperties` receives a transaction :

```php
$properties = new MediaProperties
(
    $model , $resources , $catalogues ,
    latest : fn() :Catalogues => Catalogues::fromDocuments( $documents->list( [ Arango::QUERY_FIELDS => MediaCatalogues::FIELDS ] ) ) ,
    atomic : fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'medias_properties' ] )
) ;
```

`latest` reads the catalogues again at the time of writing (`$documents` is their model). The property is thus compared with what its catalogue takes now, even if someone has just changed it. Always give both together.

Without the transaction, the last change written may undo the other.

### Two images chosen at the same moment

The rules `max` and `required` also hold when two people change the images of the same record at the same moment. The library counts the images and writes in one go : the second person waits for the first.

Example : the shop has no logo. Lea and Paul each choose one at the same moment. The record keeps a single logo, the last one chosen.

| What two people do at the same time | What happens |
|---|---|
| They each choose a logo | The last one chosen stays. The other leaves, as a logo replaced does |
| They each add a photo, and there is one place left | The second one receives `propertyFull` |
| They each remove a photo of a required property that has two | The second one receives `requiredProperty` |
| They change the order of the photos | The two changes are made one after the other |

For this, `MediaAttacher` receives a transaction, which reserves the collection of the links :

```php
$attacher = new MediaAttacher
(
    $links , $medias , $properties , 'medias' , $catalogues ,
    atomic : fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'shop_has_media' ] )
) ;
```

Never call `MediaAttacher` in a transaction that already reserves this collection : the second one would wait for the first, without end.

Without a transaction, the rules are checked just before writing, and two simultaneous actions may still both pass.

## Write and read

`MediaDocumentsController` writes the media with the rest of the record. A single request changes the name and the logo :

```http
PATCH /shops/12

{ "name" : "North shop" , "logo" : "1048576" }
```

`logo` is the key of the media, and `null` takes it out. When the media is refused, **nothing** is written, not even the name : the answer gives the reason (`reason`) and the field at fault (`property`).

One rare case is an exception : someone throws the media away while the record is being saved. The media is refused, with the same answer, but the rest of the record is already written. Read the record again after a refusal.

To show these media in the record, the ArangoDB model declares one relation by property :

```php
AQL::BINDS  => mediaRelationBinds() ,
AQL::EDGES  => [ 'logo' => mediaPropertyRelation( 'shopHasMedia' , 'logo' , '/medias' ) ] ,
AQL::FIELDS => mediaPropertyField( $fields , 'logo' , false ) ,
```

A record only shows the media its reader may read. For the others, the field is empty, without an error.

### Reading the media apart

The model of the shops may serve many other purposes : computations, imports, commands. To keep it from reading the logos, declare the relation in a **second model**, on the same collection, that knows the logos only. The controller reads the shops first, then their logos :

```php
new MediaDocumentsController( $container ,
[
    // …
    MediaRelation::HELD        => [ 'logo' => [ MediaRelation::ITSELF => 'model:shops:logos' ] ] ,
    MediaRelation::HELD_READER => MediaHeldReader::class ,
]) ;
```

- A list of fifty shops asks for one more reading by property, not fifty.
- The logo has its short form : its key, its type, its addresses and its copies.
- When the reading of the logos fails, the shops are served all the same, without a logo, and the error is written in the log.
- `MediaRelation::ITSELF` is the record itself. A path, such as `owner`, is a record it holds.
- A field read this way does not go in `MediaRelation::FIELDS`. It is written as the others are.

`MediaAttachmentsController` also gives routes of their own, `/shops/12/medias`, to add a photo to a gallery, move it or take it out. In the code, `MediaAttacher` does the same :

```php
$attacher->attach( $shops , '12' , 'photos' , '1048576' , author : 'lea' ) ;
```

### The images of a text

A page shows images in its text. Linking them to the page protects them: the media library knows they are used, and warns before throwing them away.

These links follow the text, and nobody sets them by hand. The application collects the keys of the images, has them checked, writes the page, then sets the links:

```php
$attacher->assertLinkable( $pages , 'about' , 'medias' , [ '1048576' , '1048577' ] , 'text' ) ;

// … the page is written …

$attacher->sync( $pages , 'about' , 'text' , [ 'medias' => [ '1048576' , '1048577' ] ] ) ;
```

- `assertLinkable()` writes nothing. When an image is refused, the page stays as it was, and the refusal gives the key of the image (`media`).
- Only the images **added** are checked. A page one of whose images is gone can still be corrected.
- `text` is the name of the source. The routes `/pages/about/medias` can neither move nor remove these links.

### Finding the records without a logo

Marie wants to add the logos that are missing. She filters the list of the shops :

```text
GET /shops?filter={"key":"logo","val":false}     the shops without a logo
GET /shops?filter={"key":"logo","val":true}      the others
```

A shop has a logo when its record shows one. A logo of the trash, or of a closed folder, does not count.

The application declares the filter in the model of the shops, with the collection of the links between the shops and the media :

```php
AQL::FILTERS =>
[
    'logo' => fn( array $init , array &$binds , string $docRef ) :string
        => mediaHeldCondition( 'shop_has_media' , 'logo' , $init , $docRef ) ,
]
```

`mediaHeldExpression()` gives the value only, `true` or `false`, for a facet that counts both.

> 🚨 The filter does not look at the rights on the catalogues. When some people see the shops without the right to read the catalogue of the logos, the filter still tells them which shops have a logo. Declare it only when everyone who reads the records reads that catalogue too.

## When a media leaves

The logo is replaced, or the shop is removed. What becomes of the former file ? `onRemove` says it :

| Value | Effect |
|---|---|
| `keep` | It stays in the media library. This is the default |
| `trash` | It goes to the trash |
| `purge` | It is erased at once. For a personal data, such as a profile photo |

A media only leaves when it was sent **for** this record, and when nothing else uses it. When in doubt, it stays.

## The photo of a person

`MediaPortraits` is a case of its own : everyone changes their own photo and sees those of the others, without any right on the catalogue of the photos.

```php
$portraits->replace( '12' , '/tmp/upload-7f3a' , 'lea' ) ;
$portraits->clear  ( '12' , 'lea' ) ;
```

A person without a photo may have one elsewhere, at their identity provider for example : a class that follows the interface `MediaPortraitFallback` gives its address.

**A record may show the photo of a person it is linked to.** For example, Paul has an account with a photo, and his record of colleague is stored elsewhere. The library does not know that the two go together : the application tells it, with a class that follows the interface `MediaPortraitOwners`.

```php
$portraits->show( $colleagues , $owners ) ; // each record gets the photo of its account
```

In a controller, these are two options of `MediaDocumentsController` : `MediaRelation::PORTRAITS` and `MediaRelation::PORTRAIT_OWNERS`. The photo is not copied : if Paul changes it, his record follows. A record without an account, or whose account has no photo, gets `null`.

## A record not everybody may know

`GET /medias/{id}/usages` tells where a media is used, to anyone who sees that media. The **name** of a record is given only to those who may read it, but its **key** is given to all. That is a problem when the key speaks for itself: a page still being prepared, `new-prices-2031`, uses an icon everybody sees.

The type of resource then names its guard, a class that implements the interface `MediaResourceGuard`:

```php
MediaResource::GUARD => PagesGuard::class ,
```

The guard receives the request and the keys of the pages, and answers those this person must not know. The link stays, because the media is used, but it no longer tells by what: `_from`, `resource.id` and `resource.name` are `null`.

The same rule applies to the media a property no longer takes (`/medias/properties/{id}/unadmitted`) and to the links that keep a media from changing catalogue. When the guard is missing or fails, nothing is answered.

## In the database

A link is an edge, from the record to the media, with the name of the property and the position. A **unique** index on `[ _from , _to , property ]` prevents linking the same media twice.

## See also

- Sources : [`MediaResource`](../../src/oihana/medias/MediaResource.php), [`MediaProperty`](../../src/oihana/medias/MediaProperty.php), [`MediaAttacher`](../../src/oihana/medias/MediaAttacher.php), [`MediaReleaser`](../../src/oihana/medias/MediaReleaser.php), [`MediaPortraits`](../../src/oihana/medias/MediaPortraits.php), [`MediaDocumentsController`](../../src/oihana/medias/controllers/MediaDocumentsController.php).
- [Catalogues](catalogues.md) · [Commands](commands.md) · [Contents](README.md)
