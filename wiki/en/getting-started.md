# Getting started

![Language](https://img.shields.io/badge/language-English-blue)

This page builds a whole media library in a single file : a catalogue of posters, a storage on the disk, an ArangoDB database and four routes. At the end, you send an image and read its smaller copy.

## What you need

- PHP 8.4 or later, with the extensions `intl`, `mbstring`, `memcached`, `posix`, `zip` and `zlib` ;
- the extension `imagick`, as soon as a catalogue takes images ;
- an [ArangoDB](https://arangodb.com/) server ;
- [Slim](https://www.slimframework.com/) for the routes, and [PHP-DI](https://php-di.org/) for the services.

The library has no numbered version yet. The project must therefore accept development versions :

```bash
composer config minimum-stability dev
```

```bash
composer config prefer-stable true
```

```bash
composer require oihana/php-medias slim/slim slim/psr7
```

To try it without installing anything else, a throwaway database is enough :

```bash
docker run --rm -e ARANGO_NO_AUTH=1 -p 127.0.0.1:8529:8529 arangodb/arangodb:3.12.4
```

## The four parts

| Part | Class | What it does |
|---|---|---|
| The catalogue | `Catalogue`, in the register `Catalogues` | It says what it takes : the types, the weight, the sizes of the copies |
| The storage | `Storages` | It says where the files are kept |
| The model | `Documents`, from `oihana/php-arango` | It reads and writes the record of each media |
| The controller | `MediasController` | It answers the routes, and checks the rights |

## The whole file

Make two directories next to the file, `files` for the originals and `copies` for the smaller copies, then save this as `index.php` :

```php
<?php

require __DIR__ . '/vendor/autoload.php' ;

use Casbin\Enforcer ;
use Casbin\Model\Model ;

use DI\Container ;

use oihana\arango\db\ArangoDB ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\auth\casbin\CapabilityEnforcer ;
use oihana\auth\enums\Capability ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\http\RequestAttribute ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\controllers\MediasController ;
use oihana\medias\enums\MediaConfig ;
use oihana\medias\MediaCopier ;
use oihana\medias\MediaRecorder ;
use oihana\medias\Storages ;

use Slim\App ;
use Slim\Factory\AppFactory ;
use Slim\Interfaces\RouteParserInterface ;

use xyz\oihana\schema\medias\MediaObject ;

use function oihana\medias\helpers\mediaAccountJoins ;
use function oihana\medias\helpers\mediaFields ;
use function oihana\medias\helpers\mediaFolderJoins ;

$slim = AppFactory::create() ;

$container = new Container
([
    App::class                  => $slim ,
    RouteParserInterface::class => $slim->getRouteCollector()->getRouteParser() ,
    ControllerParam::BASE_URL   => 'http://localhost:8080' ,

    'arango' => fn() => new ArangoDB( [ 'endpoint' => 'tcp://127.0.0.1:8529' , 'database' => '_system' , 'user' => 'root' , 'password' => '' ] ) ,

    'medias' => fn( Container $container ) => new Documents( $container ,
    [
        AQL::DATABASE   => 'arango' ,
        AQL::COLLECTION => 'medias' ,
        AQL::SCHEMA     => MediaObject::class ,
        AQL::FIELDS     => mediaFields( '/medias' ) ,
        AQL::JOINS      => [ ...mediaAccountJoins( 'users' , 'services' ) , ...mediaFolderJoins( 'folders' ) ] ,
    ]) ,
    'users'    => fn( Container $container ) => new Documents( $container , [ AQL::DATABASE => 'arango' , AQL::COLLECTION => 'users'          ] ) ,
    'services' => fn( Container $container ) => new Documents( $container , [ AQL::DATABASE => 'arango' , AQL::COLLECTION => 'services'       ] ) ,
    'folders'  => fn( Container $container ) => new Documents( $container , [ AQL::DATABASE => 'arango' , AQL::COLLECTION => 'medias_folders' ] ) ,

    Storages::class => fn() => Storages::fromConfig
    ([
        MediaConfig::STORAGES =>
        [
            [ MediaConfig::KEY => 'disk' , MediaConfig::DRIVER => 'disk' , MediaConfig::ROOT => __DIR__ . '/files' , MediaConfig::CACHE => __DIR__ . '/copies' ] ,
        ] ,
    ]) ,

    Catalogues::class => fn() => new Catalogues
    ([
        Catalogue::fromArray
        ([
            MediaConfig::KEY        => 'posters' ,
            MediaConfig::NAME       => 'Posters' ,
            MediaConfig::MIME_TYPES => [ 'image/*' ] ,
            MediaConfig::MAX_BYTES  => 10485760 ,
            MediaConfig::MAX_PIXELS => 40000000 ,
            MediaConfig::SIZES      => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 160 , MediaConfig::HEIGHT => 160 , MediaConfig::FIT => 'cover' ] ] ,
        ]) ,
    ]) ,

    MediaRecorder::class => fn( Container $container ) => new MediaRecorder( $container->get( Catalogues::class ) , $container->get( Storages::class ) , $container->get( 'medias' ) ) ,
    MediaCopier::class   => fn( Container $container ) => new MediaCopier  ( $container->get( Catalogues::class ) , $container->get( Storages::class ) , $container->get( 'medias' ) ) ,

    CapabilityEnforcerInterface::class => function()
    {
        $model = Model::newModelFromString( <<<'CONF'
            [request_definition]
            r = sub, dom, obj, act
            [policy_definition]
            p = sub, dom, obj, act, eft
            [policy_effect]
            e = some(where (p.eft == allow)) && !some(where (p.eft == deny))
            [matchers]
            m = r.sub == p.sub && r.dom == p.dom && r.obj == p.obj && r.act == p.act
            CONF ) ;

        $casbin = new Enforcer( $model ) ;

        $casbin->addPolicy( 'lea' , 'api' , '/medias' , 'PARAM:catalogue.posters' , 'allow' ) ;
        $casbin->addPolicy( 'lea' , 'api' , '/medias' , 'PARAM:upload.posters'    , 'allow' ) ;

        return new CapabilityEnforcer( $casbin , 'api' ) ;
    } ,

    MediasController::class => fn( Container $container ) => new MediasController( $container ,
    [
        Arango::MODEL                 => 'medias' ,
        ControllerParam::CAPABILITIES => [ Capability::OBJECT => '/medias' ] ,
        MediasController::CATALOGUES  => Catalogues::class ,
        MediasController::COPIER      => MediaCopier::class ,
        MediasController::RECORDER    => MediaRecorder::class ,
        MediasController::STORAGES    => Storages::class ,
    ]) ,
]) ;

$run = fn( string $method ) => fn( $request , $response , array $args ) => $container->get( MediasController::class )->{ $method }( $request , $response , $args ) ;

$slim->get ( '/medias'              , $run( 'list'    ) ) ;
$slim->post( '/medias'              , $run( 'post'    ) ) ;
$slim->get ( '/medias/{id}'         , $run( 'get'     ) ) ;
$slim->get ( '/medias/{id}/content' , $run( 'content' ) ) ;

$slim->add( fn( $request , $handler ) => $handler->handle( $request->withAttribute( RequestAttribute::USER_ID , 'lea' ) ) ) ;

$slim->run() ;
```

Two points deserve a word :

- **The rights.** Nothing is open by default. Here, Lea receives two rights on the catalogue `posters` : to read it (`catalogue.posters`) and to send a file into it (`upload.posters`). See [Security and rights](security.md).
- **The person who calls.** The last but one statement says that it is always Lea. In a real application, the check of the sign-in puts this information in the request.

## Try it

```bash
mkdir files copies
```

```bash
php -S localhost:8080 index.php
```

Send an image :

```bash
curl -F file=@fair.png -F catalogue=posters -F 'name=Spring fair' http://localhost:8080/medias
```

The answer is `201`, with the record of the media. Here is the main part of it :

```json
{
    "status" : "success" ,
    "result" :
    {
        "_key"           : "185" ,
        "name"           : "Spring fair" ,
        "additionalType" : "https://schema.oihana.xyz/ImageObject" ,
        "catalogue"      : "posters" ,
        "encodingFormat" : "image/png" ,
        "contentSize"    : 170 ,
        "width"          : 400 ,
        "height"         : 300 ,
        "contentUrl"     : "http://localhost:8080/medias/185/content" ,
        "thumbnail"      :
        [
            { "name" : "thumb" , "width" : 160 , "height" : 160 , "contentUrl" : "http://localhost:8080/medias/185/content?size=thumb&v=6c6c01cf3f66cd43" }
        ]
    }
}
```

The copy `thumb` is made the first time someone asks for it :

```bash
curl -o thumb.webp 'http://localhost:8080/medias/185/content?size=thumb'
```

Now send a PDF : the catalogue only takes images, and the answer says why it refuses.

```json
{
    "status"  : "error" ,
    "code"    : 415 ,
    "message" : "Unsupported Media Type" ,
    "reason"  : "typeNotAllowed" ,
    "details" : "The catalogue \"posters\" does not take the type \"application/pdf\"."
}
```

`reason` is a stable word, made for the code that calls. `details` is a sentence, made for the developer.

## Next

- [Catalogues](catalogues.md) — every rule of a catalogue.
- [Storages](storages.md) — the files, the room, the copies.
- [Folders and trash](folders.md) — file, move, throw away.
- [Commands](commands.md) — the same catalogue, kept in the database instead of the code.
