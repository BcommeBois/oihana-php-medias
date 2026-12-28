<?php

namespace tests\oihana\medias ;

use Imagick ;
use ImagickPixel ;

use oihana\files\storage\DiskStorage ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\enums\MediaDuplicates ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaProvenance ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaScanVerdict ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\MediaConversion ;
use oihana\medias\MediaFileExaminer ;
use oihana\medias\MediaRecorder ;
use oihana\medias\MediaScan ;
use oihana\medias\MediaSecurity ;
use oihana\medias\Storages ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * The antivirus at the way in : a file enters once it is examined, and one that is refused leaves no trace.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaRecorder::class )]
final class MediaRecorderScanTest extends TestCase
{
    private string $directory ;

    private MemoryLogger $logger ;

    private MediaRecordsModel $model ;

    private FakeMediaScanner $scanner ;

    private DiskStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/media-recorder-scan-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;

        $this->logger  = new MemoryLogger() ;
        $this->model   = new MediaRecordsModel() ;
        $this->scanner = new FakeMediaScanner() ;
        $this->storage = new DiskStorage( $this->directory . '/storage' ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    private function recorder( bool $examined = true ) :MediaRecorder
    {
        $types      = [ 'text/plain' , 'image/webp' ] ;
        $catalogues = new Catalogues
        ([
            new Catalogue( 'files' , 'Files' , $types , 4096 , maxPixels : 1000 , duplicates : MediaDuplicates::REUSE , conversions : [ new MediaConversion( 'image/png' , 'image/webp' , lossless : true ) ] ) ,
            new Catalogue( 'films' , 'Films' , $types , 4096 , maxPixels : 1000 , security : new MediaSecurity( scan : false ) ) ,
        ]) ;

        return new MediaRecorder
        (
            $catalogues ,
            new Storages( [ 'disk' => $this->storage ] ) ,
            $this->model ,
            static fn() :string => '2027-01-12T08:30:00.000Z' ,
            examiner : $examined ? new MediaFileExaminer( $catalogues , $this->scanner , $this->logger ) : null
        ) ;
    }

    private function note( string $content = 'Hello' ) :string
    {
        $file = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) . '.txt' ;

        file_put_contents( $file , $content ) ;

        return $file ;
    }

    private function png( int $width = 20 ) :string
    {
        $file  = $this->directory . '/' . $width . '.png' ;
        $image = new Imagick() ;

        $image->newImage( $width , 10 , new ImagickPixel( 'red' ) ) ;
        $image->setImageFormat( 'png' ) ;
        $image->writeImage( $file ) ;

        return $file ;
    }

    private function infect() :void
    {
        $this->scanner->says = new MediaScan( MediaScanVerdict::INFECTED , 'Win.Test.Sample-1' ) ;
    }

    /**
     * Why a sending is refused, or what is written when it is not.
     *
     * @param array<string, mixed> $fields
     */
    private function sent( string $file , array $fields = [] , string $catalogue = 'files' , string $provenance = MediaProvenance::UPLOADED , bool $examined = false , ?string $filename = null ) :?string
    {
        try
        {
            $this->recorder()->record( $catalogue , $file , $provenance , $fields , filename : $filename , examined : $examined ) ;

            return null ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( [] , $this->model->records , 'no record' ) ;
            $this->assertSame( [] , iterator_to_array( $this->storage->keys() , false ) , 'no file' ) ;

            return $rejection->reason ;
        }
    }

    public function testACleanFileEntersOnceExamined() :void
    {
        $this->assertNull( $this->sent( $this->note() ) ) ;
        $this->assertSame( [ 'Hello' ] , $this->scanner->files ) ;
        $this->assertCount( 1 , $this->model->records ) ;
    }

    public function testAnInfectedFileLeavesNoTraceButInTheJournal() :void
    {
        $this->infect() ;

        $this->assertSame( MediaRejection::INFECTED , $this->sent( $this->note() , [ Schema::NAME => 'Prices' , Schema::AUTHOR => '9001' , Schema::OWNER => '9002' ] , filename : 'prices.txt' ) ) ;
        $this->assertSame( [ [ 'catalogue' => 'files' , 'file' => 'prices.txt' , 'sender' => '9001' ] ] , array_column( $this->logger->lines , 2 ) ) ;
    }

