<?php

namespace tests\oihana\medias\controllers ;

use InvalidArgumentException ;
use LogicException ;
use ReflectionClass ;

use oihana\arango\enums\Arango ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\enums\http\RequestAttribute ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\controllers\MediasController ;
use oihana\medias\MediaRecorder ;
use oihana\medias\Storages ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface as Request ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\medias\MediaRecordsModel ;

use function oihana\medias\helpers\mediaTrashCondition ;

/**
 * Tests of {@see MediasController} : every query keeps only the media of the catalogues the caller may read.
 *
 * @package tests\oihana\medias\controllers
 * @author  Marc Alcaraz
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass( MediasController::class )]
final class MediasControllerTest extends TestCase
{
    private const string CONDITION = 'doc.catalogue IN @mediasCatalogues' ;

    private const string OUT_OF_TRASH = 'doc.trashed == null' ;

    /**
     * The condition that keeps what lies in no closed folder.
     */
    private const string OPEN = 'doc.closedIn == null' ;

    /**
     * Builds the controller, with the catalogues `posters`, `datasheets` and `invoices`, and an enforcer that grants
     * the given capabilities on `/medias`.
     *
     * @param list<string>|null $granted The capabilities the caller holds ; null : no enforcer at all.
     */
    private function controller( ?array $granted = [] ) :MediasController
    {
        $catalogues = new Catalogues
        ([
            new Catalogue( 'posters'    , 'Posters'    , [ 'image/*' ]         , 1024 , true , 1000000 ) ,
            new Catalogue( 'datasheets' , 'Datasheets' , [ 'application/pdf' ] , 1024 ) ,
            new Catalogue( 'invoices'   , 'Invoices'   , [ 'application/pdf' ] , 1024 ) ,
        ]) ;

        $reflection = new ReflectionClass( MediasController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'catalogues'       )->setValue( $controller , $catalogues ) ;
        $reflection->getProperty( 'capabilityObject' )->setValue( $controller , '/medias' ) ;

        if ( $granted !== null )
        {
            $enforcer = $this->createMock( CapabilityEnforcerInterface::class ) ;

            $enforcer->method( 'has' )->willReturnCallback
            (
                fn( string $userId , string $object , string $capability ) :bool => $object === '/medias' && in_array( $capability , $granted , true )
            ) ;

            $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        }

        return $controller ;
    }

    private function request( ?string $userId = 'u42' ) :Request
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias' ) ;

        return $userId === null ? $request : $request->withAttribute( RequestAttribute::USER_ID , $userId ) ;
    }

    /**
     * Calls the protected hook, as the list, the count and the reading of a media do.
     *
     * @param array<string, mixed> $init
     *
     * @return array<string, mixed>
     */
    private function prepare( MediasController $controller , ?Request $request , array $init = [] ) :array
    {
        new ReflectionClass( MediasController::class )->getMethod( 'beforeModelCall' )->invokeArgs( $controller , [ $request , &$init ] ) ;

        return $init ;
    }

    public function testReadsTheCataloguesItHoldsTheCapabilityOf() :void
    {
        $controller = $this->controller( [ 'catalogue.posters' , 'catalogue.invoices' ] ) ;

        $this->assertSame( [ 'posters' , 'invoices' ] , $controller->readableCatalogues( $this->request() ) ) ;
    }

    public function testACapabilityOfAnUndeclaredCatalogueOpensNothing() :void
    {
        $controller = $this->controller( [ 'catalogue.archives' ] ) ;

        $this->assertSame( [] , $controller->readableCatalogues( $this->request() ) ) ;
    }

    public function testClosedWithoutAUserAnEnforcerOrARequest() :void
    {
        $all = [ 'catalogue.posters' , 'catalogue.datasheets' , 'catalogue.invoices' ] ;

        $this->assertSame( [] , $this->controller( $all  )->readableCatalogues( $this->request( null ) ) ) ;
        $this->assertSame( [] , $this->controller( null  )->readableCatalogues( $this->request() ) ) ;
        $this->assertSame( [] , $this->controller( $all  )->readableCatalogues( null ) ) ;
    }

    public function testEveryQueryKeepsOnlyTheReadableCatalogues() :void
    {
        $init = $this->prepare( $this->controller( [ 'catalogue.datasheets' ] ) , $this->request() ) ;

        $this->assertSame( [ self::CONDITION , self::OPEN , self::OUT_OF_TRASH ] , $init[ Arango::CONDITIONS ] ) ;
        $this->assertSame( [ 'mediasCatalogues' => [ 'datasheets' ] ] , $init[ Arango::BINDS ] ) ;
    }

    public function testNoReadableCatalogueMatchesNoMedia() :void
    {
        $init = $this->prepare( $this->controller() , $this->request() ) ;

        $this->assertSame( [ self::CONDITION , self::OPEN , self::OUT_OF_TRASH ] , $init[ Arango::CONDITIONS ] ) ;
        $this->assertSame( [ 'mediasCatalogues' => [] ] , $init[ Arango::BINDS ] ) ;
    }

    public function testTheRuleIsAddedToTheConditionsOfTheCaller() :void
    {
        $init = $this->prepare
        (
            $this->controller( [ 'catalogue.posters' ] ) ,
            $this->request() ,
            [ Arango::CONDITIONS => [ 'doc.nature == @nature' ] , Arango::BINDS => [ 'nature' => 'hosted' ] ]
        ) ;

        $this->assertSame( [ 'doc.nature == @nature' , self::CONDITION , self::OPEN , self::OUT_OF_TRASH ] , $init[ Arango::CONDITIONS ] ) ;
        $this->assertSame( [ 'nature' => 'hosted' , 'mediasCatalogues' => [ 'posters' ] ] , $init[ Arango::BINDS ] ) ;
    }

    public function testASingleConditionOfTheCallerIsKept() :void
    {
        $init = $this->prepare( $this->controller() , $this->request() , [ Arango::CONDITIONS => 'doc.nature == "remote"' , Arango::BINDS => null ] ) ;

        $this->assertSame( [ 'doc.nature == "remote"' , self::CONDITION , self::OPEN , self::OUT_OF_TRASH ] , $init[ Arango::CONDITIONS ] ) ;
    }

    public function testAQueryOfTheTrashKeepsTheTrash() :void
    {
        $init = $this->prepare( $this->controller() , $this->request() , [ Arango::CONDITIONS => [ 'doc.trashed != null' ] ] ) ;

        $this->assertSame( [ 'doc.trashed != null' , self::CONDITION , self::OPEN ] , $init[ Arango::CONDITIONS ] ) ;
    }

    public function testEveryMediaOfTheTrashTellsWhenItGoes() :void
    {
        $result = [ null , '1' , (object) [ Schema::_KEY => '2' , 'catalogue' => 'posters' , 'trashed' => '2027-01-02T10:00:00Z' ] ] ;
        $init   = [ Arango::CONDITIONS => [ mediaTrashCondition( true ) ] ] ;

        new ReflectionClass( MediasController::class )->getMethod( 'afterModelCall' )->invokeArgs( $this->controller() , [ $this->request() , &$init , &$result ] ) ;

        $this->assertSame( [ null , '1' ] , array_slice( $result , 0 , 2 ) , 'a row that is no media is left as it is' ) ;
        $this->assertIsObject( $result[ 2 ] ) ;
        $this->assertSame( '2027-02-01T10:00:00Z' , $result[ 2 ]->purgeDate ?? null , 'thirty days after' ) ;
    }

    public function testTheRuleIsAddedOnce() :void
    {
        $controller = $this->controller( [ 'catalogue.posters' ] ) ;

        $once  = $this->prepare( $controller , $this->request() ) ;
        $twice = $this->prepare( $controller , $this->request() , $once ) ;

        $this->assertSame( $once , $twice ) ;
    }

    public function testTheControllerNeedsTheRegisterOfTheCatalogues() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasController( ControllerContainer::create() , [] ) ;
    }

    public function testTheRegisterMayBeAServiceOfTheContainer() :void
    {
        $catalogues = new Catalogues() ;
        $controller = new MediasController( ControllerContainer::create( [ Catalogues::class => $catalogues ] ) , [ MediasController::CATALOGUES => Catalogues::class ] ) ;

        $this->assertSame( $catalogues , new ReflectionClass( MediasController::class )->getProperty( 'catalogues' )->getValue( $controller ) ) ;
    }

    public function testTheWayInAndTheStoragesMayBeServicesOfTheContainer() :void
    {
        $catalogues = new Catalogues() ;
        $storages   = new Storages() ;
        $recorder   = new MediaRecorder( $catalogues , $storages , new MediaRecordsModel() ) ;

        $controller = new MediasController
        (
            ControllerContainer::create( [ MediaRecorder::class => $recorder , Storages::class => $storages ] ) ,
            [
                MediasController::CATALOGUES => $catalogues ,
                MediasController::RECORDER   => MediaRecorder::class ,
                MediasController::STORAGES   => Storages::class ,
            ]
        ) ;

        $reflection = new ReflectionClass( MediasController::class ) ;

        $this->assertSame( $recorder , $reflection->getProperty( 'recorder' )->getValue( $controller ) ) ;
        $this->assertSame( $storages , $reflection->getProperty( 'storages' )->getValue( $controller ) ) ;
    }

    public function testWithoutTheWayInNothingCanBeSent() :void
    {
        $controller = new MediasController( ControllerContainer::create() , [ MediasController::CATALOGUES => new Catalogues() ] ) ;

        $this->expectException( LogicException::class ) ;

        $controller->post( $this->request() ) ;
    }

    public function testTheMethodsOfTheRoutesAreNamed() :void
    {
        $reflection = new ReflectionClass( MediasController::class ) ;

        $this->assertSame( 'content' , MediasController::CONTENT ) ;
        $this->assertSame( 'purge'   , MediasController::PURGE   ) ;
        $this->assertSame( 'restore' , MediasController::RESTORE ) ;
        $this->assertSame( 'trash'   , MediasController::TRASH   ) ;

        foreach ( [ MediasController::CONTENT , MediasController::PURGE , MediasController::RESTORE , MediasController::TRASH ] as $method )
        {
            $this->assertTrue( $reflection->getMethod( $method )->isPublic() ) ;
        }
    }

    public function testWithoutTheWayOutNothingIsPurged() :void
    {
        $controller = new MediasController( ControllerContainer::create() , [ MediasController::CATALOGUES => new Catalogues() ] ) ;

        $this->expectException( LogicException::class ) ;

        $controller->purge( $this->request() , new Response() , [ 'id' => '1' ] ) ;
    }

    public function testWithoutTheStoragesNoContentIsReturned() :void
    {
        $controller = new MediasController( ControllerContainer::create() , [ MediasController::CATALOGUES => new Catalogues() ] ) ;

        $this->expectException( LogicException::class ) ;

        $controller->content( $this->request() , new Response() , [ 'id' => '1' ] ) ;
    }
}
