<?php

namespace tests\oihana\medias\controllers ;

use DI\Container ;

use oihana\arango\enums\Arango ;
use oihana\medias\controllers\MediasController ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaProvenance ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\MediaAttacher ;
use oihana\medias\MediaFolders ;
use oihana\medias\MediaMover ;
use oihana\medias\MediaProperties ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use ReflectionProperty ;

use tests\oihana\medias\KnownResources ;
use tests\oihana\medias\MediaLinksModel ;
use tests\oihana\medias\MediaMoverModel ;
use tests\oihana\medias\MediaPropertiesModel ;

/**
 * Tests of {@see MediasController::move()} : `POST /medias/{id}/move`.
 *
 * @package tests\oihana\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerMoveTest extends MediasControllerTestCase
{
    /**
     * The capabilities of a caller who manages the invoices and sends into the datasheets.
     */
    private const array MOVER = [ 'catalogue.invoices' , 'manage.invoices' , 'catalogue.datasheets' , 'upload.datasheets' ] ;

    /**
     * Asks the controller to move a media, and returns its response.
     *
     * @param list<string>         $granted    The capabilities of the caller.
     * @param string               $key        The key of the media.
     * @param array<string, mixed> $body       The body of the request.
     * @param MediaAttacher|null   $attacher   The links of the media, when a resource uses it.
     * @param MediaProperties|null $properties The properties of the resources.
     */
    private function move( array $granted , string $key , array $body , ?MediaAttacher $attacher = null , ?MediaProperties $properties = null ) :Response
    {
        $controller = $this->controller( $granted ) ;

        new ReflectionProperty( MediasController::class , 'container' )->setValue( $controller , new Container( [ 'guards:shops' => new KnownResources( [ '12' ] ) ] ) ) ;
        new ReflectionProperty( MediasController::class , 'resources' )->setValue( $controller , new MediaResources( [ self::shops() ] ) ) ;

        new ReflectionProperty( MediasController::class , 'mover' )->setValue
        (
            $controller ,
            new MediaMover( $this->catalogues , new MediaMoverModel( $this->records ) , new MediaFolders( $this->folderRecords , $this->records ) , attacher : $attacher , properties : $properties )
        ) ;

        $response = $controller->move( $this->request( 'POST' , '/medias/' . $key . '/move' )->withParsedBody( $body ) , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The type of the shops, whose guard lets everybody know the shop 12 only.
     */
    private static function shops() :MediaResource
    {
        return new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' , guard : 'guards:shops' ) ;
    }

    /**
     * Writes a record, and gives its key.
     */
    private function record( string $catalogue , string $file ) :string
    {
        $record = $this->recorder()->record( $catalogue , $file , MediaProvenance::UPLOADED , [ Schema::NAME => 'Notice' ] ) ;

        $this->assertIsObject( $record ) ;

        $key = $record->{ Schema::_KEY } ?? null ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    public function testACallerWhoManagesTheSourceAndSendsIntoTheTargetMovesTheMedia() :void
    {
        $key    = $this->record( 'invoices' , $this->pdf() ) ;
        $folder = $this->folderRecords->add( 'Notices' , 'datasheets' ) ;

        $response = $this->move( self::MOVER , $key , [ MediaProp::CATALOGUE => 'datasheets' , Schema::IS_PART_OF => $folder ] ) ;
        $record   = $this->records->find( $key ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( 'datasheets' , $record[ MediaProp::CATALOGUE ] ?? null ) ;
        $this->assertSame( $folder , $record[ Schema::IS_PART_OF ] ?? null ) ;
        $this->assertSame( $key , self::json( $response )[ 'result' ][ Schema::_KEY ] ?? null , 'the same record' ) ;
    }

    public function testWithoutEitherCapabilityTheMediaStays() :void
    {
        $key = $this->record( 'invoices' , $this->pdf() ) ;

        $this->assertSame( 403 , $this->move( [ 'catalogue.invoices' , 'upload.datasheets' ] , $key , [ MediaProp::CATALOGUE => 'datasheets' ] )->getStatusCode() , 'without manage.invoices' ) ;
        $this->assertRefused( 403 , 'upload' , $this->move( [ 'catalogue.invoices' , 'manage.invoices' ] , $key , [ MediaProp::CATALOGUE => 'datasheets' ] ) , 'without upload.datasheets' ) ;
        $this->assertSame( 404 , $this->move( self::MOVER , '999' , [ MediaProp::CATALOGUE => 'datasheets' ] )->getStatusCode() ) ;
        $this->assertSame( 'invoices' , $this->records->find( $key )[ MediaProp::CATALOGUE ] ?? null ) ;
    }

    public function testTheBodyNamesTheTarget() :void
    {
        $key = $this->record( 'invoices' , $this->pdf() ) ;

        $this->assertSame( 422 , $this->move( self::MOVER , $key , [] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->move( self::MOVER , $key , [ MediaProp::CATALOGUE => 'datasheets' , Schema::IS_PART_OF => 7 ] )->getStatusCode() ) ;
    }

    public function testARefusalGivesTheStatusAndTheReasonOfASending() :void
    {
        $key = $this->record( 'invoices' , $this->pdf() ) ;

        $same = $this->move( [ ...self::MOVER , 'upload.invoices' ] , $key , [ MediaProp::CATALOGUE => 'invoices' ] ) ;
        $type = $this->move( [ ...self::MOVER , 'upload.posters' ] , $key , [ MediaProp::CATALOGUE => 'posters' ] ) ;

        $this->assertSame( [ 422 , MediaRejection::SAME_CATALOGUE   ] , [ $same->getStatusCode() , self::json( $same )[ 'reason' ] ?? null ] ) ;
        $this->assertSame( [ 415 , MediaRejection::TYPE_NOT_ALLOWED ] , [ $type->getStatusCode() , self::json( $type )[ 'reason' ] ?? null ] ) ;
    }

    /**
     * 🔑 The links that refuse a move are told as where a media is used is : no more than the caller may know.
     */
    public function testTheLinksThatRefuseAMoveDoNotNameAResourceTheCallerMayNotKnow() :void
    {
        $key        = $this->record( 'invoices' , $this->pdf() ) ;
        $links      = new MediaLinksModel() ;
        $medias     = $this->createStub( GetModel::class ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ self::shops() ] ) , $this->catalogues ) ;
        $attacher   = new MediaAttacher( $links , $medias , $properties , 'medias' ) ;

        $medias->method( 'get' )->willReturnCallback( fn() :object => (object) $this->records->find( $key ) ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'notices' , 'catalogues' => [ 'invoices' ] , 'max' => 3 ] ) ;

        $attacher->attach( self::shops() , '12' , 'notices' , $key ) ;
        $attacher->attach( self::shops() , '13' , 'notices' , $key ) ;

        $response = $this->move( self::MOVER , $key , [ MediaProp::CATALOGUE => 'datasheets' ] , $attacher , $properties ) ;
        $usages   = self::json( $response )[ MediaMover::USAGES ] ?? null ;

        $this->assertRefused( 409 , MediaRejection::NOT_ADMITTED , $response ) ;
        $this->assertIsArray( $usages ) ;
        $this->assertSame( [ 'places/12' , null ] , array_map( static fn( mixed $link ) :mixed => is_array( $link ) ? $link[ '_from' ] : false , $usages ) ) ;
    }

    public function testAFolderOfAnotherCatalogueIsRefusedAsForASending() :void
    {
        $key    = $this->record( 'invoices' , $this->pdf() ) ;
        $folder = $this->folderRecords->add( 'Old' , 'invoices' ) ;

        $response = $this->move( self::MOVER , $key , [ MediaProp::CATALOGUE => 'datasheets' , Schema::IS_PART_OF => $folder ] ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertArrayNotHasKey( 'reason' , self::json( $response ) ) ;
        $this->assertSame( 'invoices' , $this->records->find( $key )[ MediaProp::CATALOGUE ] ?? null ) ;
    }

    public function testAMediaOfTheTrashDoesNotMove() :void
    {
        $key = $this->record( 'invoices' , $this->pdf() ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::TRASHED => '2027-03-05T10:00:00Z' ] ] ) ;

        $this->assertSame( 404 , $this->move( self::MOVER , $key , [ MediaProp::CATALOGUE => 'datasheets' ] )->getStatusCode() ) ;
    }
}
