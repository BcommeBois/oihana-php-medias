<?php

namespace oihana\medias\controllers\traits ;

use LogicException ;
use Throwable ;
use Casbin\Exceptions\CasbinException ;
use DI\Container ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\RequestAttribute ;
use oihana\medias\enums\MediaUsageField ;
use oihana\medias\interfaces\MediaResourceGuard ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;
use oihana\models\interfaces\GetModel ;
use org\schema\constants\Schema ;
use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use function oihana\core\container\resolveDependency ;

/**
 * Names the resources that hold media, in the links a controller answers : where a media is used
 * ({@see MediaUsagesTrait}), which media a property no longer takes ({@see MediaPropertyRuleTrait}).
 *
 * The name of a resource is read only for a caller who may read the resource — for everybody when its type is read without an
 * account ({@see MediaResource::$open}). A resource without a label is told by its `name` : null says that the caller may not
 * read it, or that it is gone.
 *
 * A resource the caller may not even know ({@see MediaResource::$guard}) is not named at all : its key is null too, and the link no
 * longer tells where it starts.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\controllers\traits
 */
trait MediaResourceNameTrait
{
    /**
     * The option of the types of resource that hold media : a {@see MediaResources} instance, or its service in the
     * container — the name of a resource is read with it.
     */
    public const string RESOURCES = 'resources' ;

    /**
     * The types of resource that hold media.
     */
    protected ?MediaResources $resources = null ;

    /**
     * Reads the types of resource from the options of the controller : {@see self::RESOURCES}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeResources( Container $container , array $init ) :static
    {
        $resources = resolveDependency( $init[ self::RESOURCES ] ?? null , $container ) ;

        $this->resources = $resources instanceof MediaResources ? $resources : null ;

        return $this ;
    }

    /**
     * Takes out of the links the start of those whose resource the caller may not know ({@see MediaResourceGuard}) : its key
     * alone may tell too much. The links stay : a media used is told to be used.
     *
     * The guard of a type is asked once, for all its resources. A guard that is not there, or cannot tell, closes the answer.
     *
     * @param Request|null $request The request.
     * @param list<object> $links   The links, of one media or of several.
     *
     * @return list<object> The links, in the same order ; those kept from the caller have a null `_from`.
     *
     * @throws LogicException When the service of a guard is no guard.
     * @throws Throwable      When a guard cannot tell.
     */
    protected function guarded( ?Request $request , array $links ) :array
    {
        $guarded = [] ;

        foreach ( $links as $link )
        {
            $type = $link->{ Schema::ADDITIONAL_TYPE } ?? null ;
            $id   = self::resourceId( $link ) ;

            if ( is_string( $type ) && $id !== Char::EMPTY && $this->resources?->get( $type )?->guard !== null )
            {
                $guarded[ $type ][] = $id ;
            }
        }

        $hidden = [] ;

        foreach ( $guarded as $type => $ids )
        {
            $resource = $this->resources?->get( (string) $type ) ;

            if ( $resource?->guard === null )
            {
                continue ;
            }

            $guard = $this->container->get( $resource->guard ) ;

            if ( !$guard instanceof MediaResourceGuard )
            {
                throw new LogicException( sprintf( 'The guard "%s" of the type of resource "%s" is not a %s.' , $resource->guard , $resource->key , MediaResourceGuard::class ) ) ;
            }

            $hidden[ $type ] = $guard->hidden( $request , $resource , array_values( array_unique( $ids ) ) ) ;
        }

        return array_map
        (
            static function( object $link ) use ( $hidden ) :object
            {
                $type = $link->{ Schema::ADDITIONAL_TYPE } ?? null ;

                return is_string( $type ) && in_array( self::resourceId( $link ) , $hidden[ $type ] ?? [] , true )
                    ? (object) [ ...get_object_vars( $link ) , Schema::_FROM => null ]
                    : $link ;
            } ,
            $links
        ) ;
    }

