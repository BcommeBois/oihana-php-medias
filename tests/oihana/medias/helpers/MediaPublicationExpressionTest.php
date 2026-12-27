<?php

namespace tests\oihana\medias\helpers ;

use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaPublicationExpression ;

/**
 * The publication of a media, written in AQL.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaPublicationExpression' )]
final class MediaPublicationExpressionTest extends TestCase
{
    private const string EXPRESSION = "((IS_STRING(doc.datePublished) && doc.datePublished != '')"
        . " ? ((doc.nature == 'hosted' && doc.catalogue IN @mediaPublicCatalogues && doc.closedIn == null && doc.trashed == null"
        . " && (doc.expires == null || doc.expires == ''"
        . " || (IS_DATESTRING(doc.expires) && FLOOR(DATE_TIMESTAMP(doc.expires) / 1000) > FLOOR(DATE_NOW() / 1000))))"
        . " ? 'public' : 'paused') : 'none')" ;

    private static function catalogues( bool $public = true ) :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 1024 ) ,
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , public : $public , maxPixels : 1000 ) ,
            new Catalogue( 'banners' , 'Banners' , [ 'image/*' ] , 1024 , public : $public , maxPixels : 1000 ) ,
        ]) ;
    }

    public function testItBindsThePublicCataloguesOnly() :void
    {
        $binds = [ 'other' => 1 ] ;

        $this->assertSame( self::EXPRESSION , mediaPublicationExpression( self::catalogues() , $binds ) ) ;
        $this->assertSame( [ 'other' => 1 , 'mediaPublicCatalogues' => [ 'posters' , 'banners' ] ] , $binds ) ;
    }

    public function testItIsWrittenTwiceInAQuery() :void
    {
        $binds = [] ;

        mediaPublicationExpression( self::catalogues() , $binds ) ;
        mediaPublicationExpression( self::catalogues() , $binds ) ;

        $this->assertSame( [ 'mediaPublicCatalogues' => [ 'posters' , 'banners' ] ] , $binds ) ;
    }

    public function testNoPublicCatalogueBindsAnEmptyList() :void
    {
        $binds = [] ;

        mediaPublicationExpression( self::catalogues( false ) , $binds ) ;

        $this->assertSame( [ 'mediaPublicCatalogues' => [] ] , $binds ) ;
    }

    public function testTheReferenceOfTheRecordIsFollowed() :void
    {
        $binds = [] ;

        $this->assertSame( str_replace( 'doc.' , 'media.' , self::EXPRESSION ) , mediaPublicationExpression( self::catalogues() , $binds , 'media' ) ) ;
    }
}
