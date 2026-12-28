<?php

namespace oihana\medias\controllers ;

use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\controllers\DocumentsController ;
use oihana\exceptions\BindException ;
use oihana\exceptions\http\HttpException ;
use oihana\exceptions\ValidationException ;
use oihana\medias\controllers\traits\MediaHeldTrait ;
use oihana\medias\controllers\traits\MediaPortraitTrait ;
use oihana\medias\controllers\traits\MediaPropertyWriteTrait ;
use oihana\medias\enums\MediaRelation ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * Serves the documents of a collection with their media : an icon, a logo. Each is shown in the record, and chosen in the
 * request that changes the document, by its key ({@see MediaPropertyWriteTrait}).
 *
 * ```php
 * new MediaDocumentsController( $container ,
 * [
 *     Arango::MODEL   => Models::SHOPS ,
 *     Arango::PAYLOAD => [ HttpMethod::ALL => [ Schema::NAME => AQLType::STRING , Schema::LOGO => MediaFieldType::MEDIA ] ] ,
 *
 *     MediaRelation::ATTACHER   => MediaAttacher::class  ,
 *     MediaRelation::CATALOGUES => Catalogues::class     ,
 *     MediaRelation::FIELDS     => [ Schema::LOGO ]      ,
 *     MediaRelation::OBJECT     => '/medias'             ,
 *     MediaRelation::RELEASER   => MediaReleaser::class  ,
 *     MediaRelation::RESOURCE   => 'shops'               ,
 *     MediaRelation::RESOURCES  => MediaResources::class ,
 * ]) ;
 * ```
 *
 * Without {@see MediaRelation::RESOURCE}, it is the generic {@see DocumentsController} : a controller with rules of its own
 * extends it, and its definition says whether its documents have media. {@see MediaRelation::HELD} works with or without it :
 * the media of the records a document holds, or of the document itself, read apart ({@see MediaHeldTrait}) — a media written
 * with the document is then named there, and not in {@see MediaRelation::FIELDS}. So does {@see MediaRelation::PORTRAITS} :
 * the documents are persons, or records linked to a person, shown with their photo ({@see MediaPortraitTrait}).
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\controllers
 */
class MediaDocumentsController extends DocumentsController
{
    /**
     * Creates a new MediaDocumentsController instance.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The keys of {@see DocumentsController} and, for documents with media, those of
     *                                        {@see MediaRelation}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeMediaHeld     ( $container , $init )
             ->initializeMediaPortraits( $container , $init ) ;

        if ( isset( $init[ MediaRelation::RESOURCE ] ) )
        {
            $this->initializeMediaWrites( $container , $init ) ;
        }
    }

    use MediaHeldTrait          ,
        MediaPortraitTrait      ,
        MediaPropertyWriteTrait ;

    /**
     * Links the media the request names, then gives those of the result their copies, and the persons their photo.
     *
     * @param Request|null $request The request.
     * @param array<mixed> $init    The options given to the model (by reference).
     * @param mixed        $result  What the model returned (by reference).
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws HttpException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) :void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        if ( $this->mediaResource !== null )
        {
            $this->writeMediaProperties( $request , $init , $result ) ;
            $this->presentMediaRelations( $result ) ;
        }

        $this->showMediaHeld( $request , $result ) ;
        $this->showMediaPortraits( $result ) ;
    }

    /**
     * Tells the model which catalogues the caller reads : a media of another one is not shown.
     *
     * @param Request|null         $request The request.
     * @param array<string, mixed> $init    The options given to the model (by reference).
     *
     * @return void
     *
     * @throws CasbinException
     */
    protected function beforeModelCall( ?Request $request , array &$init ) :void
    {
        parent::beforeModelCall( $request , $init ) ;

        if ( $this->mediaResource !== null )
        {
            $this->bindMediaRelations( $request , $init ) ;
        }
    }
}
