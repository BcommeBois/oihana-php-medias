<?php

namespace tests\oihana\medias\helpers ;

use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use stdClass ;

use xyz\oihana\schema\medias\PdfObject ;

use function oihana\medias\helpers\mediaPublications ;

/**
 * The publication written in the media served.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaPublications' )]
final class MediaPublicationsTest extends TestCase
{
    private static function catalogues() :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , public : true , maxPixels : 1000 ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 1024 ) ,
        ]) ;
    }

    private static function media( string $catalogue , ?string $published = '2026-01-02T10:00:00Z' ) :PdfObject
    {
        return new PdfObject( [ 'catalogue' => $catalogue , 'nature' => 'hosted' , 'datePublished' => $published ] ) ;
    }

    public function testAnythingElseIsLeftAsItIs() :void
    {
        $record = new stdClass() ;

        mediaPublications( self::catalogues() , $record ) ;
        mediaPublications( self::catalogues() , [ $record , null , 'text' ] ) ;
        mediaPublications( self::catalogues() , null ) ;

        $this->assertSame( [] , get_object_vars( $record ) ) ;
    }

    public function testARecordTellsItInItsJson() :void
    {
        $media = self::media( 'posters' ) ;

        mediaPublications( self::catalogues() , $media ) ;

        $this->assertSame( 'public' , $media->jsonSerialize()[ 'publication' ] ?? null ) ;
    }

    public function testEachRecordOfAListIsReadByItsOwnCatalogue() :void
    {
        $medias = [ self::media( 'posters' ) , self::media( 'sheets' ) , self::media( 'gone' ) , self::media( 'posters' , null ) ] ;

        mediaPublications( self::catalogues() , $medias ) ;

        $this->assertSame( [ 'public' , 'paused' , 'paused' , 'none' ] , array_map( static fn( PdfObject $media ) :?string => $media->publication ?? null , $medias ) ) ;
    }
}
