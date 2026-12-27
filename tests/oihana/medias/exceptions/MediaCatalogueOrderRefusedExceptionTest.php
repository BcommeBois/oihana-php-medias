<?php

namespace tests\oihana\medias\exceptions ;

use RuntimeException ;

use oihana\medias\enums\MediaCatalogueOrder ;
use oihana\medias\enums\MediaCatalogueOrderRefusal ;
use oihana\medias\exceptions\MediaCatalogueOrderRefusedException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaCatalogueOrderRefusedException} : an order of the catalogues refused, and the keys at fault.
 *
 * @package tests\oihana\medias\exceptions
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaCatalogueOrderRefusedException::class )]
final class MediaCatalogueOrderRefusedExceptionTest extends TestCase
{
    public function testEachListIsNamedByWhatIsWrongWithItsKeys() :void
    {
        $previous  = new RuntimeException( 'The cause.' ) ;
        $exception = new MediaCatalogueOrderRefusedException( MediaCatalogueOrderRefusal::CATALOGUES , 'The order is refused.' , [ 'logos' ] , [ 'videos' ] , [ 'archives' ] , [ 'documents' , 'photos' ] , $previous ) ;

        $this->assertSame
        (
            [
                MediaCatalogueOrder::DUPLICATES => [ 'logos' ] ,
                MediaCatalogueOrder::UNKNOWN    => [ 'videos' ] ,
                MediaCatalogueOrder::ARCHIVED   => [ 'archives' ] ,
                MediaCatalogueOrder::MISSING    => [ 'documents' , 'photos' ] ,
            ] ,
            $exception->keys()
        ) ;

        $this->assertSame( MediaCatalogueOrderRefusal::CATALOGUES , $exception->reason ) ;
        $this->assertSame( 'The order is refused.' , $exception->getMessage() ) ;
        $this->assertSame( $previous , $exception->getPrevious() ) ;
    }

    public function testAListWithoutAKeyIsNotNamed() :void
    {
        $missing = new MediaCatalogueOrderRefusedException( MediaCatalogueOrderRefusal::CATALOGUES , 'The order is refused.' , missing : [ 'documents' ] ) ;

        $this->assertSame( [ MediaCatalogueOrder::MISSING => [ 'documents' ] ] , $missing->keys() ) ;
        $this->assertSame( [] , new MediaCatalogueOrderRefusedException( MediaCatalogueOrderRefusal::INVALID , 'The order cannot be read.' )->keys() ) ;
    }
}