    public function testTheJournalNamesTheServiceThatSendsAndTheNameOfTheMedia() :void
    {
        $this->infect() ;

        $this->sent( $this->note() , [ Schema::NAME => 'Prices' , Schema::AUTHOR => null , MediaProp::SERVICE => '4001' ] ) ;

        $this->assertSame( [ 'Prices' , '4001' ] , [ $this->logger->lines[ 0 ][ 2 ][ 'file' ] , $this->logger->lines[ 0 ][ 2 ][ 'sender' ] ] ) ;
    }

    public function testAnAntivirusThatDoesNotAnswerLetsNothingIn() :void
    {
        $this->scanner->works = false ;

        $this->assertSame( MediaRejection::SCANNER_UNAVAILABLE , $this->sent( $this->note() ) ) ;
    }

    public function testACatalogueWhoseFilesAreLeftAloneTakesThemWithoutTheAntivirus() :void
    {
        $this->scanner->works = false ;

        $this->assertNull( $this->sent( $this->note() , catalogue : 'films' ) ) ;
    }

    /**
     * 🔑 An archive tells how its media came : only the caller says that a file was examined.
     */
    #[TestWith( [ MediaProvenance::DEPOSITED , false , MediaRejection::INFECTED ] )]
    #[TestWith( [ MediaProvenance::DEPOSITED , true  , null                     ] )]
    public function testWhereAFileComesFromDoesNotTellThatItWasExamined( string $provenance , bool $examined , ?string $reason ) :void
    {
        $this->infect() ;

        $this->assertSame( $reason , $this->sent( $this->note() , provenance : $provenance , examined : $examined ) ) ;
        $this->assertCount( $examined ? 0 : 1 , $this->scanner->files ) ;
    }

    public function testAFileTheRulesRefuseIsNotGivenToTheAntivirus() :void
    {
        $this->assertSame( MediaRejection::TOO_LARGE       , $this->sent( $this->note( str_repeat( 'a' , 5000 ) ) ) ) ;
        $this->assertSame( MediaRejection::TOO_MANY_PIXELS , $this->sent( $this->png( 200 ) ) ) ;
        $this->assertSame( [] , $this->scanner->files ) ;
    }

    public function testTheFileReceivedIsExaminedBeforeItIsWrittenInAnotherType() :void
    {
        $before = count( glob( sys_get_temp_dir() . '/media-conversion-*' ) ?: [] ) ;
        $during = null ;

        $this->scanner->during = static function() use ( &$during ) :void { $during = count( glob( sys_get_temp_dir() . '/media-conversion-*' ) ?: [] ) ; } ;

        $file = $this->png() ;

        $this->assertNull( $this->sent( $file ) ) ;
        $this->assertSame( [ file_get_contents( $file ) ] , $this->scanner->files , 'the one received' ) ;
        $this->assertSame( $before , $during , 'nothing is converted yet' ) ;
    }

    public function testAFileAlreadyThereIsExaminedToo() :void
    {
        $this->assertNull( $this->sent( $this->note() ) ) ;
        $this->assertNull( $this->sent( $this->note() ) ) ;

        $this->assertCount( 1 , $this->model->records ) ;
        $this->assertCount( 2 , $this->scanner->files ) ;
    }

    public function testTheCheckExaminesTheFileAndWritesNothing() :void
    {
        $this->infect() ;

        $this->expectExceptionObject( new MediaRejectedException( MediaRejection::INFECTED , 'files' , 'The antivirus found something harmful in the file.' ) ) ;

        $this->recorder()->check( 'files' , $this->note() ) ;
    }

    public function testWithoutAnExaminerNothingIsAsked() :void
    {
        $this->infect() ;

        $this->recorder( false )->record( 'files' , $this->note() , MediaProvenance::UPLOADED ) ;

        $this->assertCount( 1 , $this->model->records ) ;
        $this->assertSame( [] , $this->scanner->files ) ;
    }
}