    /**
     * Adds to each link its resource — its type, its key, and its name when the caller may read it —, and the label and the
     * path of this type ({@see MediaUsageField}). The right to read a type is asked once, and never for one read without an
     * account : its route asks for none, so nobody holds it. A resource the caller may not know has neither a key nor a name
     * ({@see guarded()}).
     *
     * @param Request|null $request The request.
     * @param list<object> $links   The links, of one media or of several.
     *
     * @return list<object>
     *
     * @throws CasbinException When a right cannot be checked.
     * @throws LogicException  When the service of a guard is no guard.
     * @throws Throwable       When a guard cannot tell.
     */
    protected function usedBy( ?Request $request , array $links ) :array
    {
        $userId   = $request?->getAttribute( RequestAttribute::USER_ID ) ;
        $readable = [] ;
        $named    = [] ;

        foreach ( $this->guarded( $request , $links ) as $index => $link )
        {
            $kept     = ( $link->{ Schema::_FROM } ?? null ) === null && ( $links[ $index ]->{ Schema::_FROM } ?? null ) !== null ;
            $type     = $link->{ Schema::ADDITIONAL_TYPE } ?? null ;
            $type     = is_string( $type ) ? $type : Char::EMPTY ;
            $id       = self::resourceId( $link ) ;
            $resource = $this->resources?->get( $type ) ;
            $name     = null ;

            if ( $resource !== null )
            {
                $readable[ $type ] ??= $resource->open || is_string( $userId ) && $userId !== Char::EMPTY
                    && ( $this->capabilityEnforcer?->enforceObjectAction( $userId , $resource->path . Char::SLASH . Char::COLON . Arango::ID , HttpMethod::GET ) ?? false ) ;

                $name = $readable[ $type ] ? $this->resourceName( $resource , $id ) : null ;
            }

            $usage = (object) get_object_vars( $link ) ;

            $usage->{ MediaUsageField::RESOURCE } =
            [
                Schema::ADDITIONAL_TYPE => $type ,
                MediaUsageField::ID     => $kept ? null : $id ,
                MediaUsageField::NAME   => $name ,
            ] ;

            $usage->{ MediaUsageField::RESOURCE_TYPE } = $resource?->type() ;

            $named[] = $usage ;
        }

        return $named ;
    }

    /**
     * Tells whether a value names a resource : a text, or the texts of its languages, one of them at least.
     */
    private function isResourceName( mixed $value ) :bool
    {
        $texts = is_object( $value ) ? get_object_vars( $value ) : (array) $value ;

        return array_any( $texts , static fn( mixed $text ) :bool => is_string( $text ) && trim( $text ) !== Char::EMPTY ) ;
    }

    /**
     * The key of the resource a link comes from ; empty when the link does not tell it.
     */
    private static function resourceId( object $link ) :string
    {
        $from = $link->{ Schema::_FROM } ?? null ;

        return is_string( $from ) && str_contains( $from , Char::SLASH ) ? substr( $from , strpos( $from , Char::SLASH ) + 1 ) : Char::EMPTY ;
    }

    /**
     * The name of a resource, read by the model of its type with the field its type names, else with its `name` : a label may
     * be left out. Null when the model cannot read one, or the resource is gone.
     *
     * @return string|array<mixed>|object|null A text, or the texts of its languages.
     */
    private function resourceName( MediaResource $resource , string $id ) :string|array|object|null
    {
        if ( $id === Char::EMPTY || !$this->container->has( $resource->model ) )
        {
            return null ;
        }

        $model = $this->container->get( $resource->model ) ;

        if ( !$model instanceof GetModel )
        {
            return null ;
        }

        $fields   = [ $resource->name => Filter::DEFAULT , MediaResource::DEFAULT_NAME => Filter::DEFAULT ] ;
        $document = $model->get( [ Arango::VALUE => $id , Arango::QUERY_FIELDS => $fields ] ) ;

        foreach ( is_object( $document ) ? array_keys( $fields ) : [] as $field )
        {
            $name = $document->{ $field } ?? null ;

            if ( ( is_string( $name ) || is_array( $name ) || is_object( $name ) ) && $this->isResourceName( $name ) )
            {
                return $name ;
            }
        }

        return null ;
    }
}
