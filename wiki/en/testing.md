# Tests

![Language](https://img.shields.io/badge/language-English-blue)

## Running the tests of the library

```bash
composer install
```

```bash
composer test
```

The tests need neither a database, nor a network, nor an antivirus. They do need the extensions `imagick` and `pcntl`.

| Command | What it does |
|---|---|
| `composer test` | Every test, in strict mode : a warning or a skipped test fails the suite |
| `composer phpstan` | The analysis of the code, at the strictest level |
| `composer coverage` | The tests and their coverage (needs Xdebug or PCOV) |
| `composer coverage:md` | The same, with a readable summary : `build/coverage/COVERAGE.md` |
| `composer wiki:links` | The check of the links of this wiki |

## Testing your own catalogues

A catalogue is a plain object. An application may check its rules without starting anything :

```php
use oihana\medias\Catalogue ;
use oihana\medias\enums\MediaConfig ;
use PHPUnit\Framework\TestCase ;

final class PostersTest extends TestCase
{
    public function testTheCatalogueTakesImagesOnly() :void
    {
        $posters = Catalogue::fromArray
        ([
            MediaConfig::KEY        => 'posters' ,
            MediaConfig::MIME_TYPES => [ 'image/*' ] ,
            MediaConfig::MAX_BYTES  => 10485760 ,
            MediaConfig::MAX_PIXELS => 40000000 ,
        ]) ;

        $this->assertTrue ( $posters->admits( 'image/webp'    ) ) ;
        $this->assertFalse( $posters->admits( 'image/svg+xml' ) ) ;
    }
}
```

## Testing a sending

`MediaRecorder` knows the model through two interfaces of `oihana/php-models` only, `InsertModel` and `ListModel`. A class of a few lines, which keeps the records in an array, therefore stands in for the database. The tests of the library use one : [`MediaRecordsModel`](../../tests/oihana/medias/MediaRecordsModel.php).

The storage is a temporary directory :

```php
use oihana\files\storage\DiskStorage ;
use oihana\medias\Storages ;

$storages = new Storages( [ 'disk' => new DiskStorage( $directory ) ] ) ;
```

The clock is given to the constructor too : a test may thus check the end of a share without waiting.

## See also

- [Contributing](../../CONTRIBUTING.md) · [Getting started](getting-started.md) · [Contents](README.md)
