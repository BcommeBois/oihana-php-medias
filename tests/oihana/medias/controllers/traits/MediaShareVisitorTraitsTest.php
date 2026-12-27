<?php

namespace tests\oihana\medias\controllers\traits ;

use Closure ;
use Imagick ;
use ImagickPixel ;
use InvalidArgumentException ;
use Stringable ;
use ZipArchive ;

use DI\Container ;

use oihana\arango\enums\Arango ;
use oihana\files\storage\DiskStorage ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\controllers\MediaSharePublicController ;
use oihana\medias\controllers\traits\MediaShareArchiveTrait ;
use oihana\medias\controllers\traits\MediaShareBrowseTrait ;
use oihana\medias\controllers\traits\MediaShareContentTrait ;
use oihana\medias\controllers\traits\MediaShareOpenTrait ;
use oihana\medias\controllers\traits\MediaShareTreeTrait ;
use oihana\medias\enums\MediaShareLinkField ;
use oihana\medias\MediaArchiver ;
use oihana\medias\MediaCopier ;
use oihana\medias\MediaSecurity ;
use oihana\medias\MediaShareEvents ;
use oihana\medias\MediaShareLinkAttempts ;
use oihana\medias\MediaSize ;
use oihana\medias\Storages ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\StreamModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Log\AbstractLogger ;
use Psr\Log\LoggerInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\medias\controllers\ControllerContainer ;
use tests\oihana\medias\MediaCountersTrait ;
use tests\oihana\medias\MediaPublicModel ;
use tests\oihana\medias\MediaShareEventsModel ;
use tests\oihana\medias\MediaShareLinksFixtureTrait ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of the traits of {@see MediaSharePublicController} : the services each of them needs, the last download taken by
 * another visitor at the same instant, and an archive cut on the way.
 *
 * « Decks » (200) holds two images, `beech.png` (100042) then `oak.png` (100046) ; the catalogue of the posters makes a copy.
 *
 * @package tests\oihana\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaSharePublicController::class )]
#[CoversTrait( MediaShareArchiveTrait::class )]
#[CoversTrait( MediaShareBrowseTrait::class )]
#[CoversTrait( MediaShareContentTrait::class )]
#[CoversTrait( MediaShareOpenTrait::class )]
#[CoversTrait( MediaShareTreeTrait::class )]
final class MediaShareVisitorTraitsTest extends TestCase
{
    use MediaCountersTrait ,
        MediaShareLinksFixtureTrait ;

    /**
     * The files of the test : the storages and the work.
     */
    private string $directory ;

    /**
     * The journal of the shares.
     */
    private MediaShareEventsModel $journal ;

    /**
     * What the logger was told.
     *
     * @var list<string>
     */
    private array $logged = [] ;

    private MediaPublicModel $medias ;

    private Storages $storages ;

