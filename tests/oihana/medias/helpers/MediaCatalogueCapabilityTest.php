<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaCatalogueCapability ;

/**
 * Tests of {@see mediaCatalogueCapability()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaCatalogueCapabilityTest extends TestCase
{
    public function testTheCapabilityOfACatalogue() :void
    {
        $this->assertSame( 'catalogue.posters'     , mediaCatalogueCapability( 'posters' ) ) ;
        $this->assertSame( 'catalogue.data_sheets' , mediaCatalogueCapability( 'data_sheets' ) ) ;
    }
}
