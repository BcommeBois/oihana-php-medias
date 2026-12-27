# Essais

![Langue](https://img.shields.io/badge/langue-Français-blue)

## Lancer les essais de la bibliothèque

```bash
composer install
```

```bash
composer test
```

Les essais ne demandent ni base de données, ni réseau, ni antivirus. Ils demandent en revanche les extensions `imagick` et `pcntl`.

| Commande | Ce qu'elle fait |
|---|---|
| `composer test` | Tous les essais, en mode strict : un avertissement ou un essai sauté fait échouer la suite |
| `composer phpstan` | L'analyse du code, au niveau le plus sévère |
| `composer coverage` | Les essais et leur couverture (demande Xdebug ou PCOV) |
| `composer coverage:md` | La même chose, avec un résumé lisible : `build/coverage/COVERAGE.md` |
| `composer wiki:links` | La vérification des liens de ce wiki |

## Essayer ses propres catalogues

Un catalogue est un objet simple. Une application peut vérifier ses règles sans rien démarrer :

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

## Essayer un envoi

`MediaRecorder` ne connaît le modèle que par deux interfaces de `oihana/php-models`, `InsertModel` et `ListModel`. Une classe de quelques lignes, qui garde les fiches dans un tableau, remplace donc la base. Les essais de la bibliothèque en utilisent une : [`MediaRecordsModel`](../../tests/oihana/medias/MediaRecordsModel.php).

Le stockage est un dossier temporaire :

```php
use oihana\files\storage\DiskStorage ;
use oihana\medias\Storages ;

$storages = new Storages( [ 'disk' => new DiskStorage( $directory ) ] ) ;
```

L'horloge se donne aussi au constructeur : un essai peut ainsi vérifier la fin d'un partage sans attendre.

## Voir aussi

- [Contribuer](../../CONTRIBUTING.md) · [Démarrage](getting-started.md) · [Sommaire](README.md)
