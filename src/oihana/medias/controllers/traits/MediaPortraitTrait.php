<?php

namespace oihana\medias\controllers\traits ;

use InvalidArgumentException ;
use Throwable ;

use DI\Container ;

use oihana\enums\Char ;
use oihana\medias\enums\MediaRelation ;
use oihana\medias\MediaPortraitOwners ;
use oihana\medias\MediaPortraits ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use function oihana\core\container\resolveDependency ;
use function oihana\masking\maskEmailsIn ;

/**
 * Gives the persons a controller shows their photo, once they are read ({@see MediaPortraits}).
 *
 * ```php
 * new UsersController( $container , [ MediaRelation::PORTRAITS => MediaPortraits::class ] ) ;
 * ```
 *
 * The records may be linked to the persons instead of being them : {@see MediaRelation::PORTRAIT_OWNERS} then tells whose photo
 * each one shows ({@see MediaPortraitOwners}).
 *
 * ```php
 * new MediaDocumentsController( $container ,
 * [
 *     Arango::MODEL                  => Models::COLLEAGUES       ,
 *     MediaRelation::PORTRAITS       => MediaPortraits::class    ,
 *     MediaRelation::PORTRAIT_OWNERS => ColleagueAccounts::class ,
 * ]) ;
 * ```
 *
 * Without {@see MediaRelation::PORTRAITS}, nothing is read and nothing changes.
 *
 * The class that uses it is a controller : it logs with `warning()`.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\controllers\traits
 */
trait MediaPortraitTrait
{
    /**
     * Whose photo each record shows ; null when the records are the persons.
     */
    protected ?MediaPortraitOwners $mediaPortraitOwners = null ;

    /**
     * The photo of the persons ; null when the controller shows none.
     */
    protected ?MediaPortraits $mediaPortraits = null ;

    /**
     * Sets the photo of the persons from the options of the controller : {@see MediaRelation::PORTRAITS} and
     * {@see MediaRelation::PORTRAIT_OWNERS}.
     *
     * @param Container               $container The DI container.
     * @param array<array-key, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException    If an option is not what reads the photos, or not what tells whose they are.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeMediaPortraits( Container $container , array $init ) :static
    {
        $option = $init[ MediaRelation::PORTRAITS ] ?? null ;

        if ( $option === null )
        {
            return $this ;
        }

        $portraits = resolveDependency( $option , $container ) ;

        if ( !$portraits instanceof MediaPortraits )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s shows the photo of persons : it needs what reads them, as an instance or a service of the container.' , static::class ) ) ;
        }

        $owners = $init[ MediaRelation::PORTRAIT_OWNERS ] ?? null ;

        if ( $owners !== null )
        {
            $owners = resolveDependency( $owners , $container ) ;

            if ( !$owners instanceof MediaPortraitOwners )
            {
                throw new InvalidArgumentException( sprintf( 'The controller %s shows the photo of persons linked to its records : it needs what tells whose photo each one shows, as an instance or a service of the container.' , static::class ) ) ;
            }
        }

        $this->mediaPortraitOwners = $owners ;
        $this->mediaPortraits      = $portraits ;

        return $this ;
    }

    /**
     * Gives a person, or each person of a list, the photo to show. A reading that fails never keeps a person from being shown :
     * the logger tells why.
     *
     * ```php
     * $this->showMediaPortraits( $user ) ;                   // the person, or the list, itself
     * $this->showMediaPortraits( $access , 'users.items' ) ; // the persons at the end of a path
     * ```
     *
     * @param mixed       $result What is about to be shown (by reference).
     * @param string|null $path   The path that leads to the persons, through arrays ; null when they are what is shown. A path
     *                            that leads nowhere reads nothing.
     *
     * @return void
     */
    protected function showMediaPortraits( mixed &$result , ?string $path = null ) :void
    {
        $persons = &$result ;

        foreach ( $path === null ? [] : explode( Char::DOT , $path ) as $name )
        {
            if ( !is_array( $persons ) || !isset( $persons[ $name ] ) )
            {
                return ;
            }

            $persons = &$persons[ $name ] ;
        }

        try
        {
            $this->mediaPortraits?->show( $persons , $this->mediaPortraitOwners ) ;
        }
        catch ( Throwable $error )
        {
            $this->warning( sprintf( 'The photo of the persons could not be read : %s' , maskEmailsIn( $error->getMessage() ) ) ) ;
        }
    }
}
