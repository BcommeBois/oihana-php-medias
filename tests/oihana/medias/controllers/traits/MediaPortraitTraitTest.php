<?php

namespace tests\oihana\medias\controllers\traits ;

use InvalidArgumentException ;
use RuntimeException ;

use DI\Container ;

use oihana\medias\controllers\traits\MediaPortraitTrait ;
use oihana\medias\enums\MediaRelation ;
use oihana\medias\MediaPortraits ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversTrait ;

use tests\oihana\medias\PortraitOwners ;
use tests\oihana\medias\PortraitTestCase ;

/**
 * Tests of {@see MediaPortraitTrait} : the persons at the end of a path get their photo.
 *
 * @package tests\oihana\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaPortraitTrait::class )]
final class MediaPortraitTraitTest extends PortraitTestCase
{
    /**
     * Shows a value through a controller, and returns it.
     *
     * @param mixed $portraits The option of what reads the photos.
     * @param mixed $owners    The option of whose photo is shown.
     */
    private function shown( mixed $result , ?string $path = null , mixed $portraits = null , mixed $owners = null ) :mixed
    {
        $controller = new class( [ MediaRelation::PORTRAITS => $portraits ?? $this->portraits , MediaRelation::PORTRAIT_OWNERS => $owners ] )
        {
            use MediaPortraitTrait ;

            /**
             * @param array<string, mixed> $init
             */
            public function __construct( array $init )
            {
                $this->initializeMediaPortraits( new Container() , $init ) ;
            }

            public function show( mixed $result , ?string $path ) :mixed
            {
                $this->showMediaPortraits( $result , $path ) ;

                return $result ;
            }

            public function warning( string $message ) :void
            {
                throw new RuntimeException( $message ) ;
            }
        } ;

        return $controller->show( $result , $path ) ;
    }

    public function testThePersonsAtTheEndOfAPathGetTheirPhoto() :void
    {
        $this->portraits->replace( self::OTHER_USER , $this->photo() , self::USER ) ;

        $shown = $this->shown( [ 'users' => [ 'items' => [ [ Schema::_KEY => self::OTHER_USER ] ] ] ] , 'users.items' ) ;

        $this->assertIsArray( $shown ) ;
        $this->assertNotNull( $shown[ 'users' ][ 'items' ][ 0 ][ Schema::IMAGE ] ?? null ) ;
    }

    public function testAPathThatLeadsNowhereChangesNothing() :void
    {
        $this->portraits->replace( self::OTHER_USER , $this->photo() , self::USER ) ;

        $person = [ Schema::_KEY => self::OTHER_USER ] ;

        foreach ( [ [ 'users' => [ 'total' => 1 ] ] , [ 'users' => null ] , [ 'users' => 'text' ] , [ 'roles' => [ 'items' => [ $person ] ] ] , $person , null ] as $result )
        {
            $this->assertSame( $result , $this->shown( $result , 'users.items' ) , 'no name is added on the way' ) ;
        }
    }

    public function testARecordGetsThePhotoOfThePersonItIsLinkedTo() :void
    {
        $this->portraits->replace( self::OTHER_USER , $this->photo() , self::USER ) ;

        $shown = $this->shown( [ [ Schema::_KEY => '501' ] , [ Schema::_KEY => self::OTHER_USER ] ] , owners : new PortraitOwners( [ '501' => self::OTHER_USER ] ) ) ;

        $this->assertIsArray( $shown ) ;
        $this->assertNotNull( $shown[ 0 ][ Schema::IMAGE ] ?? null ) ;
        $this->assertNull( $shown[ 1 ][ Schema::IMAGE ] ?? null , 'the key of a record is not the one of a person' ) ;
    }

    public function testTheOptionOfTheOwnersIsWhatTellsThem() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'it needs what tells whose photo' ) ;

        $this->shown( null , owners : PortraitOwners::class . '\\unknown' ) ;
    }

    public function testTheOptionIsWhatReadsThePhotos() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'it needs what reads them' ) ;

        $this->shown( null , portraits : MediaPortraits::class . '\\unknown' ) ;
    }
}
