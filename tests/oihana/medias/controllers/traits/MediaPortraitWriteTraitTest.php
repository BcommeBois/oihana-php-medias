<?php

namespace tests\oihana\medias\controllers\traits ;

use LogicException ;

use oihana\medias\controllers\traits\MediaPortraitWriteTrait ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaRelation ;
use oihana\medias\MediaPortraits ;

use PHPUnit\Framework\Attributes\CoversTrait ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\medias\controllers\ControllerContainer ;
use tests\oihana\medias\PortraitTestCase ;

/**
 * The photo of a person is received, then taken out, by a controller of an application.
 *
 * @package tests\oihana\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaPortraitWriteTrait::class )]
final class MediaPortraitWriteTraitTest extends PortraitTestCase
{
    /**
     * Asks the controller to change the photo of a person.
     *
     * @param array<string, mixed>|null $options The options of the controller ; null for what holds the photos.
     */
    private function change( string $method , ?string $file = null , int $error = UPLOAD_ERR_OK , ?array $options = null ) :Response
    {
        $controller = $this->withAccounts( new PortraitController( ControllerContainer::create() , $options ?? [ MediaRelation::PORTRAITS => $this->portraits ] ) ) ;
        $request    = $this->request( strtoupper( $method ) , '/users/' . self::OTHER_USER . '/image' ) ;

        if ( $file !== null )
        {
            $request = $request->withUploadedFiles( [ 'file' => self::sent( $file , $error ) ] ) ;
        }

        $response = $controller->{ $method }( $request , $this->response() , [ 'id' => self::OTHER_USER ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    public function testAPhotoIsReceivedThenTakenOut() :void
    {
        $response = $this->change( 'post' , $this->photo() ) ;
        $image    = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 200 , $response->getStatusCode() , (string) $response->getBody() ) ;
        $this->assertIsArray( $image ) ;
        $this->assertSame( self::USERS . '/' . self::OTHER_USER . '/image' , $image[ 'contentUrl' ] ?? null ) ;
        $this->assertCount( 1 , $this->records->records ) ;

        $response = $this->change( 'delete' ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertArrayHasKey( 'result' , self::json( $response ) ) ;
        $this->assertNull( self::json( $response )[ 'result' ] ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testWhatIsNoPhotoIsRefused() :void
    {
        $text = $this->work . '/notes.txt' ;

        file_put_contents( $text , 'Some notes.' ) ;

        $this->assertSame( 422 , $this->change( 'post' )->getStatusCode() , 'no file' ) ;
        $this->assertSame( 413 , $this->change( 'post' , $this->photo() , UPLOAD_ERR_INI_SIZE )->getStatusCode() , 'too heavy for the server' ) ;

        $refused = $this->change( 'post' , $text ) ;

        $this->assertSame( 415 , $refused->getStatusCode() ) ;
        $this->assertSame( MediaRejection::TYPE_NOT_ALLOWED , self::json( $refused )[ 'reason' ] ?? null ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    /**
     * The type of the persons has no such property : a `404` would say that the person is not there.
     */
    public function testWithoutThePropertyOfThePhotosTheRequestIsRefused() :void
    {
        $options = [ MediaRelation::PORTRAITS => new MediaPortraits( $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $this->records , $this->catalogues , $this->users , self::USERS , property : 'badge' ) ] ;
        $response = $this->change( 'post' , $this->photo() , options : $options ) ;

        $this->assertSame( 422 , $response->getStatusCode() , (string) $response->getBody() ) ;
        $this->assertSame( MediaRejection::UNKNOWN_PROPERTY , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testTheControllerNeedsWhatHoldsThePhotos() :void
    {
        $this->expectException( LogicException::class ) ;
        $this->expectExceptionMessage( PortraitController::class ) ;

        $this->change( 'delete' , options : [] ) ;
    }

    public function testAPhotoItsPropertyNeedsIsNotTakenOut() :void
    {
        $this->assertSame( 200 , $this->change( 'post' , $this->photo() )->getStatusCode() ) ;

        $this->properties->change( 'users.image' , [ 'required' => true ] ) ;

        $response = $this->change( 'delete' ) ;

        $this->assertSame( 409 , $response->getStatusCode() , (string) $response->getBody() ) ;
        $this->assertSame( MediaRejection::REQUIRED_PROPERTY , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertCount( 1 , $this->records->records ) ;
        $this->assertNotNull( $this->portraits->of( self::OTHER_USER ) , 'it is still shown' ) ;
    }
}
