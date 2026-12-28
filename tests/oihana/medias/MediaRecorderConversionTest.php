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
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\MediaConversion ;
use oihana\medias\MediaEntry ;
use oihana\medias\MediaRecorder ;
use oihana\medias\MediaTypes ;
use oihana\medias\Storages ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * An image its catalogue keeps in another type : it enters under its new type, its new weight and its new hash, and the file
 * received leaves no trace.
 */
#[CoversClass( MediaEntry::class )]
#[CoversClass( MediaRecorder::class )]
final class MediaRecorderConversionTest extends TestCase
{
    use PhotoFixtureTrait ;

    private string $directory ;

    /**
     * The model of the records, in memory.
     */
    private MediaRecordsModel $model ;

    private DiskStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/media-recorder-conversion-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;

        $this->model   = new MediaRecordsModel() ;
        $this->storage = new DiskStorage( $this->directory . '/storage' ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * The way in, with a catalogue of logos : it takes the SVG and the WebP, and converts the PNG and the JPEG to WebP.
     *
     * @param array<string, mixed> $rules
     */
    private function recorder( array $rules = [] , MediaTypes $types = new MediaTypes() ) :MediaRecorder
    {
        $logos = new Catalogue( ...
        [
            'key'         => 'logos' ,
            'name'        => 'Logos' ,
            'mimeTypes'   => [ 'image/svg+xml' , 'image/webp' ] ,
            'maxBytes'    => 65536 ,
            'maxPixels'   => 1000000 ,
            'conversions' =>
            [
                new MediaConversion( 'image/png'  , 'image/webp' , lossless : true ) ,
                new MediaConversion( 'image/jpeg' , 'image/webp' , quality  : 90   ) ,
            ] ,
            ...$rules ,
        ]) ;

        return new MediaRecorder( new Catalogues( [ $logos ] ) , new Storages( [ 'disk' => $this->storage ] ) , $this->model , static fn() :string => '2027-01-12T08:30:00.000Z' , types : $types ) ;
    }

    /**
     * Writes an image of the test.
     */
    private function image( string $color = 'red' , string $format = 'png' , int $width = 40 , int $height = 20 ) :string
    {
        $file  = $this->directory . '/' . $color . '-' . $width . '.' . $format ;
        $image = new Imagick() ;

        $image->newImage( $width , $height , new ImagickPixel( $color ) ) ;
        $image->setImageFormat( $format ) ;
        $image->writeImage( $file ) ;

        return $file ;
    }

    /**
     * The keys of the files stored.
     *
     * @return list<string>
     */
    private function stored() :array
    {
        return array_values( iterator_to_array( $this->storage->keys() , false ) ) ;
    }

    /**
     * How many files of a conversion are left in the temporary directory.
     */
    private static function left() :int
    {
        return count( glob( sys_get_temp_dir() . '/media-conversion-*' ) ?: [] ) ;
    }

    /**
     * The reason a file is refused for, that must leave nothing behind it.
     *
     * @param array<string, mixed> $rules
     */
    private function rejection( string $file , array $rules = [] , MediaTypes $types = new MediaTypes() ) :string
    {
        $before = [ self::left() , $this->stored() , $this->model->records ] ;

        try
        {
            $this->recorder( $rules , $types )->record( 'logos' , $file , MediaProvenance::UPLOADED ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $this->assertSame( $before , [ self::left() , $this->stored() , $this->model->records ] , 'nothing is left' ) ;

            return $exception->reason ;
        }

        $this->fail( 'The file was not refused.' ) ;
    }

    public function testAPngEntersAsAWebp() :void
    {
        $file   = $this->image() ;
        $before = [ self::left() , hash_file( 'sha256' , $file ) ] ;

        $this->recorder()->record( 'logos' , $file , MediaProvenance::UPLOADED , [ Schema::NAME => 'logo.png' ] ) ;

        $record = $this->model->records[ 0 ] ;
        $sha256 = $record[ Schema::SHA256 ] ;

        $this->assertSame( [ $sha256 ] , $this->stored() , 'the file received is not kept' ) ;
        $this->assertIsString( $sha256 ) ;

        $path = (string) $this->storage->path( $sha256 ) ;

        $this->assertSame( 'WEBP' , new Imagick( $path )->getImageFormat() ) ;
        $this->assertSame( $sha256 , hash_file( 'sha256' , $path ) ) ;
        $this->assertSame
        (
            [ 'logo.webp' , 'image/webp' , filesize( $path ) , 40 , 20 ] ,
            [ $record[ Schema::NAME ] , $record[ Schema::ENCODING_FORMAT ] , $record[ Schema::CONTENT_SIZE ] , $record[ Schema::WIDTH ] , $record[ Schema::HEIGHT ] ]
        ) ;
        $this->assertSame( $before , [ self::left() , hash_file( 'sha256' , $file ) ] , 'no temporary file, and the file given is left as it is' ) ;
    }

    public function testWhatTheCatalogueTakesEntersAsItCame() :void
    {
        $webp = $this->image( format : 'webp' ) ;
        $svg  = $this->directory . '/logo.svg' ;

        file_put_contents( $svg , '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 20"><path d="M0 0h40v20H0z"/></svg>' ) ;

        foreach ( [ $webp , $svg ] as $index => $file )
        {
            $this->recorder()->record( 'logos' , $file , MediaProvenance::UPLOADED , [ Schema::NAME => 'logo.png' ] ) ;

            $this->assertSame( hash_file( 'sha256' , $file ) , $this->model->records[ $index ][ Schema::SHA256 ] ) ;
            $this->assertSame( 'logo.png' , $this->model->records[ $index ][ Schema::NAME ] , 'a name given is only changed with its file' ) ;
        }
    }

    public function testAMediaWithoutANameGetsNone() :void
    {
        $this->recorder()->record( 'logos' , $this->image() , MediaProvenance::UPLOADED ) ;

        $this->assertArrayNotHasKey( Schema::NAME , $this->model->records[ 0 ] ) ;
    }

    public function testCheckTellsWhatWouldBeKeptAndWritesNothing() :void
    {
        $before = self::left() ;
        $file   = $this->image() ;
        $entry  = $this->recorder()->check( 'logos' , $file , 'logo.png' ) ;

        $this->assertSame( [ $before , [] , [] ] , [ self::left() , $this->stored() , $this->model->records ] ) ;
        $this->assertSame( [ 'image/webp' , 'image/png' , [ 40 , 20 ] ] , [ $entry->mimeType , $entry->from , $entry->dimensions ] ) ;

        $this->recorder()->record( 'logos' , $file , MediaProvenance::UPLOADED ) ;

        $this->assertSame( [ $entry->sha256 , $entry->size ] , [ $this->model->records[ 0 ][ Schema::SHA256 ] , $this->model->records[ 0 ][ Schema::CONTENT_SIZE ] ] ) ;
        $this->assertNull( $this->recorder()->check( 'logos' , $this->image( format : 'webp' ) )->from ) ;
    }

    /**
     * 🔑 The files kept are compared, not the files received : the same PNG sent twice is known.
     */
    public function testAnImageSentTwiceIsKnown() :void
    {
        $file   = $this->image() ;
        $rules  = [ 'duplicates' => MediaDuplicates::REUSE ] ;
        $reused = false ;

        $this->recorder( $rules )->record( 'logos' , $file , MediaProvenance::UPLOADED ) ;

        $before = self::left() ;

        $this->recorder( $rules )->record( 'logos' , $file , MediaProvenance::UPLOADED , reused : $reused ) ;

        $this->assertTrue( $reused ) ;
        $this->assertCount( 1 , $this->model->records ) ;
        $this->assertCount( 1 , $this->stored() , 'the file received is not stored beside it' ) ;
        $this->assertSame( $before , self::left() ) ;
        $this->assertSame( MediaRejection::DUPLICATE , $this->rejection( $file , [ 'duplicates' => MediaDuplicates::REFUSE ] ) ) ;
    }

    /**
     * A file lost by the storage comes back with the next sending of the same image, under the hash its record names.
     */
    public function testAFileLostComesBackAsItWasKept() :void
    {
        $file  = $this->image() ;
        $rules = [ 'duplicates' => MediaDuplicates::REUSE ] ;

        $this->recorder( $rules )->record( 'logos' , $file , MediaProvenance::UPLOADED ) ;

        $sha256 = $this->model->records[ 0 ][ Schema::SHA256 ] ;

        $this->assertIsString( $sha256 ) ;

        $this->storage->delete( $sha256 ) ;

        $this->recorder( $rules )->record( 'logos' , $file , MediaProvenance::UPLOADED ) ;

        $this->assertSame( $sha256 , hash_file( 'sha256' , (string) $this->storage->path( $sha256 ) ) ) ;
    }

    public function testWhatIsReceivedIsHeldToTheRulesOfTheCatalogue() :void
    {
        $this->assertSame( MediaRejection::TYPE_NOT_ALLOWED , $this->rejection( $this->image( format : 'gif' ) ) , 'neither taken nor converted' ) ;
        $this->assertSame( MediaRejection::TOO_MANY_PIXELS  , $this->rejection( $this->image() , [ 'maxPixels' => 799 ] ) ) ;
        $this->assertSame( MediaRejection::TOO_LARGE        , $this->rejection( $this->image() , [ 'maxBytes'  => 10  ] ) ) ;
    }

    public function testBothTypesAreOnesTheMediaLibraryTakes() :void
    {
        foreach ( [ 'image/png' , 'image/webp' ] as $kept )
        {
            $this->assertSame( MediaRejection::TYPE_NOT_ALLOWED , $this->rejection( $this->image() , types : MediaTypes::fromConfig( [ 'types' => [ $kept ] ] , [] ) ) , $kept . ' alone' ) ;
        }
    }

    /**
     * A small JPEG may weigh more without loss.
     */
    public function testAnImageThatWeighsTooMuchOnceConvertedIsRefused() :void
    {
        $file  = $this->directory . '/noise.jpg' ;
        $image = new Imagick() ;

        $image->newPseudoImage( 200 , 200 , 'plasma:red-blue' ) ;
        $image->addNoiseImage( Imagick::NOISE_GAUSSIAN ) ;
        $image->setImageFormat( 'jpeg' ) ;
        $image->setImageCompressionQuality( 30 ) ;
        $image->writeImage( $file ) ;

        $rules = [ 'maxBytes' => (int) filesize( $file ) , 'conversions' => [ new MediaConversion( 'image/jpeg' , 'image/webp' , lossless : true ) ] ] ;

        $this->assertSame( MediaRejection::TOO_LARGE , $this->rejection( $file , $rules ) ) ;
    }

    public function testAnImageThatCannotBeConvertedIsRefused() :void
    {
        $this->assertSame( MediaRejection::UNREADABLE_IMAGE , $this->rejection( $this->image( width : 16384 , height : 1 ) ) , 'a WebP has 16 383 pixels a side at most' ) ;
    }

    /**
     * 🔑 What a photo tells of itself is read before the conversion, that keeps none of it.
     */
    public function testTheDataOfAPhotoAreReadInTheFileReceived() :void
    {
        $this->recorder()->record( 'logos' , self::phonePhoto( $this->directory , 6 ) , MediaProvenance::UPLOADED ) ;

        $record = $this->model->records[ 0 ] ;

        $this->assertSame( 'image/webp' , $record[ Schema::ENCODING_FORMAT ] ) ;
        $this->assertSame( 'logos'      , $record[ MediaProp::CATALOGUE    ] ) ;
        $this->assertArrayHasKey( Schema::DATE_CREATED , $record ) ;
        $this->assertSame( [ 20 , 40 ] , [ $record[ Schema::WIDTH ] , $record[ Schema::HEIGHT ] ] , 'taken sideways' ) ;

        $sha256 = $record[ Schema::SHA256 ] ;

        $this->assertIsString( $sha256 ) ;

        $kept = new Imagick( (string) $this->storage->path( $sha256 ) ) ;

        $this->assertSame( [ 20 , 40 ] , [ $kept->getImageWidth() , $kept->getImageHeight() ] , 'the file is as its record says' ) ;
        $this->assertSame( [] , $kept->getImageProfiles( 'exif' ) , 'the position does not stay in the file' ) ;
    }
}
