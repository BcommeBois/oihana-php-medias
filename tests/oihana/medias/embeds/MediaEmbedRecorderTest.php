<?php

namespace tests\oihana\medias\embeds ;

use Closure ;
use InvalidArgumentException ;
use LogicException ;

use GuzzleHttp\Client ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Psr7\Response ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\arango\enums\Arango ;
use oihana\enums\http\GuzzleOption ;
use oihana\enums\http\HttpStatusCode ;
use oihana\files\storage\DiskStorage ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\embeds\MediaEmbedReader ;
use oihana\medias\embeds\MediaEmbedRecorder ;
use oihana\medias\embeds\MediaEmbeds ;
use oihana\medias\embeds\SoundCloud ;
use oihana\medias\embeds\Vimeo ;
use oihana\medias\embeds\YouTube ;
use oihana\medias\enums\MediaCompanionRole ;
use oihana\medias\enums\MediaDuplicates ;
use oihana\medias\enums\MediaNature ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaProvenance ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaSource ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\MediaCompanion ;
use oihana\medias\MediaFacts ;
use oihana\medias\MediaThumbnailer ;
use oihana\medias\Storages ;

use org\schema\constants\Schema ;

use tests\oihana\medias\ChangesMeanwhile ;
use tests\oihana\medias\MediaRecordsModel ;

use xyz\oihana\schema\medias\AudioObject ;
use xyz\oihana\schema\medias\VideoObject ;

use function oihana\files\deleteDirectory ;

final class MediaEmbedRecorderTest extends TestCase
{
    use ChangesMeanwhile ;

    /**
     * What a site answers for a video.
     */
    private const string ANSWER = '{"title":"Me at the zoo","author_name":"jawed","html":"<iframe></iframe>"}' ;

    /**
     * The key of a video that is not listed.
     */
    private const string KEY = '0a1b2c3d4e' ;

    /**
     * The date of the tests.
     */
    private const string NOW = '2027-01-12T09:30:00.000Z' ;

    /**
     * The page of the video of YouTube.
     */
    private const string PAGE = 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ;

    /**
     * The same video, by another address.
     */
    private const string SHORT = 'https://youtu.be/jNQXAC9IVRw?si=abc' ;

    /**
     * The keys of the catalogues : the videos, the sounds, one that takes no site, one that is archived.
     */
    private const string VIDEOS = 'videos' ;
    private const string SOUNDS = 'sounds' ;
    private const string POSTERS = 'posters' ;
    private const string DRAFTS = 'drafts' ;

    private MockHandler $site ;

    private MediaRecordsModel $model ;

    protected function setUp() :void
    {
        $this->model = new MediaRecordsModel() ;
        $this->site  = new MockHandler() ;
    }

    /**
     * @param Closure(Closure():mixed):mixed|null $atomic
     */
    private function recorder( string $duplicates = MediaDuplicates::ALLOW , MediaEmbeds $embeds = new MediaEmbeds() , ?MediaThumbnailer $thumbnailer = null , ?Closure $atomic = null ) :MediaEmbedRecorder
    {
        return new MediaEmbedRecorder
        (
            new Catalogues
            ([
                new Catalogue( self::VIDEOS  , 'Videos'  , [ 'video/*' ]         , 4096 , duplicates : $duplicates , embeds : [ YouTube::NAME , Vimeo::NAME ] ) ,
                new Catalogue( self::SOUNDS  , 'Sounds'  , [ 'audio/*' ]         , 4096 , embeds : [ SoundCloud::NAME ] ) ,
                new Catalogue( self::POSTERS , 'Posters' , [ 'application/pdf' ] , 4096 ) ,
                new Catalogue( self::DRAFTS  , 'Drafts'  , [ 'video/*' ]         , 4096 , active : false , embeds : [ YouTube::NAME ] ) ,
            ]) ,
            $this->model ,
            $embeds ,
            new MediaEmbedReader( new Client( [ GuzzleOption::HANDLER => HandlerStack::create( $this->site ) ] ) ) ,
            static fn() :string => self::NOW ,
            $thumbnailer ,
            $atomic
        ) ;
    }

    private function answer( string $body = self::ANSWER , int $status = HttpStatusCode::OK ) :void
    {
        $this->site->append( new Response( $status , [] , $body ) ) ;
    }