    protected function setUp() :void
    {
        $this->openLinks() ;

        $this->directory = sys_get_temp_dir() . '/medias-visitor-' . bin2hex( random_bytes( 6 ) ) ;
        $this->journal   = new MediaShareEventsModel() ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;
        mkdir( $this->directory . '/copies'  , 0700 , true ) ;

        $this->storages = new Storages
        (
            [ 'disk' => new DiskStorage( $this->directory . '/storage' ) ] ,
            [ 'disk' => new DiskStorage( $this->directory . '/copies'  ) ]
        ) ;

        $file  = $this->directory . '/beech.png' ;
        $image = new Imagick() ;

        $image->newImage( 40 , 20 , new ImagickPixel( 'white' ) ) ;
        $image->setImageFormat( 'png' ) ;
        $image->writeImage( $file ) ;

        $picture =
        [
            'ancestors'      => [ '200' ] ,
            'catalogue'      => 'posters' ,
            'contentSize'    => filesize( $file ) ,
            'encodingFormat' => 'image/png' ,
            'height'         => 20 ,
            'isPartOf'       => '200' ,
            'nature'         => 'hosted' ,
            'sha256'         => $this->keep( $file ) ,
            'storage'        => 'disk' ,
            'width'          => 40 ,
        ] ;

        $this->medias = new MediaPublicModel
        ([
            '100042' => [ ...$picture , 'name' => 'beech.png' ] ,
            '100046' => [ ...$picture , 'name' => 'oak.png'   ] ,
        ]) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Asks a method of the controller.
     *
     * @param array<string, string> $args  The arguments of the route.
     * @param array<string, string> $query The query of the request.
     */
    private function ask( string $method , array $args , array $query = [] , ?object $medias = null ) :Response
    {
        $controller = new MediaSharePublicController( $this->container() , [ ...$this->options() , MediaSharePublicController::MEDIAS => $medias ?? $this->medias ] ) ;
        $request    = new ServerRequestFactory()->createServerRequest( 'GET' , '/links/x' )->withQueryParams( $query ) ;
        $response   = $controller->{ $method }( $request , new SlimResponse() , $args ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The container of the controller, with a logger that keeps what it is told.
     */
    private function container() :Container
    {
        $logger = new class( function( string $message ) :void { $this->logged[] = $message ; } ) extends AbstractLogger
        {
            public function __construct( private readonly Closure $keep )
            {
            }

            /**
             * @param array<mixed> $context
             */
            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                ( $this->keep )( (string) $message ) ;
            }
        } ;

        return ControllerContainer::create( [ LoggerInterface::class => $logger ] ) ;
    }

    /**
     * Keeps a file in the storage, and returns its key.
     */
    private function keep( string $file ) :string
    {
        $sha256 = (string) hash_file( 'sha256' , $file ) ;

        $this->storages->get( 'disk' )?->put( $sha256 , $file ) ;

        return $sha256 ;
    }

    /**
     * The media, read while another visitor takes the last download of the link `9001`.
     */
    private function mediasReadWhileTheLastDownloadIsTaken() :object
    {
        $taken = function() :void { $this->records->links[ '9001' ][ MediaShareLinkField::DOWNLOADS ] = 1 ; } ;

        return new class( $this->medias , $taken ) implements CountModel , GetModel , ListModel
        {
            public function __construct( private readonly MediaPublicModel $medias , private readonly Closure $taken )
            {
            }

            /**
             * @param array<string, mixed> $init
             */
            public function count( array $init = [] ) :int
            {
                return $this->medias->count( $init ) ;
            }

            /**
             * @param array<string, mixed> $init
             */
            public function exist( array $init = [] ) :bool
            {
                return $this->medias->exist( $init ) ;
            }

            /**
             * @param array<string, mixed> $init
             */
            public function get( array $init = [] ) :?object
            {
                ( $this->taken )() ;

                return $this->medias->get( $init ) ;
            }

            /**
             * @param array<string, mixed> $init
             *
             * @return list<object>
             */
            public function list( array $init = [] ) :array
            {
                ( $this->taken )() ;

                return $this->medias->list( $init ) ;
            }
        } ;
    }

    /**
     * The options of the controller.
     *
     * @return array<string, mixed>
     */
    private function options() :array
    {
        $catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , sizes : [ new MediaSize( 'large' , 30 ) ] , security : new MediaSecurity( [ 'link' ] ) ) ,
        ]) ;

        $copier = new MediaCopier( $catalogues , $this->storages , $this->createStub( StreamModel::class ) , $this->directory ) ;

        return
        [
            MediaSharePublicController::ARCHIVER   => new MediaArchiver( $catalogues , $this->storages , $copier ) ,
            MediaSharePublicController::ATTEMPTS   => new MediaShareLinkAttempts( $this->memcached() , 3 , 86400 ) ,
            MediaSharePublicController::CATALOGUES => $catalogues ,
            MediaSharePublicController::COPIER     => $copier ,
            MediaSharePublicController::EVENTS     => new MediaShareEvents( $this->journal ) ,
            MediaSharePublicController::FOLDERS    => new MediaPublicModel( [ '200' => [ 'name' => 'Decks' , 'isPartOf' => null , 'ancestors' => [] ] ] ) ,
            MediaSharePublicController::LINKS      => $this->links ,
            MediaSharePublicController::MEDIAS     => $this->medias ,
            MediaSharePublicController::STORAGES   => $this->storages ,
            MediaSharePublicController::URL        => 'https://api.example.org/links' ,
        ] ;
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function missingServices() :array
    {
        return
        [
            'the archiver'               => [ MediaSharePublicController::ARCHIVER , null                   , 'needs the archiver'                              ] ,
            'the counter'                => [ MediaSharePublicController::ATTEMPTS , null                   , 'needs the counter of the attempts'               ] ,
            'the address'                => [ MediaSharePublicController::URL      , null                   , 'needs the address of its routes'                 ] ,
            'an empty address'           => [ MediaSharePublicController::URL      , ''                     , 'needs the address of its routes'                 ] ,
            'the model of the folders'   => [ MediaSharePublicController::FOLDERS  , null                   , 'needs the models of the media and of the folders' ] ,
            'the model of the media'     => [ MediaSharePublicController::MEDIAS   , null                   , 'needs the models of the media and of the folders' ] ,
            'a service that is no model' => [ MediaSharePublicController::MEDIAS   , new Catalogues( [] )   , 'needs the models of the media and of the folders' ] ,
        ] ;
    }

