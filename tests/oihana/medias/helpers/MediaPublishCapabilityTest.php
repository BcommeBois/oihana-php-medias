<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaPublishCapability ;

/**
 * Tests of {@see mediaPublishCapability()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaPublishCapabilityTest extends TestCase
{
    public function testTheCapabilityOfPublishingInACatalogue() :void
    {
        $this->assertSame( 'publish.posters'     , mediaPublishCapability( 'posters' ) ) ;
        $this->assertSame( 'publish.data_sheets' , mediaPublishCapability( 'data_sheets' ) ) ;
    }
}