    private function refused( string $catalogue , string $address , ?MediaEmbedRecorder $recorder = null ) :MediaRejectedException
    {
        try
        {
            ( $recorder ?? $this->recorder() )->record( $catalogue , $address , MediaProvenance::UPLOADED ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $rejection ;
        }

        $this->fail( 'The media should be refused.' ) ;
    }

    private function checked( MediaEmbedRecorder $recorder , string $catalogue , string $address , ?string $thumbnail = null ) :MediaRejectedException
    {
        try
        {
            $recorder->check( $catalogue , $address , thumbnail : $thumbnail ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $rejection ;
        }

        $this->fail( 'The check should refuse the media.' ) ;
    }

    public function testAVideoEntersWithWhatItsSiteTells() :void
    {
        $this->answer() ;

        $this->recorder()->record( self::VIDEOS , self::SHORT , MediaProvenance::UPLOADED , [ Schema::CAPTION => 'The first one' ] ) ;

        $this->assertEquals
        (
            [
                Schema::_KEY            => '1' ,
                Schema::ADDITIONAL_TYPE => VideoObject::getSchemaType() ,
                Schema::CAPTION         => 'The first one' ,
                Schema::CREDIT_TEXT     => 'jawed' ,
                Schema::EMBED_URL       => self::PAGE ,
                Schema::NAME            => 'Me at the zoo' ,
                Schema::UPLOAD_DATE     => self::NOW ,
                MediaProp::CATALOGUE    => self::VIDEOS ,
                MediaProp::NATURE       => MediaNature::EMBEDDED ,
                MediaProp::PROVENANCE   => MediaProvenance::UPLOADED ,
                MediaProp::SOURCE       => [ MediaSource::NAME => YouTube::NAME , MediaSource::IDENTIFIER => 'jNQXAC9IVRw' ] ,
            ] ,
            $this->model->records[ 0 ] ,
            'no type of file, no size, no hash, no HTML'
        ) ;
    }

    public function testASoundIsASound() :void
    {
        $this->answer() ;

        $this->recorder()->record( self::SOUNDS , 'https://soundcloud.com/forss/flickermood' , MediaProvenance::UPLOADED ) ;

        $this->assertSame( AudioObject::getSchemaType() , $this->model->records[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
    }

    /**
     * The name, the author and the length a person gives go before those of the site.
     */
    public function testWhatAPersonTellsGoesFirst() :void
    {
        $this->answer( '{"title":"A film","author_name":"Someone","duration":62}' ) ;
        $this->answer( '{"title":"A film","author_name":"Someone","duration":62}' ) ;

        $this->recorder()->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED ) ;
        $this->recorder()->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED , [ Schema::NAME => 'Our film' , Schema::CREDIT_TEXT => 'Us' ] , facts : new MediaFacts( [ Schema::DURATION => '61.5' , Schema::NUMBER_OF_PAGES => '3' ] ) ) ;

        [ $told , $given ] = $this->model->records ;

        $this->assertSame( [ 'A film' , 'Someone' , 62.0 ] , [ $told[ Schema::NAME ] , $told[ Schema::CREDIT_TEXT ] , $told[ Schema::DURATION ] ] ) ;
        $this->assertSame( [ 'Our film' , 'Us' , 61.5 ] , [ $given[ Schema::NAME ] , $given[ Schema::CREDIT_TEXT ] , $given[ Schema::DURATION ] ] ) ;
        $this->assertArrayNotHasKey( Schema::NUMBER_OF_PAGES , $given , 'a video has no pages' ) ;
    }

    public function testASiteThatDoesNotAnswerRefusesNothing() :void
    {
        $this->answer( status : HttpStatusCode::SERVICE_UNAVAILABLE ) ;

        $this->recorder()->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED ) ;

        $this->assertSame( 'YouTube jNQXAC9IVRw' , $this->model->records[ 0 ][ Schema::NAME ] ) ;
        $this->assertArrayNotHasKey( Schema::CREDIT_TEXT , $this->model->records[ 0 ] ) ;
        $this->assertArrayNotHasKey( Schema::DURATION    , $this->model->records[ 0 ] ) ;
    }

    public function testAMediaItsSiteDoesNotHaveIsRefused() :void
    {
        $this->answer( 'Not Found' , HttpStatusCode::NOT_FOUND ) ;

        $rejection = $this->refused( self::VIDEOS , 'https://vimeo.com/76979871/' . self::KEY ) ;

        $this->assertSame( MediaRejection::EMBED_NOT_FOUND , $rejection->reason ) ;
        $this->assertStringNotContainsString( self::KEY , $rejection->getMessage() ) ;
        $this->assertSame( [] , $this->model->records ) ;
    }

    /**
     * @return array<string, array{ string , string , string }>
     */
    public static function refusals() :array
    {
        return
        [
            'an unknown site'              => [ self::VIDEOS  , 'https://example.org/video/' . self::KEY      , MediaRejection::UNREADABLE_EMBED   ] ,
            'a playlist'                   => [ self::VIDEOS  , 'https://www.youtube.com/playlist?list=PL123' , MediaRejection::UNREADABLE_EMBED   ] ,
            'a host that looks like it'    => [ self::VIDEOS  , 'https://youtube.com.example.org/watch?v=jNQXAC9IVRw' , MediaRejection::UNREADABLE_EMBED ] ,
            'a site it does not take'      => [ self::SOUNDS  , self::PAGE                                    , MediaRejection::EMBED_NOT_ALLOWED  ] ,
            'a catalogue without sites'    => [ self::POSTERS , self::PAGE                                    , MediaRejection::EMBED_NOT_ALLOWED  ] ,
            'an archived catalogue'        => [ self::DRAFTS  , self::PAGE                                    , MediaRejection::ARCHIVED_CATALOGUE ] ,
            'a catalogue that is not there' => [ 'elsewhere'  , self::PAGE                                    , MediaRejection::UNKNOWN_CATALOGUE  ] ,
        ] ;
    }

    /**
     * 🔑 No address is called before every rule is checked : the site of the tests has no answer to give.
     */
    #[ DataProvider( 'refusals' ) ]
    public function testAMediaIsRefusedWithoutACall( string $catalogue , string $address , string $reason ) :void
    {
        $this->answer() ;

        $rejection = $this->refused( $catalogue , $address ) ;

        $this->assertSame( $reason , $rejection->reason ) ;
        $this->assertCount( 1 , $this->site , 'the answer was not asked' ) ;
        $this->assertStringNotContainsString( self::KEY , $rejection->getMessage() , 'the address is not repeated' ) ;
        $this->assertSame( [] , $this->model->records ) ;
    }

    public function testASiteTheInstanceNoLongerKeepsIsRefusedWhateverItsCatalogueSays() :void
    {
        $recorder = $this->recorder( embeds : new MediaEmbeds( [ Vimeo::NAME ] ) ) ;

        $this->assertSame( MediaRejection::UNREADABLE_EMBED , $this->refused( self::VIDEOS , self::PAGE , $recorder )->reason ) ;
    }

    public function testTheRuleRefuseRefusesTheSameVideoByAnotherAddress() :void
    {
        $this->answer() ;

        $recorder = $this->recorder( MediaDuplicates::REFUSE ) ;

        $recorder->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED ) ;

        $this->assertSame( MediaRejection::DUPLICATE , $this->refused( self::VIDEOS , self::SHORT , $recorder )->reason ) ;
        $this->assertCount( 1 , $this->model->records ) ;
        $this->assertSame( 1 , $this->model->lists[ 1 ][ Arango::LIMIT ] ) ;
    }