    #[DataProvider( 'missingServices' )]
    public function testTheControllerOfAVisitorNeedsItsServices( string $option , mixed $value , string $message ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'The controller of a visitor ' . $message ) ;

        new MediaSharePublicController( $this->container() , [ ...$this->options() , $option => $value ] ) ;
    }

    public function testWithoutAResponseNothingIsSentNorCounted() :void
    {
        $controller = new MediaSharePublicController( $this->container() , $this->options() ) ;
        $token      = $this->tokenOf( $this->link() ) ;
        $request    = new ServerRequestFactory()->createServerRequest( 'GET' , '/links/x' )->withQueryParams( [ 'download' => '1' ] ) ;

        $this->assertNull( $controller->archive( $request , null , [ 'token' => $token ] ) ) ;
        $this->assertNull( $controller->content( $request , null , [ 'token' => $token , Arango::ID => '100042' ] ) ) ;
        $this->assertSame( 0 , $this->records->links[ '9001' ][ MediaShareLinkField::DOWNLOADS ] ?? null ) ;
        $this->assertSame( [] , $this->journal->lines ) ;
    }

    /**
     * @return array<string, array{string, array<string, string>, array<string, string>}>
     */
    public static function downloads() :array
    {
        return
        [
            'a folder' => [ 'archive' , []                       , []                    ] ,
            'a file'   => [ 'content' , [ Arango::ID => '100042' ] , [ 'download' => '1' ] ] ,
        ] ;
    }

    /**
     * The link still had a download when the visitor came in : the count, taken before the file is sent, decides.
     *
     * @param array<string, string> $args
     * @param array<string, string> $query
     */
    #[DataProvider( 'downloads' )]
    public function testTheLastDownloadTakenMeanwhileIsNotGivenTwice( string $method , array $args , array $query ) :void
    {
        $token    = $this->tokenOf( $this->link( fields : [ MediaShareLinkField::MAX_DOWNLOADS => 1 ] ) ) ;
        $response = $this->ask( $method , [ 'token' => $token , ...$args ] , $query , $this->mediasReadWhileTheLastDownloadIsTaken() ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
        $this->assertSame( '' , $response->getHeaderLine( 'Content-Disposition' ) , 'nothing to save' ) ;
        $this->assertSame( 1 , $this->records->links[ '9001' ][ MediaShareLinkField::DOWNLOADS ] ?? null , 'neither counted, nor given back' ) ;
        $this->assertSame( [] , $this->journal->lines ) ;

        $this->records->links[ '9001' ][ MediaShareLinkField::DOWNLOADS ] = 0 ;

        $this->assertSame( 200 , $this->ask( $method , [ 'token' => $token , ...$args ] , $query )->getStatusCode() , 'alone, he gets it' ) ;
    }

    /**
     * The answer has left when the second image fails : the log alone tells it, and the archive does not open.
     */
    public function testAnArchiveCutOnTheWayIsToldToTheLogger() :void
    {
        $broken = $this->directory . '/oak.png' ;

        file_put_contents( $broken , 'no image' ) ;

        $this->medias->documents[ '100046' ][ 'sha256' ] = $this->keep( $broken ) ;

        $response = $this->ask( 'archive' , [ 'token' => $this->tokenOf( $this->link() ) ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( [] , $this->logged , 'nothing failed yet' ) ;

        $archive = $this->directory . '/decks.zip' ;

        file_put_contents( $archive , (string) $response->getBody() ) ;

        $this->assertGreaterThan( 0 , filesize( $archive ) , 'the first image has left' ) ;
        $this->assertNotTrue( new ZipArchive()->open( $archive ) ) ;
        $this->assertCount( 1 , $this->logged ) ;
        $this->assertStringStartsWith( 'The archive of the folder "200", asked for by a share link, is cut : ' , $this->logged[ 0 ] ) ;
    }
}
