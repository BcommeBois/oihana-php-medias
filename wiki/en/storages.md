# Storages

![Language](https://img.shields.io/badge/language-English-blue)

A **storage** is the place where the files are kept. A media library has at least one, and each catalogue may choose its own.

## An example

```toml
[[medias.storages]]
key            = "disk"
driver         = "disk"
root           = "/srv/library/files"
cache          = "/srv/library/copies"
minFreeBytes   = 10737418240 # 10 GiB
alertFreeBytes = 26843545600 # 25 GiB
```

```php
use oihana\medias\Storages ;

$storages = Storages::fromConfig( $config[ 'medias' ] ) ;
```

| Key | Purpose |
|---|---|
| `key` | The identifier, which the catalogues name in `storage` |
| `driver` | The kind of storage. `disk` is the only one the configuration knows |
| `root` | The directory of the originals |
| `cache` | The directory of the smaller copies. Without it, the catalogues of this storage make no copy |
| `minFreeBytes` | The room to keep free : a file that would bring it lower is refused (`507`) |
| `alertFreeBytes` | The room under which the [doctor](commands.md#the-doctor) raises an alert |

When there is only one storage, a catalogue does not need to name it.

## How the files are kept

A file is kept under its SHA-256 hash, not under its name. Two consequences :

- **the same file sent twice takes its room only once** : two records may share a file ;
- **a file is only erased with its last record**, when the trash is purged.

The originals and the copies live in two separate directories, because they are not worth the same. A lost copy is made again by itself ; a lost original is lost for good. The directory `root` must therefore be backed up, the directory `cache` need not be.

## The copies

`MediaCopier` makes the copies at the sizes of the catalogue, upright, never enlarged, and without the information of the photo. The reader receives the first format of the catalogue that their browser accepts.

```http
GET /medias/42/content?size=thumb
```

A media that is not an image may have copies too : an image sent with a PDF or a video (`thumbnail`) serves as its cover, and receives the same sizes.

## Keeping the storages in the database

`MediaStorages` writes the storages as documents, and `Storages::fromDocuments()` reads them. The [command of the storages](commands.md) makes them, moves the files from one to another, and first checks that everything will fit :

```bash
bin/console.php command:medias:storages create archive --driver disk --root /srv/library/archive
```

```bash
bin/console.php command:medias:storages move disk --to archive --catalogue posters
```

Without `--yes`, the move is only told.

## Another kind of storage

The disk is not an obligation. An object storage, for example, is a class of the application that follows the interface `oihana\files\storage\Storage`, given to the constructor :

```php
use oihana\medias\Storages ;

$storages = new Storages( [ 'bucket' => $bucket ] ) ;
```

## See also

- Sources : [`Storages`](../../src/oihana/medias/Storages.php), [`MediaStorages`](../../src/oihana/medias/MediaStorages.php), [`MediaStorageMover`](../../src/oihana/medias/MediaStorageMover.php), [`MediaCopier`](../../src/oihana/medias/MediaCopier.php).
- [Catalogues](catalogues.md) · [Commands](commands.md) · [Contents](README.md)