    public function testTheRuleReuseReturnsTheRecordOfTheVideo() :void
    {
        $this->answer() ;
        $this->answer() ;

        $recorder = $this->recorder( MediaDuplicates::REUSE ) ;
        $reused   = true ;

        $first = $recorder->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED , reused : $reused ) ;

        $this->assertFalse( $reused ) ;

        $second = $recorder->record( self::VIDEOS , self::SHORT , MediaProvenance::UPLOADED , [ Schema::NAME => 'Other' ] , $reused ) ;

        $this->assertTrue( $reused ) ;
        $this->assertEquals( $first , $second ) ;
        $this->assertCount( 1 , $this->site , 'the site is not asked again' ) ;

        $recorder->record( self::VIDEOS , self::SHORT , MediaProvenance::UPLOADED , reused : $reused , reusable : static fn( string $key ) :bool => false ) ;

        $this->assertFalse( $reused , 'a record the caller does not read is not told' ) ;
        $this->assertCount( 2 , $this->model->records ) ;
    }

    /**
     * The same video is sent by someone else, by another address : their record is written just before the one of the test.
     */
    public function testTheSameVideoSentTwiceAtOnceGetsOneRecord() :void
    {
        $reused = false ;

        foreach ( [ MediaDuplicates::REUSE , MediaDuplicates::REFUSE ] as $duplicates )
        {
            $this->answer() ;
            $this->answer() ;

            $this->model->records = [] ;
            $this->transactions   = 0 ;

            $atomic   = $this->meanwhile( fn() :mixed => $this->recorder()->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED , [ Schema::NAME => 'First' ] ) ) ;
            $recorder = $this->recorder( $duplicates , atomic : $atomic ) ;

            if ( $duplicates === MediaDuplicates::REUSE )
            {
                $media = $recorder->record( self::VIDEOS , self::SHORT , MediaProvenance::UPLOADED , [ Schema::NAME => 'Second' ] , $reused ) ;

                $this->assertIsObject( $media ) ;
                $this->assertSame( 'First' , $media->name ) ;
                $this->assertTrue( $reused ) ;
            }
            else
            {
                $this->assertSame( MediaRejection::DUPLICATE , $this->refused( self::VIDEOS , self::SHORT , $recorder )->reason ) ;
            }

            $this->assertCount( 1 , $this->model->records , $duplicates ) ;
            $this->assertSame( 1 , $this->transactions , $duplicates ) ;
        }
    }

    public function testACatalogueThatAllowsTheDuplicatesNeedsNoTransaction() :void
    {
        $this->answer() ;

        $this->recorder( atomic : $this->meanwhile() )->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED ) ;

        $this->assertSame( 0 , $this->transactions ) ;
        $this->assertCount( 1 , $this->model->records ) ;
    }

    public function testTheRuleAllowLooksForNothing() :void
    {
        $this->answer() ;
        $this->answer() ;

        $this->recorder()->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED ) ;
        $this->recorder()->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED ) ;

        $this->assertCount( 2 , $this->model->records ) ;
        $this->assertSame( [] , $this->model->lists ) ;
    }

    public function testAMediaIsCheckedWithoutBeingWritten() :void
    {
        $this->answer() ;

        $embed = $this->recorder()->check( self::VIDEOS , self::SHORT ) ;

        $this->assertSame( [ YouTube::NAME , 'jNQXAC9IVRw' ] , [ $embed->service->name , $embed->identifier ] ) ;
        $this->assertCount( 0 , $this->site , 'the site is asked' ) ;
        $this->assertSame( [] , $this->model->records ) ;
    }

    #[ DataProvider( 'refusals' ) ]
    public function testTheCheckRefusesWhatTheWayInRefuses( string $catalogue , string $address , string $reason ) :void
    {
        $this->assertSame( $reason , $this->checked( $this->recorder() , $catalogue , $address )->reason ) ;
    }

    public function testTheCheckRefusesAMediaItsSiteDoesNotHave() :void
    {
        $this->answer( 'Not Found' , HttpStatusCode::NOT_FOUND ) ;

        $this->assertSame( MediaRejection::EMBED_NOT_FOUND , $this->checked( $this->recorder() , self::VIDEOS , self::PAGE )->reason ) ;
    }

    public function testTheCheckFollowsTheRuleOfTheDuplicates() :void
    {
        $this->answer() ;
        $this->answer() ;

        $this->recorder()->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED ) ;

        $this->recorder( MediaDuplicates::REUSE )->check( self::VIDEOS , self::SHORT ) ;

        $this->assertCount( 1 , $this->site , 'the site is not asked again' ) ;
        $this->assertSame( MediaRejection::DUPLICATE , $this->checked( $this->recorder( MediaDuplicates::REFUSE ) , self::VIDEOS , self::SHORT )->reason ) ;

        $this->recorder( MediaDuplicates::REFUSE )->check( self::VIDEOS , self::SHORT , '101' ) ;

        $this->assertCount( 0 , $this->site , 'a closed folder has its own' ) ;
        $this->assertCount( 1 , $this->model->records ) ;
    }

    public function testTheCheckReadsThePicture() :void
    {
        $directory = sys_get_temp_dir() . '/media-embed-check-' . bin2hex( random_bytes( 6 ) ) ;
        $picture   = $directory . '/picture.png' ;

        mkdir( $directory . '/storage' , 0700 , true ) ;
        file_put_contents( $picture , base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) ) ;

        try
        {
            $recorder = $this->recorder( thumbnailer : new MediaThumbnailer( new Storages( [ 'disk' => new DiskStorage( $directory . '/storage' ) ] ) ) ) ;

            $this->answer() ;
            $this->answer() ;

            $recorder->check( self::VIDEOS , self::PAGE , thumbnail : $picture ) ;

            $this->assertSame( [ '.' , '..' ] , scandir( $directory . '/storage' ) , 'nothing is stored' ) ;
            $this->assertSame( MediaRejection::THUMBNAIL , $this->checked( $recorder , self::VIDEOS , self::PAGE , __FILE__ )->reason ) ;
        }
        finally
        {
            deleteDirectory( $directory ) ;
        }
    }

    public function testThePictureSentWithAnAddressIsKeptWithTheMedia() :void
    {
        $directory = sys_get_temp_dir() . '/media-embed-record-' . bin2hex( random_bytes( 6 ) ) ;
        $picture   = $directory . '/picture.png' ;

        mkdir( $directory . '/storage' , 0700 , true ) ;
        file_put_contents( $picture , base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) ) ;

        try
        {
            $storage  = new DiskStorage( $directory . '/storage' ) ;
            $recorder = $this->recorder( thumbnailer : new MediaThumbnailer( new Storages( [ 'disk' => $storage ] ) ) ) ;

            $this->answer() ;

            $recorder->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED , thumbnail : $picture ) ;

            $record     = $this->model->records[ 0 ] ?? [] ;
            $companions = MediaCompanion::of( (object) $record ) ;

            $this->assertSame( 'disk' , $record[ MediaProp::STORAGE ] ?? null , 'where its picture is kept' ) ;
            $this->assertCount( 1 , $companions ) ;
            $this->assertSame( [ MediaCompanionRole::THUMBNAIL , 1 , 1 ] , [ $companions[ 0 ]->role , $companions[ 0 ]->width , $companions[ 0 ]->height ] ) ;
            $this->assertTrue( $storage->has( $companions[ 0 ]->sha256 ) ) ;
            $this->assertFileExists( $picture , 'neither moved nor removed' ) ;
        }
        finally
        {
            deleteDirectory( $directory ) ;
        }
    }

    public function testTheCheckOfAPictureNeedsItsKeeper() :void
    {
        $this->answer() ;

        $this->expectException( LogicException::class ) ;

        $this->recorder()->check( self::VIDEOS , self::PAGE , thumbnail : __FILE__ ) ;
    }

    /**
     * A record in the trash, or in a closed folder the media does not enter, is not a duplicate.
     */
    public function testATrashedOrAClosedRecordIsNotADuplicate() :void
    {
        $recorder = $this->recorder( MediaDuplicates::REFUSE ) ;

        foreach ( [ [ MediaProp::TRASHED => self::NOW ] , [ MediaProp::CLOSED_IN => '101' ] ] as $apart )
        {
            $this->answer() ;
            $this->answer() ;

            $this->model->records = [] ;

            $recorder->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED ) ;

            $this->model->records = array_map( static fn( array $record ) :array => [ ...$record , ...$apart ] , $this->model->records ) ;

            $recorder->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED ) ;

            $this->assertCount( 2 , $this->model->records ) ;
        }
    }

    public function testInAClosedFolderOnlyItsOwnRecordsCount() :void
    {
        $recorder = $this->recorder( MediaDuplicates::REFUSE ) ;

        foreach ( [ null , '101' , '102' ] as $closedIn )
        {
            $this->answer() ;

            $recorder->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED , $closedIn === null ? [] : [ MediaProp::CLOSED_IN => $closedIn ] ) ;
        }

        $this->assertCount( 3 , $this->model->records ) ;

        $this->expectException( MediaRejectedException::class ) ;

        $recorder->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED , [ MediaProp::CLOSED_IN => '102' ] ) ;
    }

    public function testADuplicateIsKnownByItsSiteAndItsIdentifierThere() :void
    {
        $binds = [] ;

        $this->assertSame
        (
            [
                "doc.nature == 'embedded'" ,
                'doc.source.name == @' . MediaEmbedRecorder::BIND_SITE ,
                'doc.source.identifier == @' . MediaEmbedRecorder::BIND_IDENTIFIER ,
            ] ,
            MediaEmbedRecorder::conditions( YouTube::NAME , 'jNQXAC9IVRw' , $binds )
        ) ;

        $this->assertSame( [ MediaEmbedRecorder::BIND_SITE => YouTube::NAME , MediaEmbedRecorder::BIND_IDENTIFIER => 'jNQXAC9IVRw' ] , $binds ) ;
    }

    public function testTheCallerNeverWritesWhatTheWayInWrites() :void
    {
        foreach ( [ Schema::EMBED_URL , Schema::ADDITIONAL_TYPE , MediaProp::COMPANIONS , MediaProp::NATURE , MediaProp::SOURCE , MediaProp::STORAGE ] as $field )
        {
            try
            {
                $this->recorder()->record( self::VIDEOS , self::PAGE , MediaProvenance::UPLOADED , [ $field => 'x' ] ) ;
                $this->fail( $field ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $this->assertStringContainsString( $field , $exception->getMessage() ) ;
            }
        }

        $this->expectException( InvalidArgumentException::class ) ;

        $this->recorder()->record( self::VIDEOS , self::PAGE , 'guessed' ) ;
    }
}
