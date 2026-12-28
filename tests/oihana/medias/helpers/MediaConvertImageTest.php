<?php

namespace tests\oihana\medias\helpers ;

use Imagick ;
use ImagickException ;
use ImagickPixel ;

use oihana\medias\MediaConversion ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\medias\PhotoFixtureTrait ;

use function oihana\files\deleteDirectory ;
use function oihana\medias\helpers\mediaConvertImage ;

/**
 * Tests of {@see mediaConvertImage()} : an image written in another type, in a file of its own.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaConvertImage' )]
final class MediaConvertImageTest extends TestCase
{
    use PhotoFixtureTrait ;

    private string $directory ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/media-convert-test-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory , 0700 , true ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * The color of a point, from 0 to 255, and its opacity, from 0 to 1.
     *
     * @return array<string, float|int>
     */
    private static function pointOf( string $file , int $x = 5 , int $y = 5 ) :array
    {
        return new Imagick( $file )->getImagePixelColor( $x , $y )->getColor() ;
    }

    /**
     * Converts an image, and gives its new file a place the test cleans.
     */
    private function convert( string $file , MediaConversion $conversion ) :string
    {
        $written = mediaConvertImage( $file , $conversion ) ;
        $kept    = $this->directory . '/kept-' . bin2hex( random_bytes( 3 ) ) ;

        rename( $written , $kept ) ;

        return $kept ;
    }

    /**
     * Writes an image of the test.
     */
    private function image( string $color = 'red' , int $width = 40 , int $height = 20 , string $format = 'png' ) :string
    {
        $file  = $this->directory . '/image.' . $format ;
        $image = new Imagick() ;

        $image->newImage( $width , $height , new ImagickPixel( $color ) ) ;
        $image->setImageFormat( $format ) ;
        $image->writeImage( $file ) ;

        return $file ;
    }

    /**
     * How many files of a conversion are left in the temporary directory.
     */
    private static function left() :int
    {
        return count( glob( sys_get_temp_dir() . '/media-conversion-*' ) ?: [] ) ;
    }

    public function testAnImageIsWrittenInTheTypeKeptAndLeftAsItIs() :void
    {
        $file   = $this->image() ;
        $before = hash_file( 'sha256' , $file ) ;

        foreach ( [ 'image/webp' => 'WEBP' , 'image/jpeg' => 'JPEG' ] as $type => $format )
        {
            $image = new Imagick( $this->convert( $file , new MediaConversion( 'image/png' , $type ) ) ) ;

            $this->assertSame( [ $format , 40 , 20 ] , [ $image->getImageFormat() , $image->getImageWidth() , $image->getImageHeight() ] ) ;
        }

        $this->assertSame( $before , hash_file( 'sha256' , $file ) ) ;
    }

    /**
     * 🔑 The same image gives the same file : sent twice, it is known.
     */
    public function testTheSameImageGivesTheSameFile() :void
    {
        $file       = $this->image() ;
        $conversion = new MediaConversion( 'image/png' , 'image/webp' , lossless : true ) ;

        $this->assertSame( hash_file( 'sha256' , $this->convert( $file , $conversion ) ) , hash_file( 'sha256' , $this->convert( $file , $conversion ) ) ) ;
    }

    public function testLosslessKeepsEveryPointAndAQualityDoesNot() :void
    {
        $file  = $this->directory . '/gradient.png' ;
        $image = new Imagick() ;

        $image->newPseudoImage( 120 , 80 , 'radial-gradient:rgba(255,40,0,1)-rgba(0,60,255,0.5)' ) ;
        $image->setImageDepth( 8 ) ;
        $image->setImageFormat( 'png' ) ;
        $image->writeImage( $file ) ;

        $pixels = static fn( string $path ) :string => implode( ',' , new Imagick( $path )->exportImagePixels( 0 , 0 , 120 , 80 , 'RGBA' , Imagick::PIXEL_CHAR ) ) ;

        $this->assertSame   ( $pixels( $file ) , $pixels( $this->convert( $file , new MediaConversion( 'image/png' , 'image/webp' , lossless : true ) ) ) ) ;
        $this->assertNotSame( $pixels( $file ) , $pixels( $this->convert( $file , new MediaConversion( 'image/png' , 'image/webp' , quality  : 90   ) ) ) ) ;
    }

    public function testTheQualityCounts() :void
    {
        $file  = $this->directory . '/noise.png' ;
        $image = new Imagick() ;

        $image->newPseudoImage( 120 , 80 , 'plasma:red-blue' ) ;
        $image->setImageFormat( 'png' ) ;
        $image->writeImage( $file ) ;

        $sizeOf = fn( int $quality ) :int => (int) filesize( $this->convert( $file , new MediaConversion( 'image/png' , 'image/webp' , quality : $quality ) ) ) ;

        $this->assertGreaterThan( $sizeOf( 20 ) , $sizeOf( 95 ) ) ;
    }

    public function testATransparentImageStaysSoAndIsWhiteInAJpeg() :void
    {
        $file = $this->image( 'transparent' ) ;

        $this->assertSame( 0 , (int) self::pointOf( $this->convert( $file , new MediaConversion( 'image/png' , 'image/webp' , lossless : true ) ) )[ 'a' ] ) ;

        $point = self::pointOf( $this->convert( $file , new MediaConversion( 'image/png' , 'image/jpeg' ) ) ) ;

        $this->assertSame( [ 255 , 255 , 255 ] , [ $point[ 'r' ] , $point[ 'g' ] , $point[ 'b' ] ] , 'not black' ) ;
    }

    public function testThePhotoIsTurnedUpright() :void
    {
        $file = self::phonePhoto( $this->directory , 6 ) ;
        $kept = new Imagick( $this->convert( $file , new MediaConversion( 'image/jpeg' , 'image/webp' ) ) ) ;

        $this->assertSame( [ 20 , 40 ] , [ $kept->getImageWidth() , $kept->getImageHeight() ] ) ;
    }

    /**
     * 🔑 A JPEG may hold the colors of a printer, that some browsers show wrong : it is given none.
     */
    public function testTheColorsOfAPrinterBecomeThoseOfAScreen() :void
    {
        $file  = $this->directory . '/ink.tif' ;
        $image = new Imagick() ;

        $image->newImage( 40 , 20 , new ImagickPixel( 'rgb(200,30,30)' ) ) ;
        $image->transformImageColorspace( Imagick::COLORSPACE_CMYK ) ;
        $image->setImageFormat( 'tiff' ) ;
        $image->writeImage( $file ) ;

        $this->assertSame( Imagick::COLORSPACE_CMYK , new Imagick( $file )->getImageColorspace() ) ;

        foreach ( [ 'image/jpeg' , 'image/webp' , 'image/png' ] as $type )
        {
            $kept  = $this->convert( $file , new MediaConversion( 'image/tiff' , $type ) ) ;
            $point = self::pointOf( $kept ) ;

            $this->assertNotSame( Imagick::COLORSPACE_CMYK , new Imagick( $kept )->getImageColorspace() ) ;
            $this->assertEqualsWithDelta( 200 , $point[ 'r' ] , 6 ) ;
            $this->assertEqualsWithDelta( 30  , $point[ 'g' ] , 6 ) ;
        }
    }

    public function testTheFirstImageOfAnAnimationIsKept() :void
    {
        $file      = $this->directory . '/animated.gif' ;
        $animation = new Imagick() ;

        foreach ( [ 'red' , 'blue' ] as $color )
        {
            $animation->newImage( 40 , 20 , new ImagickPixel( $color ) ) ;
            $animation->setImageFormat( 'gif' ) ;
        }

        $animation->writeImages( $file , true ) ;

        $kept = $this->convert( $file , new MediaConversion( 'image/gif' , 'image/webp' , lossless : true ) ) ;

        $this->assertSame( 1 , new Imagick( $kept )->getNumberImages() ) ;
        $this->assertSame( 255 , self::pointOf( $kept )[ 'r' ] ) ;
    }

    /**
     * 🔑 A refusal leaves no file behind it.
     */
    public function testAnImageThatCannotBeWrittenLeavesNothing() :void
    {
        $before = self::left() ;
        $file   = $this->image( width : 16384 , height : 1 ) ;

        try
        {
            mediaConvertImage( $file , new MediaConversion( 'image/png' , 'image/webp' ) ) ;

            $this->fail( 'A WebP has 16 383 pixels a side at most.' ) ;
        }
        catch ( ImagickException )
        {
            $this->assertSame( $before , self::left() ) ;
        }

        $this->expectException( ImagickException::class ) ;

        file_put_contents( $file , substr( (string) file_get_contents( $file ) , 0 , 40 ) ) ;

        mediaConvertImage( $file , new MediaConversion( 'image/png' , 'image/webp' ) ) ;
    }
}
