<?php

namespace tests\oihana\medias ;

use ZipArchive ;

use oihana\files\exceptions\FileException ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaScanVerdict ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\MediaDepositExaminer ;
use oihana\medias\MediaFileExaminer ;
use oihana\medias\MediaScan ;
use oihana\medias\MediaSecurity ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaFileExaminer} : what becomes of a file sent by someone who has an account.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaFileExaminer::class )]
final class MediaFileExaminerTest extends TestCase
{
    private string $directory ;

    private MemoryLogger $logger ;

    private FakeMediaScanner $scanner ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/media-file-examiner-' . bin2hex( random_bytes( 6 ) ) ;
        $this->logger    = new MemoryLogger() ;
        $this->scanner   = new FakeMediaScanner() ;

        mkdir( $this->directory , 0700 , true ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * The examiner, with a catalogue whose files are examined and one whose files are not.
     */
    private function examiner( bool $logged = true ) :MediaFileExaminer
    {
        $catalogues = new Catalogues
        ([
            new Catalogue( 'files' , 'Files' , [ 'text/plain' ] , 65536 ) ,
            new Catalogue( 'films' , 'Films' , [ 'text/plain' ] , 65536 , security : new MediaSecurity( scan : false ) ) ,
        ]) ;

        return new MediaFileExaminer( $catalogues , $this->scanner , $logged ? $this->logger : null ) ;
    }

    private function file( string $content = 'Hello' ) :string
    {
        $file = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) ;

        file_put_contents( $file , $content ) ;

        return $file ;
    }

    /**
     * The refusal of a file.
     */
    private function refusal( bool $logged = true ) :MediaRejectedException
    {
        try
        {
            $this->examiner( $logged )->examine( 'files' , $this->file() , 'prices.xlsx' , '9001' ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $rejection ;
        }

        $this->fail( 'The file was not refused.' ) ;
    }

    public function testACleanFileSaysNothing() :void
    {
        $this->examiner()->examine( 'files' , $this->file() ) ;

        $this->assertSame( [ 'Hello' ] , $this->scanner->files ) ;
        $this->assertSame( [] , $this->logger->lines ) ;
    }

    public function testAnInfectedFileIsRefusedAndTheJournalNamesWhatWasFound() :void
    {
        $this->scanner->says = new MediaScan( MediaScanVerdict::INFECTED , 'Win.Test.Sample-1' ) ;

        $refusal = $this->refusal() ;

        $this->assertSame( [ MediaRejection::INFECTED , 'files' , [] ] , [ $refusal->reason , $refusal->catalogue , $refusal->details ] ) ;
        $this->assertStringNotContainsString( 'Win.Test' , $refusal->getMessage() , 'the journal only' ) ;
        $this->assertSame
        (
            [ [ 'warning' , 'The antivirus found "Win.Test.Sample-1" in a file sent, which is refused.' , [ 'catalogue' => 'files' , 'file' => 'prices.xlsx' , 'sender' => '9001' ] ] ] ,
            $this->logger->lines
        ) ;
    }

    public function testAnAntivirusThatDoesNotAnswerRefusesTheFileForNow() :void
    {
        $this->scanner->works = false ;

        $refusal = $this->refusal() ;

        $this->assertSame( [ MediaRejection::SCANNER_UNAVAILABLE , 'files' ] , [ $refusal->reason , $refusal->catalogue ] ) ;
        $this->assertNotNull( $refusal->getPrevious() ) ;
        $this->assertSame( [ 'error' ] , array_column( $this->logger->lines , 0 ) ) ;
        $this->assertStringEndsWith( 'The examiner is stopped.' , $this->logger->lines[ 0 ][ 1 ] ) ;
    }

    public function testAFileNothingLooksIntoIsNotRefusedAndTheJournalSaysSo() :void
    {
        $this->scanner->says = new MediaScan( MediaScanVerdict::UNEXAMINED , 'Heuristics.Encrypted.PDF' ) ;

        $file = $this->file() ;

        $this->examiner()->examine( 'files' , $file ) ;

        $this->assertSame
        (
            [ [ 'notice' , 'The antivirus could not examine a file sent whole, which is not refused for it : "Heuristics.Encrypted.PDF".' , [ 'catalogue' => 'files' , 'file' => $file , 'sender' => null ] ] ] ,
            $this->logger->lines
        ) ;
    }

    public function testAFileCalledCleanThatMayNotHaveBeenReadIsTold() :void
    {
        $file = $this->directory . '/plans.zip' ;
        $zip  = new ZipArchive() ;

        $zip->open( $file , ZipArchive::CREATE ) ;
        $zip->addFromString( 'plan.txt' , "Rar!\x1A\x07\x01\x00" ) ;
        $zip->close() ;

        $this->examiner()->examine( 'files' , $file ) ;

        $this->assertCount( 1 , $this->logger->lines ) ;
        $this->assertStringContainsString( MediaDepositExaminer::OPAQUE , $this->logger->lines[ 0 ][ 1 ] ) ;
    }

    public function testACatalogueMayHaveItsFilesLeftAlone() :void
    {
        $this->scanner->says = new MediaScan( MediaScanVerdict::INFECTED , 'Win.Test.Sample-1' ) ;

        $this->examiner()->examine( 'films' , $this->file() ) ;

        $this->assertSame( [] , $this->scanner->files , 'the antivirus is not asked' ) ;
    }

    public function testACatalogueThatSaysNothingOrIsNotKnownHasItsFilesExamined() :void
    {
        $examiner = $this->examiner() ;

        $this->assertSame( [ true , false , true ] , array_map( $examiner->examines( ... ) , [ 'files' , 'films' , 'unknown' ] ) ) ;
    }

    public function testAFileThatCannotBeReadIsNotLetIn() :void
    {
        $this->scanner->error = new FileException( 'Broken.' ) ;

        $this->expectException( FileException::class ) ;

        $this->examiner()->examine( 'files' , $this->file() ) ;
    }

    public function testWithoutAJournalTheRulesAreTheSame() :void
    {
        $this->scanner->says = new MediaScan( MediaScanVerdict::UNEXAMINED , 'Heuristics.Encrypted.PDF' ) ;
        $this->examiner( false )->examine( 'files' , $this->file() ) ;

        $this->scanner->says = new MediaScan( MediaScanVerdict::INFECTED , 'Win.Test.Sample-1' ) ;
        $this->assertSame( MediaRejection::INFECTED , $this->refusal( false )->reason ) ;

        $this->scanner->works = false ;
        $this->assertSame( MediaRejection::SCANNER_UNAVAILABLE , $this->refusal( false )->reason ) ;
    }
}
