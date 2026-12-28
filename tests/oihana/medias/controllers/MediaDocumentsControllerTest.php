<?php

namespace tests\oihana\medias\controllers ;

use InvalidArgumentException ;

use oihana\arango\controllers\enums\AQLType ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\HttpMethod ;
use oihana\medias\controllers\MediaDocumentsController ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaRelation ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Response ;

use tests\oihana\medias\controllers\traits\MediaIconsFixtureTrait ;
use tests\oihana\medias\MediaHeldFixtureTrait ;

use xyz\oihana\schema\constants\Oihana ;

/**
 * The documents that have an icon : the badge 12 is shown with it, and changed with it.
 *
 * How a media is checked, linked and taken out is tested with the trait that does it.
 *
 * @package tests\oihana\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaDocumentsController::class )]
final class MediaDocumentsControllerTest extends TestCase
{
    use MediaHeldFixtureTrait  ,
        MediaIconsFixtureTrait ;

    protected function setUp() :void
    {
        $this->records = [ '12' => [ Schema::NAME => 'Star' , Oihana::COLOR => '#000000' ] ] ;
    }

    public function testADocumentIsShownWithItsIcon() :void
    {
        $controller = $this->controller() ;

        $controller->patch( $this->request( HttpMethod::PATCH , [ Oihana::ICON => '1' ] ) , new Response() , [ Arango::ID => '12' ] ) ;

        $this->calls = [] ;

        $badge = self::json( $controller->get( $this->request( HttpMethod::GET ) , new Response() , [ Arango::ID => '12' ] ) )[ 'result' ] ?? null ;

        $this->assertIsArray( $badge ) ;
        $this->assertSame( '1' , $badge[ Oihana::ICON ][ Schema::_KEY ] ?? null ) ;
        $this->assertArrayNotHasKey( Schema::EXPIRES , $badge[ Oihana::ICON ] , 'the media is presented' ) ;
        $this->assertSame( [ 'icons' ] , $this->calls[ 0 ][ 1 ][ Arango::BINDS ][ MediaRelation::BIND ] ?? null , 'the catalogues the caller reads' ) ;
    }

    public function testTheIconIsChosenThenTakenOutWithTheRestOfTheDocument() :void
    {
        $controller = $this->controller() ;
        $patch      = fn( array $body ) :array => (array) ( self::json( $controller->patch( $this->request( HttpMethod::PATCH , $body ) , new Response() , [ Arango::ID => '12' ] ) )[ 'result' ] ?? [] ) ;

        $badge = $patch( [ Oihana::COLOR => '#22C55E' , Oihana::ICON => '1' ] ) ;

        $this->assertSame( '#22C55E' , $badge[ Oihana::COLOR ] ?? null ) ;
        $this->assertSame( '1'       , $badge[ Oihana::ICON ][ Schema::_KEY ] ?? null ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->icons() ) ;

        $this->assertNull( $patch( [ Oihana::ICON => null ] )[ Oihana::ICON ] ) ;
        $this->assertSame( [] , $this->icons() ) ;
    }

    public function testAnIconThatIsRefusedChangesNothing() :void
    {
        $response = $this->controller()->patch( $this->request( HttpMethod::PATCH , [ Oihana::COLOR => '#22C55E' , Oihana::ICON => '3' ] ) , new Response() , [ Arango::ID => '12' ] ) ;

        $this->assertSame( MediaRejection::NOT_ADMITTED , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( '#000000' , $this->records[ '12' ][ Oihana::COLOR ] ) ;
        $this->assertSame( [] , $this->icons() ) ;
    }

    /**
     * 🚨 Without a type of resource, the model is told no catalogue : the base refuses a value the query never names.
     */
    public function testWithoutATypeOfResourceItIsAnOrdinaryController() :void
    {
        $options    = $this->options() ;
        $controller = $this->reading( new MediaDocumentsController( ControllerContainer::create() ,
        [
            Arango::MODEL   => $options[ Arango::MODEL ] ,
            Arango::PAYLOAD => [ HttpMethod::ALL => [ Oihana::COLOR => AQLType::STRING ] , Arango::COMPRESS => true ] ,
        ]) ) ;

        $response = $controller->patch( $this->request( HttpMethod::PATCH , [ Oihana::COLOR => '#22C55E' , Oihana::ICON => '1' ] ) , new Response() , [ Arango::ID => '12' ] ) ;

        $this->assertSame( '#22C55E' , self::json( $response )[ 'result' ][ Oihana::COLOR ] ?? null ) ;
        $this->assertSame( [] , $this->icons() ) ;
        $this->assertSame( [ 'update' , 'get' ] , $this->operations() ) ;

        foreach ( $this->calls as [ $operation , $init ] )
        {
            $this->assertArrayNotHasKey( MediaRelation::BIND , $init[ Arango::BINDS ] ?? [] , $operation ) ;
        }
    }

    /**
     * 🔑 A document whose icon is read apart : its model is told no catalogue, and what is answered to a write shows the icon
     * just chosen. The model of the badges gives an icon without its type : the one shown comes from the other model.
     */
    public function testAnIconReadApartIsWrittenThenShown() :void
    {
        $options = $this->options() ;
        $icons   = $this->createStub( ListModel::class ) ;

        $icons->method( 'list' )->willReturnCallback( function() :array
        {
            $link = $this->icons()[ 0 ] ?? null ;
            $icon = $link === null ? null : [ Schema::_KEY => substr( $link , strlen( '0:medias/' ) ) , 'catalogue' => 'icons' , Schema::ENCODING_FORMAT => 'image/webp' ] ;

            return [ (object) [ Schema::_KEY => '12' , Oihana::ICON => $icon ] ] ;
        }) ;

        unset( $options[ MediaRelation::FIELDS ] ) ;

        $controller = $this->reading( new MediaDocumentsController( ControllerContainer::create() ,
        [
            ...$options ,
            MediaRelation::HELD        => [ Oihana::ICON => [ MediaRelation::ITSELF => $icons ] ] ,
            MediaRelation::HELD_READER => $this->heldReader() ,
        ]) ) ;

        $shown  = static fn( string $key ) :array => [ Schema::_KEY => $key , Schema::ENCODING_FORMAT => 'image/webp' ] ;
        $iconOf = static fn( mixed $response ) :mixed => ( (array) ( self::json( $response )[ 'result' ] ?? [] ) )[ Oihana::ICON ] ?? null ;
        $patch  = fn( ?string $icon ) :mixed => $iconOf( $controller->patch( $this->request( HttpMethod::PATCH , [ Oihana::ICON => $icon ] ) , new Response() , [ Arango::ID => '12' ] ) ) ;

        $this->assertEquals( $shown( '1' ) , $patch( '1' ) ) ;
        $this->assertEquals( $shown( '2' ) , $patch( '2' ) ) ;
        $this->assertEquals( $shown( '2' ) , $iconOf( $controller->get( $this->request( HttpMethod::GET ) , new Response() , [ Arango::ID => '12' ] ) ) ) ;
        $this->assertNull( $patch( null ) ) ;
        $this->assertSame( [] , $this->icons() ) ;

        foreach ( $this->calls as [ $operation , $init ] )
        {
            $this->assertArrayNotHasKey( MediaRelation::BIND , $init[ Arango::BINDS ] ?? [] , $operation ) ;
        }
    }

    public function testATypeOfResourceNeedsWhatWritesItsMedia() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'their links' ) ;

        new MediaDocumentsController( ControllerContainer::create() , [ ...$this->options() , MediaRelation::ATTACHER => null ] ) ;
    }

    private function controller() :MediaDocumentsController
    {
        return $this->reading( new MediaDocumentsController( ControllerContainer::create() , $this->options() ) ) ;
    }
}
