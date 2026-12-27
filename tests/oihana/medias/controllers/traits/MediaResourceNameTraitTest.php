<?php

namespace tests\oihana\medias\controllers\traits ;

use DI\Container ;

use oihana\auth\CapabilityEnforcerInterface ;
use oihana\medias\controllers\traits\MediaResourceNameTrait ;
use oihana\medias\enums\MediaUsageField ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaResourceNameTrait} : a link is served without the name of its resource when nothing reads it.
 *
 * The type `shops` is read without an account : no right hides a name here.
 *
 * @package tests\oihana\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaResourceNameTrait::class )]
final class MediaResourceNameTraitTest extends TestCase
{
    /**
     * The service of the model of the shops.
     */
    private const string MODEL = 'models:shops' ;

    /**
     * Names the resource of a link, and returns it as it is served.
     *
     * @param array<string, mixed> $services What the container holds.
     *
     * @return array<string, mixed>
     */
    private function resourceOf( mixed $from , array $services ) :array
    {
        $shops      = new MediaResource( 'shops' , 'places' , self::MODEL , '/shops' , open : true ) ;
        $controller = new class( new Container( $services ) , [ 'resources' => new MediaResources( [ $shops ] ) ] )
        {
            use MediaResourceNameTrait ;

            private ?CapabilityEnforcerInterface $capabilityEnforcer = null ;

            /**
             * @param array<string, mixed> $init
             */
            public function __construct( private readonly Container $container , array $init )
            {
                $this->initializeResources( $container , $init ) ;
            }

            /**
             * @param list<object> $links
             *
             * @return list<object>
             */
            public function named( array $links ) :array
            {
                return $this->usedBy( null , $links ) ;
            }
        } ;

        $links = $controller->named( [ (object) [ Schema::_FROM => $from , Schema::ADDITIONAL_TYPE => 'shops' ] ] ) ;

        $this->assertCount( 1 , $links , 'the link is served all the same' ) ;

        return (array) ( $links[ 0 ]->{ MediaUsageField::RESOURCE } ?? [] ) ;
    }

    /**
     * A model that names every shop.
     */
    private function shops() :GetModel
    {
        $shops = $this->createStub( GetModel::class ) ;

        $shops->method( 'get' )->willReturn( (object) [ Schema::NAME => 'Harbour shop' ] ) ;

        return $shops ;
    }

    public function testAResourceItsModelReadsIsNamed() :void
    {
        $this->assertSame
        (
            [ Schema::ADDITIONAL_TYPE => 'shops' , MediaUsageField::ID => '12' , MediaUsageField::NAME => 'Harbour shop' ] ,
            $this->resourceOf( 'places/12' , [ self::MODEL => $this->shops() ] )
        ) ;
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function linksWithoutAKey() :array
    {
        return
        [
            'an address without a key'   => [ 'places/' ] ,
            'an address without a slash' => [ 'places'  ] ,
            'no address'                 => [ null      ] ,
            'an address that is no text' => [ 12        ] ,
        ] ;
    }

    #[DataProvider( 'linksWithoutAKey' )]
    public function testALinkWithoutTheKeyOfItsResourceNamesNone( mixed $from ) :void
    {
        $resource = $this->resourceOf( $from , [ self::MODEL => $this->shops() ] ) ;

        $this->assertSame( [ '' , null ] , [ $resource[ MediaUsageField::ID ] ?? null , $resource[ MediaUsageField::NAME ] ?? null ] ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function servicesThatReadNothing() :array
    {
        return
        [
            'no service of this name'    => [ [] ] ,
            'a service that is no model' => [ [ self::MODEL => (object) [ Schema::NAME => 'Harbour shop' ] ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $services
     */
    #[DataProvider( 'servicesThatReadNothing' )]
    public function testAResourceWithoutAModelHasNoName( array $services ) :void
    {
        $resource = $this->resourceOf( 'places/12' , $services ) ;

        $this->assertSame( [ '12' , null ] , [ $resource[ MediaUsageField::ID ] ?? null , $resource[ MediaUsageField::NAME ] ?? null ] ) ;
    }
}
