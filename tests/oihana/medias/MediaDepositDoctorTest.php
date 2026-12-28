<?php

namespace tests\oihana\medias ;

use oihana\medias\Catalogues ;
use oihana\medias\exceptions\MediaScannerUnavailableException ;
use oihana\medias\MediaDepositDoctor ;
use oihana\medias\MediaDoctor ;
use oihana\medias\MediaScan ;
use oihana\medias\MediaScanner ;
use oihana\medias\Storages ;

use PharData ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\Attributes\RequiresPhpExtension ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaDepositDoctor} : an examiner badly set is told, rather than trusted.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaDepositDoctor::class )]
final class MediaDepositDoctorTest extends TestCase
{
    use MediaDepositsFixtureTrait ;

    /**
     * What the examiner says of the test virus, the encrypted archive, the deep one and the large one, when it is well set.
     */
    private const array SOUND = [ 'infected' , 'unexamined' , 'unexamined' , 'infected' ] ;

    protected function setUp() :void
    {
        $this->openRoom() ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->files ) ;
    }

    /**
     * The checks of an examiner that says these verdicts, in turn.
     *
     * @param list<string> $verdicts
     */
    private function doctor( array $verdicts = self::SOUND ) :MediaDepositDoctor
    {
        return new MediaDepositDoctor( $this->room() , new class( $this->scanner , $verdicts ) implements MediaScanner
        {
            /**
             * @param list<string> $verdicts
             */
            public function __construct( private readonly FakeMediaScanner $scanner , private array $verdicts )
            {
            }

            public function scan( string $file ) :MediaScan
            {
                $verdict = array_shift( $this->verdicts ) ?? 'clean' ;

                $this->scanner->says = new MediaScan( $verdict , $verdict === 'clean' ? null : 'Something' ) ;

                return $this->scanner->scan( $file ) ;
            }

            public function version() :string
            {
                return $this->scanner->version() ;
            }
        } ) ;
    }

    public function testAnExaminerWellSetSaysNothing() :void
    {
        $before = glob( sys_get_temp_dir() . '/media-scan-*' ) ;

        $this->assertSame( [] , $this->doctor()->alerts() ) ;
        $this->assertCount( 4 , $this->scanner->files ) ;
        $this->assertStringContainsString( 'ANTIVIRUS-TEST-FILE' , $this->scanner->files[ 0 ] ) ;
        $this->assertSame( 68 , strlen( $this->scanner->files[ 0 ] ) , 'the test file, to the byte' ) ;
        $this->assertSame( 'PK' , substr( $this->scanner->files[ 1 ] , 0 , 2 ) ) ;
        $this->assertSame( 120 , substr_count( $this->scanner->files[ 2 ] , "PK\x05\x06" ) ) ;
        $this->assertLessThan( 100000 , strlen( $this->scanner->files[ 3 ] ) , 'sent small' ) ;
        $this->assertStringStartsWith( "PK\x03\x04" , $this->scanner->files[ 3 ] ) ;
        $this->assertSame( $before , glob( sys_get_temp_dir() . '/media-scan-*' ) , 'nothing is left' ) ;
    }

    public function testTheVirusOfTheLargeFileIsAFileOfItsOwnAtItsEnd() :void
    {
        $this->doctor()->alerts() ;

        $zip = $this->files . '/large.zip' ;
        $tar = $this->files . '/archive.tar' ;

        file_put_contents( $zip , $this->scanner->files[ 3 ] ) ;
        file_put_contents( $tar , (string) file_get_contents( 'zip://' . $zip . '#archive.tar' ) ) ;

        $sizes = [] ;

        foreach ( new PharData( $tar ) as $file )
        {
            $sizes[ $file->getFilename() ] = $file->getSize() ;
        }

        $this->assertSame( [ 'eicar.txt' => 68 , 'first.txt' => 14155776 , 'second.txt' => 14155776 ] , $sizes ) ;
        $this->assertSame( $this->scanner->files[ 0 ] , file_get_contents( 'phar://' . $tar . '/eicar.txt' ) , 'known at the start of a file only' ) ;
        $this->assertGreaterThan( 25 * 1024 ** 2 , strpos( (string) file_get_contents( $tar ) , $this->scanner->files[ 0 ] ) , 'after the size where the file is cut' ) ;
    }

    public function testALargeFileGivenUpOnIsNotTold() :void
    {
        $this->assertSame( [] , $this->doctor( [ 'infected' , 'unexamined' , 'unexamined' , 'unexamined' ] )->alerts() , 'it says so : the file is held' ) ;
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function settings() :array
    {
        return
        [
            'no virus is known'               => [ [ 'clean'    , 'unexamined' , 'unexamined' , 'infected' ] , 'the test virus'                ] ,
            'an encrypted archive is trusted' => [ [ 'infected' , 'clean'      , 'unexamined' , 'infected' ] , 'AlertEncrypted yes'            ] ,
            'a deep archive is trusted'       => [ [ 'infected' , 'unexamined' , 'clean'      , 'infected' ] , 'AlertExceedsMax yes'           ] ,
            'a large file is cut'             => [ [ 'infected' , 'unexamined' , 'unexamined' , 'clean'    ] , 'MaxFileSize above MaxScanSize' ] ,
        ] ;
    }

    /**
     * @param list<string> $verdicts
     */
    #[DataProvider( 'settings' )]
    public function testAMissingSettingIsTold( array $verdicts , string $told ) :void
    {
        $alerts = $this->doctor( $verdicts )->alerts() ;

        $this->assertCount( 1 , $alerts ) ;
        $this->assertStringContainsString( $told , $alerts[ 0 ] ) ;
        $this->assertStringContainsString( '"clean"' , $alerts[ 0 ] ) ;
    }

    public function testAnExaminerThatStopsIsTold() :void
    {
        $this->scanner->works = false ;

        $this->assertSame( [ 'The antivirus does not answer. The files sent by the share links wait ; those sent into a catalogue whose files are examined are refused : The examiner is stopped.' ] , $this->doctor()->alerts() ) ;

        $this->scanner->works = true ;
        $this->scanner->error = new MediaScannerUnavailableException( 'Too many calls.' ) ;

        $this->assertCount( 4 , $this->doctor()->alerts() ) ;
    }

    /**
     * A file cut would be examined as another one : it is not. A process may write no more than its limit, as on a full disk.
     */
    #[RequiresPhpExtension( 'pcntl' )]
    public function testATestFileThatCannotBeWrittenIsToldAndNotExamined() :void
    {
        $doctor = $this->doctor() ;
        $before = glob( sys_get_temp_dir() . '/media-scan-*' ) ;
        $limits = (array) posix_getrlimit( POSIX_RLIMIT_FSIZE ) ;

        [ $soft , $hard ] = array_map( static fn( mixed $limit ) :int => is_int( $limit ) ? $limit : POSIX_RLIMIT_INFINITY , $limits ) ;

        pcntl_signal( SIGXFSZ , SIG_IGN ) ;
        posix_setrlimit( POSIX_RLIMIT_FSIZE , 10 , $hard ) ;

        try
        {
            $alerts = @$doctor->alerts() ;
        }
        finally
        {
            posix_setrlimit( POSIX_RLIMIT_FSIZE , $soft , $hard ) ;
            pcntl_signal( SIGXFSZ , SIG_DFL ) ;
        }

        $this->assertSame( array_fill( 0 , 4 , 'The examiner of the files sent by the share links cannot be checked : The temporary file cannot be written.' ) , $alerts ) ;
        $this->assertSame( [] , $this->scanner->files ) ;
        $this->assertSame( $before , glob( sys_get_temp_dir() . '/media-scan-*' ) , 'nothing is left' ) ;
    }

    public function testFilesThatWaitTooLongAreTold() :void
    {
        $this->send() ;

        $this->now = '2027-01-12T08:30:00Z' ;

        $this->assertSame( [] , $this->doctor()->alerts() , 'half an hour, not more' ) ;

        $this->now = '2027-01-12T08:30:01Z' ;

        $this->assertSame( [ '1 file(s) sent by the share links have waited for more than 30 minutes to be examined.' ] , $this->doctor()->alerts() ) ;

        $key = (string) array_key_first( $this->waiting->deposits ) ;

        $this->waiting->deposits[ $key ] = [ ...$this->waiting->deposits[ $key ] , 'examined' => '2027-01-12T07:00:00Z' , 'reason' => 'catalogueFull' ] ;

        $this->assertSame( [] , $this->doctor()->alerts() , 'it was examined : it waits for some room' ) ;
    }

    public function testTheDiagnosisOfTheLibraryTellsThem() :void
    {
        $library = fn( ?MediaDepositDoctor $deposits ) :MediaDoctor => new MediaDoctor( new Catalogues( [] ) , new Storages( [] ) , new MediaDoctorModel() , deposits : $deposits ) ;

        $doctor = $library( $this->doctor( [ 'infected' , 'clean' , 'unexamined' , 'infected' ] ) ) ;
        $alerts = $doctor->alerts( $diagnosis = $doctor->diagnose() ) ;

        $this->assertCount( 1 , $alerts ) ;
        $this->assertStringContainsString( 'AlertEncrypted yes' , $alerts[ 0 ] ) ;
        $this->assertSame( $alerts , $doctor->alerts( $diagnosis ) , 'the files are examined once by diagnosis' ) ;
        $this->assertNull( $library( null )->diagnose()->deposits , 'without it, not looked for' ) ;
    }
}
