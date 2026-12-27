<?php

namespace tests\oihana\medias\controllers\traits ;

use ReflectionClass ;

use oihana\auth\CapabilityEnforcerInterface ;
use oihana\enums\http\RequestAttribute ;
use oihana\medias\controllers\MediaShareEventsController ;
use oihana\medias\controllers\traits\MediaShareJournalTrait ;
use oihana\medias\enums\MediaShareEventType ;
use oihana\medias\enums\MediaShareRole ;
use oihana\medias\MediaShareEvents ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\medias\MediaShareEventsModel ;
use tests\oihana\medias\MediaShareLinksFixtureTrait ;

/**
 * Tests of {@see MediaShareJournalTrait} : the owner of a media reads the journal of a share another made of it.
 *
 * Lea ({@see self::USER}), who calls, owns the media 100042 ; Paul ({@see self::OTHER_USER}) shares it with Max (73007), who
 * opens it.
 *
 * @package tests\oihana\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareEventsController::class )]
#[CoversTrait( MediaShareJournalTrait::class )]
final class MediaShareJournalTraitTest extends TestCase
{
    use MediaAccountsStubTrait ,
        MediaShareLinksFixtureTrait ;

    /**
     * Who the media is shared with.
     */
    private const string READER = '73007' ;

    private MediaShareEvents $events ;

    protected function setUp() :void
    {
        $this->openLinks() ;

        $this->events = new MediaShareEvents( new MediaShareEventsModel() ) ;

        $this->events->writeOf( MediaShareEventType::FILE_READ , self::READER , $this->shares->object( 'media' , '100042' ) ?? (object) [] , '192.0.2.8' ) ;
    }

    /**
     * Reads, as Lea, the journal of the share Paul made with a role : its status, and its lines.
     *
     * @return array{0: int, 1: array<mixed>}
     */
    private function journalOf( string $role ) :array
    {
        $this->edges->edges[ '500' ] = [ '_key' => '500' , '_from' => 'medias/100042' , '_to' => 'users/' . self::READER , 'role' => $role , 'author' => self::OTHER_USER , 'catalogue' => 'posters' ] ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback( static fn( string $userId , string $object , string $capability ) :bool => $capability === 'catalogue.posters' ) ;

        $reflection = new ReflectionClass( MediaShareEventsController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $this->catalogues ) ;
        $reflection->getProperty( 'events'             )->setValue( $controller , $this->events ) ;
        $reflection->getProperty( 'links'              )->setValue( $controller , $this->links ) ;
        $reflection->getProperty( 'readShares'         )->setValue( $controller , $this->shares ) ;
        $reflection->getProperty( 'shares'             )->setValue( $controller , $this->shares ) ;

        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/shares/500/events' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
        $response = $this->withAccounts( $controller )->share( $request , new SlimResponse() , [ 'id' => '500' ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $json   = json_decode( (string) $response->getBody() , true ) ;
        $result = is_array( $json ) ? ( $json[ 'result' ] ?? null ) : null ;

        return [ $response->getStatusCode() , is_array( $result ) ? $result : [] ] ;
    }

    public function testTheOwnerOfAMediaReadsWhoSawItWithoutTheAddresses() :void
    {
        [ $status , $lines ] = $this->journalOf( MediaShareRole::VIEW ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( [ MediaShareEventType::FILE_READ ] , array_column( $lines , 'additionalType' ) ) ;
        $this->assertSame( [] , array_column( $lines , 'ip' ) , 'as the author of the share' ) ;
    }

    public function testAShareThatGivesMoreThanTheSightIsNotReadByTheOwner() :void
    {
        $this->assertSame( [ 403 , [] ] , $this->journalOf( MediaShareRole::CONTRIBUTE ) ) ;
    }
}
