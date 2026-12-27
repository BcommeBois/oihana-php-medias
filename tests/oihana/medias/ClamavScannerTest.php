<?php

namespace tests\oihana\medias ;

use InvalidArgumentException ;

use oihana\files\exceptions\FileException ;
use oihana\medias\ClamavScanner ;
use oihana\medias\exceptions\MediaScannerUnavailableException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\Attributes\RequiresPhpExtension ;
use PHPUnit\Framework\TestCase ;

use ReflectionMethod ;

/**
 * Tests of {@see ClamavScanner} : a file is clean only when ClamAV has read it whole and says so. The daemon is a false one
 * ({@see FakeClamd}).
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( ClamavScanner::class )]
final class ClamavScannerTest extends TestCase
{
    /**
     * The scheme of the files that break.
     */
    private const string BROKEN = 'broken' ;

    /**
     * The false daemon of the test.
     */
    private ?FakeClamd $clamd = null ;

    /**
     * The file examined.
     */
    private string $file ;

    /**
     * The process of the daemon a test writes itself.
     *
     * @var resource|null
     */
    private $process = null ;

    protected function setUp() :void
    {
        $this->file = (string) tempnam( sys_get_temp_dir() , 'scan-' ) ;

        file_put_contents( $this->file , 'a plan of the oak street' ) ;
    }

    protected function tearDown() :void
    {
        $this->clamd?->stop() ;

        if ( $this->process !== null )
        {
            proc_terminate( $this->process ) ;
            proc_close( $this->process ) ;
        }

        if ( file_exists( $this->file . '.ctl' ) )
        {
            unlink( $this->file . '.ctl' ) ;
        }

        unlink( $this->file ) ;
    }

    /**
     * The seconds the processor has worked for the tests.
     */
    private static function worked() :float
    {
        $usage = (array) getrusage() ;

        return $usage[ 'ru_utime.tv_sec' ] + $usage[ 'ru_stime.tv_sec' ] + ( $usage[ 'ru_utime.tv_usec' ] + $usage[ 'ru_stime.tv_usec' ] ) / 1e6 ;
    }

    /**
     * The examiner, over a daemon that gives an answer.
     */
    private function scanner( string $answer , int $maxBytes = ClamavScanner::MAX_BYTES , float $timeout = 10 ) :ClamavScanner
    {
        $this->clamd = new FakeClamd( $answer ) ;

        return new ClamavScanner( $this->clamd->address , $maxBytes , $timeout ) ;
    }

    /**
     * A file that passes the checks, then breaks as told.
     *
     * @param string $breaks When it breaks : `measured`, `opened` or `read`.
     */
    private function broken( string $breaks ) :string
    {
        $wrapper = new class
        {
            /**
             * The context PHP gives.
             *
             * @var resource|null
             */
            public $context ;

            public static string $breaks = '' ;

            public function stream_close() :void
            {
            }

            public function stream_eof() :bool
            {
                return false ;
            }

            public function stream_open() :bool
            {
                return self::$breaks !== 'opened' ;
            }

            public function stream_read() :false
            {
                return false ;
            }

            /**
             * Only the checks ask quietly : the measure does not.
             *
             * @return array{mode: int, size: int}|false
             */
            public function url_stat( string $path , int $flags ) :array|false
            {
                return self::$breaks === 'measured' && ( $flags & STREAM_URL_STAT_QUIET ) === 0 ? false : [ 'mode' => 0100644 , 'size' => 24 ] ;
            }
        } ;

        $wrapper::$breaks = $breaks ;

        stream_wrapper_register( self::BROKEN , $wrapper::class ) ;

        return self::BROKEN . '://plan' ;
    }

    /**
     * The examiner, over a daemon of its own.
     *
     * @param string $code What the daemon runs : `$argv[ 1 ]` is the address of a socket it may take, `$argv[ 2 ]` the process of the
     *                     test. It says its address first, on a line, once it listens.
     */
    private function daemon( string $code ) :ClamavScanner
    {
        $process = proc_open( [ PHP_BINARY , '-r' , $code , '--' , 'unix://' . $this->file . '.ctl' , (string) getmypid() ] , [ 1 => [ 'pipe' , 'w' ] ] , $pipes ) ;

        $this->assertIsResource( $process ) ;

        $this->process = $process ;

        return new ClamavScanner( trim( (string) fgets( $pipes[ 1 ] ) ) , timeout : 10 ) ;
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function answers() :array
    {
        return
        [
            'nothing found'            => [ 'stream: OK'                                                     , 'clean'      , null ] ,
            'an answer in pieces'      => [ 'pieces'                                                         , 'clean'      , null ] ,
            'a virus'                  => [ 'stream: Win.Test.Sample-1 FOUND'                                , 'infected'   , 'Win.Test.Sample-1' ] ,
            'another heuristic'        => [ 'stream: Heuristics.Phishing.Email.SpoofedDomain FOUND'          , 'infected'   , 'Heuristics.Phishing.Email.SpoofedDomain' ] ,
            'an archive with a secret' => [ 'stream: Heuristics.Encrypted.Zip FOUND'                         , 'unexamined' , 'Heuristics.Encrypted.Zip' ] ,
            'too large once open'      => [ 'stream: Heuristics.Limits.Exceeded.MaxScanSize FOUND'           , 'unexamined' , 'Heuristics.Limits.Exceeded.MaxScanSize' ] ,
            'too long'                 => [ 'stream: Heuristics.Limits.Exceeded.MaxScanTime FOUND'           , 'unexamined' , 'Heuristics.Limits.Exceeded.MaxScanTime' ] ,
            'above the stream'         => [ 'INSTREAM size limit exceeded. ERROR'                            , 'unexamined' , 'Heuristics.Limits.Exceeded.MaxFileSize' ] ,
        ] ;
    }

    #[DataProvider( 'answers' )]
    public function testAnAnswerGivesAVerdict( string $answer , string $verdict , ?string $threat ) :void
    {
        $scan = $this->scanner( $answer )->scan( $this->file ) ;

        $this->assertSame( [ $verdict , $threat ] , [ $scan->verdict , $scan->threat ] ) ;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function failures() :array
    {
        return
        [
            'an error'                         => [ "stream: Can't allocate memory ERROR" ] ,
            'an error of its disk'             => [ 'Error writing to temporary file ERROR' ] ,
            'an answer of nothing'             => [ '' ] ,
            'an answer that looks like it'     => [ 'stream: OK, or so it seems' ] ,
            'an OK for something else'         => [ 'OK' ] ,
            'an answer cut'                    => [ 'cut' ] ,
            'an answer without end'            => [ 'endless' ] ,
        ] ;
    }

    #[DataProvider( 'failures' )]
    public function testAnyOtherAnswerIsNoVerdict( string $answer ) :void
    {
        $scanner = $this->scanner( $answer ) ;

        $this->expectException( MediaScannerUnavailableException::class ) ;

        $scanner->scan( $this->file ) ;
    }

    /**
     * @return array<string, array{int}>
     */
    public static function sizes() :array
    {
        return
        [
            'an empty file'       => [ 0       ] ,
            'one byte'            => [ 1       ] ,
            'exactly one piece'   => [ 65536   ] ,
            'one byte more'       => [ 65537   ] ,
            'many pieces'         => [ 5000000 ] ,
        ] ;
    }

    /**
     * 🔑 The daemon gives back the hash of what it received.
     */
    #[DataProvider( 'sizes' )]
    public function testEveryByteIsSent( int $size ) :void
    {
        file_put_contents( $this->file , $size < 1 ? '' : random_bytes( $size ) ) ;

        $this->assertSame( hash_file( 'sha256' , $this->file ) , $this->scanner( 'hash' )->scan( $this->file )->threat ) ;
    }

    /**
     * 🔑 An OK that comes before the end of the file says nothing of the rest.
     */
    public function testAnOkGivenTooEarlyIsNoVerdict() :void
    {
        file_put_contents( $this->file , random_bytes( 5000000 ) ) ;

        $scanner = $this->scanner( 'too early' ) ;

        $this->expectException( MediaScannerUnavailableException::class ) ;

        $scanner->scan( $this->file ) ;
    }

    public function testAFileRefusedWhileItIsSentIsUnexamined() :void
    {
        file_put_contents( $this->file , random_bytes( 5000000 ) ) ;

        // A daemon that hangs up may take its answer away : then there is no verdict. It is never clean.

        try
        {
            $this->assertSame( 'unexamined' , $this->scanner( 'too large' )->scan( $this->file )->verdict ) ;
        }
        catch ( MediaScannerUnavailableException $error )
        {
            $this->assertStringContainsString( 'broke off' , $error->getMessage() ) ;
        }
    }

    /**
     * 🔑 A daemon that takes no more of the file still says why : its answer is waited for, and the file is not sent again and
     * again meanwhile. The daemon speaks by datagrams : a piece of the file, too long for one, never leaves.
     */
    public function testTheAnswerOfADaemonThatTakesNoMoreIsWaitedFor() :void
    {
        file_put_contents( $this->file , random_bytes( 5000000 ) ) ;

        $scanner = $this->daemon( <<<'PHP'
            $socket = stream_socket_server( 'udp://127.0.0.1:0' , flags : STREAM_SERVER_BIND ) ;

            echo 'udp://' . stream_socket_get_name( $socket , false ) . "\n" ;

            stream_socket_recvfrom( $socket , 64 , 0 , $caller ) ;
            usleep( 500000 ) ;
            stream_socket_sendto( $socket , "INSTREAM size limit exceeded. ERROR\0" , 0 , $caller ) ;
            PHP ) ;

        $before = self::worked() ;
        $scan   = $scanner->scan( $this->file ) ;

        $this->assertSame( [ 'unexamined' , ClamavScanner::TOO_LARGE ] , [ $scan->verdict , $scan->threat ] ) ;
        $this->assertLessThan( 0.25 , self::worked() - $before , 'it sleeps while it waits' ) ;
    }

    /**
     * The signal comes once the file is sent, while the answer is waited for.
     */
    #[RequiresPhpExtension( 'pcntl' )]
    public function testASignalDoesNotBreakAnExaminationOff() :void
    {
        $received = 0 ;
        $async    = pcntl_async_signals( true ) ;

        pcntl_signal( SIGUSR1 , static function() use ( &$received ) :void { $received++ ; } ) ;

        try
        {
            $scan = $this->daemon( <<<'PHP'
                $server = stream_socket_server( $argv[ 1 ] ) ;

                echo $argv[ 1 ] . "\n" ;

                $client = stream_socket_accept( $server , 60 ) ;

                stream_get_contents( $client , strlen( "zINSTREAM\0" ) + 4 + 24 + 4 ) ; // the command, the length of the file, the file, its end
                usleep( 200000 ) ;
                posix_kill( (int) $argv[ 2 ] , SIGUSR1 ) ;
                usleep( 200000 ) ;
                fwrite( $client , "stream: OK\0" ) ;
                PHP )->scan( $this->file ) ;
        }
        finally
        {
            pcntl_signal( SIGUSR1 , SIG_DFL ) ;
            pcntl_async_signals( $async ) ;
        }

        $this->assertSame( 1 , $received ) ;
        $this->assertTrue( $scan->isClean() ) ;
    }

    /**
     * 🔑 Without the last piece, a length of zero, the daemon never gives a verdict on what it received.
     */
    public function testAFileThatChangesIsNeverSentWhole() :void
    {
        $pieces = new ReflectionMethod( ClamavScanner::class , 'chunks' )->invoke( new ClamavScanner() , $this->file , 25 ) ;
        $sent   = [] ;

        $this->assertIsIterable( $pieces ) ;

        try
        {
            foreach ( $pieces as $piece )
            {
                $sent[] = $piece ;
            }

            $this->fail( 'The file is not the one that was measured.' ) ;
        }
        catch ( FileException )
        {
            $this->assertSame( [ "\0\0\0\x18a plan of the oak street" ] , $sent ) ;
        }
    }

    public function testAFileAboveTheLimitIsNotSent() :void
    {
        $scan = new ClamavScanner( 'unix:///nowhere/clamd' , 23 )->scan( $this->file ) ;

        $this->assertSame( [ 'unexamined' , 'Heuristics.Limits.Exceeded.MaxFileSize' ] , [ $scan->verdict , $scan->threat ] , 'no daemon was asked' ) ;
        $this->assertTrue( $this->scanner( 'stream: OK' , 24 )->scan( $this->file )->isClean() , 'just the limit' ) ;
    }

    public function testADaemonThatSaysNothingIsNotWaitedForLong() :void
    {
        $scanner = $this->scanner( 'silence' , timeout : 0.3 ) ;
        $start   = hrtime( true ) ;

        try
        {
            $scanner->scan( $this->file ) ;
            $this->fail( 'A daemon that says nothing gives no verdict.' ) ;
        }
        catch ( MediaScannerUnavailableException )
        {
            $this->assertLessThan( 3 , ( hrtime( true ) - $start ) / 1e9 ) ;
        }
    }

    public function testADaemonThatIsStoppedIsNoVerdict() :void
    {
        $scanner = new ClamavScanner( 'unix:///nowhere/clamd' ) ;

        foreach ( [ fn() => $scanner->scan( $this->file ) , fn() => $scanner->version() ] as $call )
        {
            try
            {
                $call() ;
                $this->fail( 'A daemon that is stopped does not answer.' ) ;
            }
            catch ( MediaScannerUnavailableException $error )
            {
                $this->assertStringStartsWith( 'clamd does not answer' , $error->getMessage() ) ;
            }
        }
    }

    public function testAFileThatIsMissingIsNotClean() :void
    {
        $this->expectException( FileException::class ) ;

        $this->scanner( 'stream: OK' )->scan( $this->file . '-gone' ) ;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function breaks() :array
    {
        return
        [
            'gone before it is measured' => [ 'measured' , 'The size of the file to examine cannot be read.' ] ,
            'gone before it is opened'   => [ 'opened'   , 'The file to examine cannot be opened.'           ] ,
            'a disk that fails'          => [ 'read'     , 'The file to examine cannot be read whole.'       ] ,
        ] ;
    }

    /**
     * 🔑 The daemon would say that all is well : the file is not clean for all that.
     */
    #[DataProvider( 'breaks' )]
    public function testAFileThatCannotBeReadIsNotClean( string $breaks , string $message ) :void
    {
        $scanner = $this->scanner( 'stream: OK' ) ;

        try
        {
            @$scanner->scan( $this->broken( $breaks ) ) ;
            $this->fail( 'The file cannot be examined.' ) ;
        }
        catch ( FileException $error )
        {
            $this->assertSame( $message , $error->getMessage() ) ;
        }
        finally
        {
            stream_wrapper_unregister( self::BROKEN ) ;
        }
    }

    public function testTheVersionIsThatOfTheDaemon() :void
    {
        $this->assertSame( 'ClamAV 1.4.6/27860/Tue Dec 22 08:24:11 2026' , $this->scanner( 'stream: OK' )->version() ) ;
    }

    public function testAnotherAnswerIsNoVersion() :void
    {
        $scanner = $this->scanner( 'mute version' ) ;

        $this->expectException( MediaScannerUnavailableException::class ) ;

        $scanner->version() ;
    }

    /**
     * @return array<string, array{string, int, float, float}>
     */
    public static function unreadable() :array
    {
        return
        [
            'no address'         => [ ''          , 1 , 1.0 , 1.0 ] ,
            'no byte'            => [ 'unix:///a' , 0 , 1.0 , 1.0 ] ,
            'no time to examine' => [ 'unix:///a' , 1 , 0.0 , 1.0 ] ,
            'no time to connect' => [ 'unix:///a' , 1 , 1.0 , 0.0 ] ,
        ] ;
    }

    #[DataProvider( 'unreadable' )]
    public function testWhatCannotWorkIsRefused( string $address , int $maxBytes , float $timeout , float $connectTimeout ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new ClamavScanner( $address , $maxBytes , $timeout , $connectTimeout ) ;
    }
}
