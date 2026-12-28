<?php

namespace tests\oihana\medias ;

use oihana\files\storage\DiskStorage ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\enums\MediaNature ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaScanVerdict ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\MediaFileExaminer ;
use oihana\medias\MediaMover ;
use oihana\medias\MediaScan ;
use oihana\medias\MediaSecurity ;
use oihana\medias\Storages ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * The antivirus at a move : a catalogue whose files are not examined is no way round into one whose files are.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaMover::class )]
final class MediaMoverScanTest extends TestCase
{
    private const string FILM = 'a film' ;

    private const string VTT = "WEBVTT\n\n00:01.000 --> 00:04.000\nHello\n" ;

    private string $directory ;

    private MemoryLogger $logger ;

    private MediaMoverModel $model ;

    private FakeMediaScanner $scanner ;

    private RoomStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/media-mover-scan-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;

        $this->logger  = new MemoryLogger() ;
        $this->model   = new MediaMoverModel() ;
        $this->scanner = new FakeMediaScanner() ;
        $this->storage = new RoomStorage( new DiskStorage( $this->directory . '/storage' ) ) ;

        $this->model->records[ '100042' ] =
        [
            Schema::CONTENT_SIZE    => strlen( self::FILM ) ,
            Schema::ENCODING_FORMAT => 'video/mp4' ,
            Schema::SHA256          => $this->store( self::FILM ) ,
            MediaProp::CATALOGUE    => 'films' ,
            MediaProp::COMPANIONS   =>
            [
                [ 'role' => 'thumbnail' , 'sha256' => $this->store( 'a picture' ) , 'encodingFormat' => 'image/webp' , 'contentSize' => 9 ] ,
                [ 'role' => 'subtitle'  , 'sha256' => $this->store( self::VTT   ) , 'encodingFormat' => 'text/vtt'   , 'contentSize' => strlen( self::VTT ) , 'inLanguage' => 'fr' ] ,
            ] ,
            MediaProp::NATURE       => MediaNature::HOSTED ,
            MediaProp::STORAGE      => 'disk' ,
            MediaProp::TRASHED      => null ,
        ] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    private function store( string $content ) :string
    {
        $file   = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) ;
        $sha256 = hash( 'sha256' , $content ) ;

        file_put_contents( $file , $content ) ;

        $this->storage->put( $sha256 , $file ) ;

        return $sha256 ;
    }

    /**
     * The move, between two catalogues whose files are examined, `files` and `others`, and two whose files are not, `films` and
     * `rushes`.
     */
    private function mover( bool $examined = true , bool $stored = true ) :MediaMover
    {
        $free       = new MediaSecurity( scan : false ) ;
        $catalogues = new Catalogues
        ([
            new Catalogue( 'files'  , 'Files'  , [ 'video/*' ] , 65536 ) ,
            new Catalogue( 'others' , 'Others' , [ 'video/*' ] , 65536 ) ,
            new Catalogue( 'films'  , 'Films'  , [ 'video/*' ] , 65536 , security : $free ) ,
            new Catalogue( 'rushes' , 'Rushes' , [ 'video/*' ] , 65536 , security : $free ) ,
        ]) ;

        return new MediaMover
        (
            $catalogues ,
            $this->model ,
            storages : $stored   ? new Storages( [ 'disk' => $this->storage ] ) : null ,
            examiner : $examined ? new MediaFileExaminer( $catalogues , $this->scanner , $this->logger ) : null
        ) ;
    }

    /**
     * On a disk, then on a storage that keeps no local file.
     */
    #[TestWith( [ true  ] )]
    #[TestWith( [ false ] )]
    public function testTheFileAndItsSubtitlesAreExaminedOnTheWay( bool $local ) :void
    {
        $this->storage->local = $local ;

        $this->mover()->move( '100042' , 'files' ) ;

        $this->assertSame( [ self::FILM , self::VTT ] , $this->scanner->files , 'its picture was made here' ) ;
        $this->assertSame( 'files' , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] ) ;
    }

    public function testAnInfectedFileStaysWhereItIs() :void
    {
        $this->scanner->says = new MediaScan( MediaScanVerdict::INFECTED , 'Win.Test.Sample-1' ) ;

        try
        {
            $this->mover()->move( '100042' , 'files' , account : '9001' ) ;
            $this->fail( 'The media moved.' ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( [ MediaRejection::INFECTED , 'files' ] , [ $rejection->reason , $rejection->catalogue ] ) ;
        }

        $this->assertSame( [] , $this->model->updates , 'nothing written' ) ;
        $this->assertSame( [ 'catalogue' => 'files' , 'file' => 'the media "100042"' , 'sender' => '9001' ] , $this->logger->lines[ 0 ][ 2 ] ) ;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function plain() :array
    {
        return
        [
            'both are examined'        => [ 'others' , 'files'  ] ,
            'neither is'               => [ 'films'  , 'rushes' ] ,
            'out of an examined one'   => [ 'files'  , 'films'  ] ,
        ] ;
    }

    #[DataProvider( 'plain' )]
    public function testAnyOtherMoveAsksNothing( string $from , string $to ) :void
    {
        $this->scanner->works = false ;

        $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] = $from ;

        $this->mover()->move( '100042' , $to ) ;

        $this->assertSame( $to , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] ) ;
    }

    #[TestWith( [ false , true  ] )]
    #[TestWith( [ true  , false ] )]
    public function testWithoutAnExaminerOrTheStoragesTheMediaMoves( bool $examined , bool $stored ) :void
    {
        $this->scanner->works = false ;

        $this->mover( $examined , $stored )->move( '100042' , 'files' ) ;

        $this->assertSame( 'files' , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] ) ;
    }

    public function testAFileThatIsGoneHoldsNothingToLookFor() :void
    {
        $this->storage->delete( hash( 'sha256' , self::FILM ) ) ;

        $this->mover()->move( '100042' , 'files' ) ;

        $this->assertSame( [ self::VTT ] , $this->scanner->files ) ;
    }
}
