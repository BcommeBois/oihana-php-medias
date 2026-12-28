<?php

namespace oihana\medias\controllers\traits ;

use DI\DependencyException;
use DI\NotFoundException;
use InvalidArgumentException ;
use LogicException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;

use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\enums\Arango ;
use oihana\enums\Char ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\exceptions\http\HttpException ;
use oihana\exceptions\ValidationException ;
use oihana\medias\controllers\MediaAttachmentsController ;
use oihana\medias\enums\MediaFieldType ;
use oihana\medias\enums\MediaLinkField ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaRelation ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\MediaAttacher ;
use oihana\medias\MediaReleaser ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * Writes the media of a resource with the resource itself : its logo is chosen in the request that changes its name.
 *
 * A field of the payload of the type {@see MediaFieldType::MEDIA} takes the key of a media, or `null` to take it out. Its
 * name is the one of the property, of one media ({@see \oihana\medias\MediaProperty}).
 *
 * ```php
 * Arango::PAYLOAD =>
 * [
 *     HttpMethod::ALL =>
 *     [
 *         Schema::NAME => AQLType::STRING       ,
 *         Schema::LOGO => MediaFieldType::MEDIA ,
 *     ]
 * ]
 * ```
 *
 * ```http
 * PATCH /shops/12
 *
 * { "name" : "North shop" , "logo" : "1048576" }
 * ```
 *
 * - The media is checked first ({@see MediaAttacher::assertReplaceable()}) : when it is refused, nothing is written, not even
 *   the name. The answer gives the reason under `reason`, and the field under `property`.
 * - The resource is written, then its link, then the media that left follows the rule of its property
 *   ({@see MediaReleaser::release()}). The resource is read again after that, with its media.
 * - `PATCH` leaves a media it does not name. `PUT` writes the whole resource : a media it does not name is taken out. `POST`
 *   has nothing to take out.
 * - A media thrown away between its check and its link is refused with the same answer, its reason and its field ; the rest of
 *   the resource is written by then.
 * - A media the caller does not read ({@see MediaRelationTrait::mediaRelationCatalogues()}) is answered as one that does not
 *   exist.
 *
 * Whoever writes the resource may change its media : the right is the one of the route.
 *
 * {@see \oihana\medias\controllers\MediaDocumentsController} is a documents controller that uses it. Another controller
 * does so itself :
 *
 * ```php
 * class ShopsController extends DocumentsController
 * {
 *     public function __construct( Container $container , array $init = [] )
 *     {
 *         parent::__construct( $container , $init ) ;
 *         $this->initializeMediaWrites( $container , $init ) ;
 *     }
 *
 *     use MediaPropertyWriteTrait ;
 *
 *     protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) :void
 *     {
 *         parent::afterModelCall( $request , $init , $result ) ;
 *         $this->writeMediaProperties( $request , $init , $result ) ;
 *         $this->presentMediaRelations( $result ) ;
 *     }
 *
 *     protected function beforeModelCall( ?Request $request , array &$init ) :void
 *     {
 *         parent::beforeModelCall( $request , $init ) ;
 *         $this->bindMediaRelations( $request , $init ) ;
 *     }
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\controllers\traits
 */
trait MediaPropertyWriteTrait
{
    use MediaAccountTrait  ,
        MediaRelationTrait ;

    /**
     * What is answered to a value that is neither a key nor null.
     */
    public const string MEDIA_RULE = 'The field "%s" takes the key of a media, or null to take it out.' ;

    /**
     * The links between the resources and the media ; null when the controller writes no media.
     */
    protected ?MediaAttacher $mediaAttacher = null ;

    /**
     * The refusal of a media once the resource is written, about to be answered : its sentence, and what the answer adds to
     * it ; null when there is none.
     *
     * @var array{ details: string , options: array<string, mixed> }|null
     */
    private ?array $mediaRefusal = null ;

    /**
     * What becomes of a media that leaves its resource ; null keeps every media.
     */
    protected ?MediaReleaser $mediaReleaser = null ;

    /**
     * The type of the resource ; null when the controller writes no media.
     */
    protected ?MediaResource $mediaResource = null ;

    /**
     * Answers a failure ; that of a media refused once the resource is written has its reason and its property, as when it is
     * refused before.
     *
     * The refusal leaves the call of the model by an exception, of which the controller answers the status and the sentence
     * alone. The controller is shared : the refusal is forgotten by the first failure, and only the one that repeats its
     * sentence takes what it carries.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param string|int|null      $code     The status.
     * @param string|null          $details  The sentence.
     * @param array<string, mixed> $options  What the answer adds.
     * @param string|null          $accept   The format the caller accepts.
     *
     * @return Response|null
     */
    public function fail
    (
        ?Request        $request        ,
        ?Response       $response       ,
        string|int|null $code    = 400  ,
        ?string         $details = null ,
        array           $options = []   ,
        ?string         $accept  = null
    )
    :?Response
    {
        $refusal            = $this->mediaRefusal ;
        $this->mediaRefusal = null ;

        if ( $refusal !== null && $refusal[ Output::DETAILS ] === $details )
        {
            $options = [ ...$refusal[ Output::OPTIONS ] , ...$options ] ;
        }

        return parent::fail( $request , $response , $code , $details , $options , $accept ) ;
    }

    /**
     * Checks the media the request names, then prepares the rest of the document as before.
     *
     * The media are left out of the document : they are carried by the relations of the write, up to
     * {@see writeMediaProperties()}. The model ignores their type.
     *
     * @param Request|null $request The request.
     * @param Response|null $response The response.
     * @param string|null $method The method of the request.
     * @param array<mixed> $init The options of the write ; the arguments of the route under `args`, but for `POST`.
     * @param array<mixed> $relations The relations of the write (by reference).
     * @param mixed $payload The document to write (by reference).
     * @param mixed $failure The answer, when it is refused (by reference).
     *
     * @return bool Whether the document can be written.
     *
     * @throws BindException
     * @throws CasbinException
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function prepareWritePayload
    (
        ?Request  $request    ,
        ?Response $response   ,
        ?string   $method     ,
        array     $init       ,
        array     &$relations ,
        mixed     &$payload   ,
        mixed     &$failure = null
    )
    :bool
    {
        [ $fields , $definitions ] = $this->mediaFields( $method , $init ) ;

        if ( $fields === [] )
        {
            return parent::prepareWritePayload( $request , $response , $method , $init , $relations , $payload , $failure ) ;
        }

        $args   = $init[ Arango::ARGS ] ?? null ;
        $id     = is_array( $args ) ? ( $args[ Schema::ID ] ?? null ) : null ;
        $id     = is_string( $id ) || is_int( $id ) ? (string) $id : null ;
        $body   = $request?->getParsedBody() ;
        $body   = is_array( $body ) || is_object( $body ) ? (array) $body : [] ;
        $medias = [] ;

        foreach ( $fields as $property => $name )
        {
            $named = array_key_exists( $name , $body ) ;

            if ( !$named && $method !== HttpMethod::PUT )
            {
                continue ;
            }

            $media = $named ? $body[ $name ] : null ;

            if ( $media !== null && !is_int( $media ) && ( !is_string( $media ) || $media === '' ) )
            {
                $failure = $this->fail
                (
                    $request ,
                    $response ,
                    HttpStatusCode::UNPROCESSABLE_ENTITY ,
                    sprintf( self::MEDIA_RULE , $name ) ,
                    [ MediaLinkField::PROPERTY => $property ]
                ) ;

                return false ;
            }

            $media = $media === null ? null : (string) $media ;

            try
            {
                [ $attacher , $resource ] = $this->mediaLinks() ;

                $attacher->assertReplaceable( $resource , $id , $property , $media , catalogues : $this->mediaRelationCatalogues( $request ) ) ;
            }
            catch ( MediaRejectedException $rejection )
            {
                $failure = $this->rejectMedia( $request , $response , $property , $rejection ) ;

                return false ;
            }

            $medias[ $property ] = [ Arango::TYPE => MediaFieldType::MEDIA , Arango::VALUE => $media ] ;
        }

        if ( !parent::prepareWritePayload( $request , $response , $method , [ ...$init , Arango::PAYLOAD => $definitions ] , $relations , $payload , $failure ) )
        {
            return false ;
        }

        $relations = [ ...$relations , ...$medias ] ;

        return true ;
    }

    /**
     * Sets how the media of the resource are read ({@see initializeMediaRelations()}) and written :
     * {@see MediaRelation::ATTACHER}, {@see MediaRelation::RESOURCE} — the type of the resource, or its key in
     * {@see MediaRelation::RESOURCES} — and, optional, {@see MediaRelation::RELEASER}. The person who writes is read with the
     * options of {@see MediaAccountTrait}.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException   If the links or the type of the resource are missing, or the media cannot be read.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeMediaWrites( Container $container , array $init ) :static
    {
        $this->initializeMediaRelations( $container , $init )
             ->initializeAccounts( $container , $init ) ;

        $attacher  = resolveDependency( $init[ MediaRelation::ATTACHER  ] ?? null , $container ) ;
        $releaser  = resolveDependency( $init[ MediaRelation::RELEASER  ] ?? null , $container ) ;
        $resources = resolveDependency( $init[ MediaRelation::RESOURCES ] ?? null , $container ) ;
        $resource  = $init[ MediaRelation::RESOURCE ] ?? null ;

        if ( !$attacher instanceof MediaAttacher )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s writes media : it needs their links, as an instance or a service of the container.' , static::class ) ) ;
        }

        if ( !$resource instanceof MediaResource )
        {
            $resource = $resources instanceof MediaResources && is_string( $resource ) ? $resources->get( $resource ) : null ;
        }

        if ( !$resource instanceof MediaResource )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s writes media : it needs a type of resource declared in the register.' , static::class ) ) ;
        }

        $this->mediaAttacher = $attacher ;
        $this->mediaReleaser = $releaser instanceof MediaReleaser ? $releaser : null ;
        $this->mediaResource = $resource ;

        return $this ;
    }

    /**
     * Links the media the request named to the resource just written, or takes them out.
     *
     * Asked after every call of the model : only a write that carries media does something, and only when it wrote the resource.
     *
     * @param Request|null $request The request.
     * @param array<mixed> $init    The options given to the model.
     * @param mixed        $result  What the model returned.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws HttpException              When a media is refused now, though it was not a moment ago : thrown away meanwhile.
     *                                    The rest of the resource is written, and the answer says why ({@see fail()}).
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function writeMediaProperties( ?Request $request , array $init , mixed $result ) :void
    {
        $property = Char::EMPTY ;

        try
        {
            $this->linkMedias( $request , $init , $result , $property ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->mediaRefusal =
            [
                Output::DETAILS => $rejection->getMessage() ,
                Output::OPTIONS => self::mediaRejectionOptions( $property , $rejection ) ,
            ] ;

            throw new HttpException( $rejection->getMessage() , self::mediaRejectionStatus( $rejection ) , $rejection ) ;
        }
    }

    /**
     * Whether the definition of a field, or its type alone, is the one of a media.
     */
    private static function isMediaField( mixed $definition ) :bool
    {
        return ( is_array( $definition ) ? ( $definition[ Arango::TYPE ] ?? null ) : $definition ) === MediaFieldType::MEDIA ;
    }

    /**
     * Links the media the request named to the resource just written, or takes them out ({@see writeMediaProperties()}).
     *
     * @param Request|null $request  The request.
     * @param array<mixed> $init     The options given to the model.
     * @param mixed        $result   What the model returned.
     * @param string       $property The property being written, the one at fault when a media is refused (by reference).
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws MediaRejectedException      When a media is refused now, though it was not a moment ago.
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function linkMedias( ?Request $request , array $init , mixed $result , string &$property = Char::EMPTY ) :void
    {
        $id        = is_object( $result ) ? ( $result->{ Schema::_KEY } ?? null ) : null ;
        $relations = $init[ Arango::RELATIONS ] ?? null ;
        $medias    = array_filter( is_array( $relations ) ? $relations : [] , self::isMediaField( ... ) ) ;

        if ( $medias === [] || !is_string( $id ) )
        {
            return ;
        }

        [ $attacher , $resource ] = $this->mediaLinks() ;

        $account = $this->account( $request ) ;
        $leaving = [] ;

        try
        {
            foreach ( $medias as $name => $options )
            {
                $property = (string) $name ;
                $media    = is_array( $options ) ? ( $options[ Arango::VALUE ] ?? null ) : null ;
                $removed  = [] ;

                if ( is_string( $media ) )
                {
                    $attacher->replace( $resource , $id , $property , $media , author : $account , removed : $removed ) ;
                }
                else
                {
                    $removed = $attacher->clear( $resource , $id , $property ) ;
                }

                $leaving = [ ...$leaving , ...$removed ] ;
            }
        }
        finally
        {
            if ( $leaving !== [] )
            {
                $this->mediaReleaser?->release( $leaving , $account ) ;
            }
        }
    }

    /**
     * Returns the fields of a payload that take a media, and the payload without them.
     *
     * @param array<mixed> $init The options of the write.
     *
     * @return array{ array<string, string> , mixed } The name each field has in the request, by property ; the payload.
     */
    private function mediaFields( ?string $method , array $init ) :array
    {
        $payload = $init[ Arango::PAYLOAD ] ?? $this->payload ;
        $fields  = [] ;

        if ( !is_array( $payload ) )
        {
            return [ $fields , $payload ] ;
        }

        foreach ( [ HttpMethod::ALL , (string) $method ] as $verb )
        {
            $definitions = $payload[ $verb ] ?? null ;

            if ( !is_array( $definitions ) )
            {
                continue ;
            }

            foreach ( array_filter( $definitions , self::isMediaField( ... ) ) as $property => $definition )
            {
                $name = is_array( $definition ) ? ( $definition[ Arango::NAME ] ?? null ) : null ;

                $fields[ (string) $property ] = is_string( $name ) ? $name : (string) $property ;

                unset( $definitions[ $property ] ) ;
            }

            $payload[ $verb ] = $definitions ;
        }

        return [ $fields , $payload ] ;
    }

    /**
     * Returns the links and the type of the resource.
     *
     * @return array{ MediaAttacher , MediaResource }
     *
     * @throws LogicException When {@see initializeMediaWrites()} was not called.
     */
    private function mediaLinks() :array
    {
        if ( $this->mediaAttacher === null || $this->mediaResource === null )
        {
            throw new LogicException( sprintf( 'The controller %s has a media in its payload, and was not given what writes it.' , static::class ) ) ;
        }

        return [ $this->mediaAttacher , $this->mediaResource ] ;
    }

    /**
     * What the answer to a media a property refuses adds to its sentence : the reason, the property, and what details the
     * refusal.
     *
     * @return array<string, mixed>
     */
    private static function mediaRejectionOptions( string $property , MediaRejectedException $rejection ) :array
    {
        return [ Output::REASON => $rejection->reason , MediaLinkField::PROPERTY => $property , ...$rejection->details ] ;
    }

    /**
     * The status of a refusal. A media or a property that is not there is a fault of the request, not of its address : `422`,
     * for a `404` says that the resource does not exist.
     */
    private static function mediaRejectionStatus( MediaRejectedException $rejection ) :int
    {
        return match( $rejection->reason )
        {
            MediaRejection::UNKNOWN_MEDIA ,
            MediaRejection::UNKNOWN_PROPERTY => HttpStatusCode::UNPROCESSABLE_ENTITY ,
            default                          => MediaAttachmentsController::REJECTION_STATUS[ $rejection->reason ] ?? HttpStatusCode::UNPROCESSABLE_ENTITY ,
        } ;
    }

    /**
     * Answers a media a property refuses ({@see mediaRejectionOptions()}).
     */
    private function rejectMedia( ?Request $request , ?Response $response , string $property , MediaRejectedException $rejection ) :mixed
    {
        return $this->fail
        (
            $request ,
            $response ,
            self::mediaRejectionStatus( $rejection ) ,
            $rejection->getMessage() ,
            self::mediaRejectionOptions( $property , $rejection )
        ) ;
    }
}
