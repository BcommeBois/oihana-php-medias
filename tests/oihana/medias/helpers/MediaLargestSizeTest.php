<?php

namespace tests\oihana\medias\helpers ;

use oihana\medias\Catalogue ;
use oihana\medias\MediaSize ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaLargestSize ;

/**
 * Tests of {@see mediaLargestSize()} : the largest copy of an image.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaLargestSize' )]
final class MediaLargestSizeTest extends TestCase
{
    private static function catalogue( MediaSize ...$sizes ) :Catalogue
    {
        return new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , sizes : array_values( $sizes ) ) ;
    }

    public function testTheLargestIsTheOneWithTheMostPixels() :void
    {
        $catalogue = self::catalogue( new MediaSize( 'thumb' , 100 ) , new MediaSize( 'low' , 200 , 10 ) , new MediaSize( 'medium' , 150 ) ) ;

        $this->assertSame( 'medium' , mediaLargestSize( $catalogue , (object) [ 'width' => 400 , 'height' => 400 ] )?->name , 'by its dimensions' ) ;
        $this->assertSame( 'low'    , mediaLargestSize( $catalogue , (object) [] )?->name , 'by the width of the size, without them' ) ;
    }

    public function testACatalogueWithoutSizesHasNone() :void
    {
        $this->assertNull( mediaLargestSize( self::catalogue() , (object) [ 'width' => 400 , 'height' => 400 ] ) ) ;
    }
}
