<?php

namespace tests\oihana\medias\controllers ;

use RuntimeException ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\medias\controllers\MediaDocumentsController ;
use oihana\medias\enums\MediaRelation ;
use oihana\medias\MediaPortraitOwners ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\medias\PortraitOwners ;
use tests\oihana\medias\PortraitTestCase ;

/**
 * The colleagues shown with the photo of their account : Paul (`501`) has the account `12`, with a photo ; Paula (`502`) has none.
 *
 * @package tests\oihana\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaDocumentsController::class )]
final class MediaDocumentsPortraitsTest extends PortraitTestCase
{
    protected function setUp() :void
    {
        parent::setUp() ;

        $this->portraits->replace( '12' , $this->photo() ) ;
    }

    public function testAListAndADocumentAreShownWithThePhoto() :void
    {
        $controller = $this->colleagues( [ MediaRelation::PORTRAITS => $this->portraits , MediaRelation::PORTRAIT_OWNERS => new PortraitOwners( [ '501' => '12' ] ) ] ) ;

        [ $paul , $paula ] = $this->answered( $controller , 'list' ) ;

        $this->assertIsArray( $paul ) ;
        $this->assertIsArray( $paula ) ;
        $this->assertSame( self::USERS . '/12/image' , $paul[ Schema::IMAGE ][ Schema::CONTENT_URL ] ?? null ) ;
        $this->assertNull( $paula[ Schema::IMAGE ] ?? null ) ;
        $this->assertSame( $paul , $this->answered( $controller , 'get' ) ) ;
    }

    public function testWithoutTheOptionNothingChanges() :void
    {
        $this->assertSame( [ [ Schema::_KEY => '501' , Schema::NAME => 'Paul' ] , [ Schema::_KEY => '502' , Schema::NAME => 'Paula' ] ] , $this->answered( $this->colleagues() , 'list' ) ) ;
    }

    public function testTheListIsShownWhenThePhotosCannotBeRead() :void
    {
        $broken = $this->createStub( MediaPortraitOwners::class ) ;

        $broken->method( 'persons' )->willThrowException( new RuntimeException( 'The base is away.' ) ) ;

        $colleagues = $this->answered( $this->colleagues( [ MediaRelation::PORTRAITS => $this->portraits , MediaRelation::PORTRAIT_OWNERS => $broken ] ) , 'list' ) ;

        $this->assertSame( [ 'Paul' , 'Paula' ] , array_column( $colleagues , Schema::NAME ) ) ;
        $this->assertSame( [] , array_column( $colleagues , Schema::IMAGE ) ) ;
    }

    /**
     * What a controller answers.
     *
     * @return array<mixed>
     */
    private function answered( MediaDocumentsController $controller , string $method ) :array
    {
        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , '/colleagues' ) ;
        $response = $method === 'list' ? $controller->list( $request , new Response() ) : $controller->get( $request , new Response() , [ Arango::ID => '501' ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 200 , $response->getStatusCode() ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $json ) && is_array( $json[ 'result' ] ?? null ) ? $json[ 'result' ] : [] ;
    }

    /**
     * The controller of the colleagues.
     *
     * @param array<string, mixed> $options
     */
    private function colleagues( array $options = [] ) :MediaDocumentsController
    {
        $model = $this->createStub( Documents::class ) ;
        $paul  = static fn() :object => (object) [ Schema::_KEY => '501' , Schema::NAME => 'Paul' ] ;

        $model->method( 'get'  )->willReturnCallback( $paul ) ;
        $model->method( 'list' )->willReturnCallback( static fn() :array => [ $paul() , (object) [ Schema::_KEY => '502' , Schema::NAME => 'Paula' ] ] ) ;

        return new MediaDocumentsController( ControllerContainer::create() , [ Arango::MODEL => $model , ...$options ] ) ;
    }
}
