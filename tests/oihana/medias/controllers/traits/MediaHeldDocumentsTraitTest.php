<?php

namespace tests\oihana\medias\controllers\traits ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\RequestAttribute ;
use oihana\medias\controllers\traits\MediaHeldDocumentsTrait ;
use oihana\medias\enums\MediaRelation ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\medias\controllers\ControllerContainer ;
use tests\oihana\medias\MediaHeldFixtureTrait ;

/**
 * A person is shown with the icon of each of the roles held : read alone, then in a list.
 *
 * @package tests\oihana\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaHeldDocumentsTrait::class )]
final class MediaHeldDocumentsTraitTest extends TestCase
{
    use MediaHeldFixtureTrait ;

    /**
     * Reads the persons, and gives the result of the answer.
     *
     * @param array<string, mixed>  $options
     * @param array<string, string> $args
     *
     * @return array<mixed>
     */
    private function read( string $method , array $options , array $args = [] ) :array
    {
        $person = static fn() :object => (object) [ '_key' => '4711' , 'roles' => [ (object) [ '_key' => '7' ] ] ] ;
        $model  = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'count' , 'foundRows' , 'get' , 'list' ] )->getStub() ;

        $model->method( 'count'     )->willReturn( 1 ) ;
        $model->method( 'foundRows' )->willReturn( 1 ) ;
        $model->method( 'get'       )->willReturnCallback( $person ) ;
        $model->method( 'list'      )->willReturnCallback( static fn() :array => [ $person() ] ) ;

        $controller = new PersonsController( ControllerContainer::create() , [ Arango::MODEL => $model , ...$options ] ) ;
        $request    = new ServerRequestFactory()->createServerRequest( HttpMethod::GET , '/persons' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
        $response   = $controller->{ $method }( $request , new Response() , $args ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $json ) ;
        $this->assertIsArray( $json[ 'result' ] ?? null , (string) $response->getBody() ) ;

        return $json[ 'result' ] ;
    }

    public function testEveryAnswerGivesTheIconOfTheRolesHeld() :void
    {
        $options =
        [
            MediaRelation::HELD        => [ 'icon' => [ 'roles' => $this->heldRoles() ] ] ,
            MediaRelation::HELD_READER => $this->heldReader() ,
        ] ;

        $shown = [ '_key' => '4711' , 'roles' => [ [ '_key' => '7' , 'icon' => self::heldShown( '42' ) ] ] ] ;

        $this->assertSame( $shown     , $this->read( 'get'  , $options , [ Arango::ID => '4711' ] ) ) ;
        $this->assertSame( [ $shown ] , $this->read( 'list' , $options ) ) ;
    }

    public function testWithoutTheOptionNothingChanges() :void
    {
        $this->assertSame( [ '_key' => '4711' , 'roles' => [ [ '_key' => '7' ] ] ] , $this->read( 'get' , [] , [ Arango::ID => '4711' ] ) ) ;
    }
}
