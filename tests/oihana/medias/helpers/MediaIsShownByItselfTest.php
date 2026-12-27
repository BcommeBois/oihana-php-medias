<?php

namespace tests\oihana\medias\helpers ;

use oihana\medias\Catalogue ;
use oihana\medias\MediaSize ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaIsShownByItself ;

/**
 * The images no copy stands for.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaIsShownByItself' )]
final class MediaIsShownByItselfTest extends TestCase
{
    /**
     * @return array<string, array{ ?Catalogue , string , bool }>
     */
    public static function files() :array
    {
        $copied = new Catalogue( 'photos'  , 'Photos'  , [ 'image/*' ] , 1024 , maxPixels : 1000 , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ;
        $plain  = new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ;

        return
        [
            'an image that has copies'                       => [ $copied , 'image/png'       , false ] ,
            'a drawing of a catalogue that makes copies'     => [ $copied , 'image/svg+xml'   , true  ] ,
            'a document of a catalogue that makes copies'    => [ $copied , 'application/pdf' , false ] ,
            'an image of a catalogue without copies'         => [ $plain  , 'image/png'       , true  ] ,
            'a drawing of a catalogue without copies'        => [ $plain  , 'image/svg+xml'   , true  ] ,
            'a video of a catalogue without copies'          => [ $plain  , 'video/mp4'       , false ] ,
            'an image whose catalogue is no longer declared' => [ null    , 'image/png'       , true  ] ,
            'a file without a type'                          => [ $plain  , ''                , false ] ,
        ] ;
    }

    #[DataProvider( 'files' )]
    public function testAnImageIsShownByItselfWhenNoCopyStandsForIt( ?Catalogue $catalogue , string $mimeType , bool $expected ) :void
    {
        $this->assertSame( $expected , mediaIsShownByItself( $catalogue , $mimeType ) ) ;
    }
}
