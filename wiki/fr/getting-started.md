# Démarrage

![Langue](https://img.shields.io/badge/langue-Français-blue)

Cette page monte une médiathèque complète dans un seul fichier : un catalogue d'affiches, un stockage sur le disque, une base ArangoDB, et quatre routes. À la fin, vous envoyez une image et vous lisez sa copie réduite.

## Ce qu'il faut

- PHP 8.4 ou plus récent, avec les extensions `intl`, `mbstring`, `memcached`, `posix`, `zip` et `zlib` ;
- l'extension `imagick`, dès qu'un catalogue prend des images ;
- un serveur [ArangoDB](https://arangodb.com/) ;
- [Slim](https://www.slimframework.com/) pour les routes, et [PHP-DI](https://php-di.org/) pour les services.

La bibliothèque n'a pas encore de version numérotée. Le projet doit donc accepter les versions de développement :

```bash
composer config minimum-stability dev
```

```bash
composer config prefer-stable true
```

```bash
composer require oihana/php-medias slim/slim slim/psr7
```

Pour essayer sans rien installer d'autre, une base jetable suffit :

```bash
docker run --rm -e ARANGO_NO_AUTH=1 -p 127.0.0.1:8529:8529 arangodb/arangodb:3.12.4
```

## Les quatre pièces

| Pièce | Classe | Ce qu'elle fait |
|---|---|---|
| Le catalogue | `Catalogue`, dans le registre `Catalogues` | Il dit ce qu'il accepte : les types, le poids, les tailles des copies |
| Le stockage | `Storages` | Il dit où les fichiers sont rangés |
| Le modèle | `Documents`, de `oihana/php-arango` | Il lit et écrit la fiche de chaque média |
| Le contrôleur | `MediasController` | Il répond aux routes, et vérifie les droits |

## Le fichier complet

Créez deux dossiers à côté du fichier, `files` pour les originaux et `copies` pour les copies réduites, puis enregistrez ceci sous le nom `index.php` :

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

Deux points méritent une explication :

- **Les droits.** Rien n'est ouvert par défaut. Ici, Léa reçoit deux droits sur le catalogue `posters` : le lire (`catalogue.posters`) et y envoyer un fichier (`upload.posters`). Voir [Sécurité et droits](security.md).
- **La personne qui appelle.** L'avant-dernière instruction dit que c'est toujours Léa. Dans une vraie application, c'est le contrôle de la connexion qui place cette information dans la requête.

## Essayer

```bash
mkdir files copies
```

```bash
php -S localhost:8080 index.php
```

Envoyez une image :

```bash
curl -F file=@fair.png -F catalogue=posters -F 'name=Spring fair' http://localhost:8080/medias
```

La réponse est `201`, avec la fiche du média. En voici l'essentiel :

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

La copie `thumb` est fabriquée la première fois que quelqu'un la demande :

```bash
curl -o thumb.webp 'http://localhost:8080/medias/185/content?size=thumb'
```

Envoyez maintenant un PDF : le catalogue ne prend que des images, et la réponse dit pourquoi elle refuse.

```json
{
    "status"  : "error" ,
    "code"    : 415 ,
    "message" : "Unsupported Media Type" ,
    "reason"  : "typeNotAllowed" ,
    "details" : "The catalogue \"posters\" does not take the type \"application/pdf\"."
}
```

`reason` est un mot stable, fait pour le code qui appelle. `details` est une phrase, faite pour le développeur.

## Ensuite

- [Catalogues](catalogues.md) — toutes les règles d'un catalogue.
- [Stockages](storages.md) — les fichiers, la place, les copies.
- [Dossiers et corbeille](folders.md) — ranger, déplacer, jeter.
- [Commandes](commands.md) — le même catalogue, tenu dans la base au lieu du code.
