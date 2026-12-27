<?php

namespace tests\oihana\medias\exceptions ;

use RuntimeException ;

use oihana\medias\enums\MediaCatalogueRefusal ;
use oihana\medias\exceptions\MediaCatalogueRefusedException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaCatalogueRefusedException} : a change of a catalogue refused.
 *
 * @package tests\oihana\medias\exceptions
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaCatalogueRefusedException::class )]
final class MediaCatalogueRefusedExceptionTest extends TestCase
{
    public function testItTellsTheCatalogueTheReasonAndTheCause() :void
    {
        $previous  = new RuntimeException( 'The cause.' ) ;
        $exception = new MediaCatalogueRefusedException( MediaCatalogueRefusal::SYSTEM , 'library' , 'The catalogue stays.' , $previous ) ;

        $this->assertSame( [ MediaCatalogueRefusal::SYSTEM , 'library' ] , [ $exception->reason , $exception->catalogue ] ) ;
        $this->assertSame( 'The catalogue stays.' , $exception->getMessage() ) ;
        $this->assertSame( $previous , $exception->getPrevious() ) ;
        $this->assertSame( [ [] , [] , [] ] , [ $exception->properties , $exception->mimeTypes , $exception->embeds ] , 'it names nothing more' ) ;
    }

    public function testItNamesWhatItIsRefusedFor() :void
    {
        $exception = new MediaCatalogueRefusedException
        (
            MediaCatalogueRefusal::PROPERTIES ,
            'posters' ,
            'The catalogue is used.' ,
            properties : [ 'shops.logo' ] ,
            mimeTypes  : [ 'image/x-unknown' ] ,
            embeds     : [ 'elsewhere' ]
        ) ;

        $this->assertSame( [ 'shops.logo'      ] , $exception->properties ) ;
        $this->assertSame( [ 'image/x-unknown' ] , $exception->mimeTypes ) ;
        $this->assertSame( [ 'elsewhere'       ] , $exception->embeds ) ;
    }
}
