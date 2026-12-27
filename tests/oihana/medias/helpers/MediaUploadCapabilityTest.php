<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaUploadCapability ;

/**
 * Tests of {@see mediaUploadCapability()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaUploadCapabilityTest extends TestCase
{
    public function testTheCapabilityOfSendingIntoACatalogue() :void
    {
        $this->assertSame( 'upload.posters'     , mediaUploadCapability( 'posters' ) ) ;
        $this->assertSame( 'upload.data_sheets' , mediaUploadCapability( 'data_sheets' ) ) ;
    }
}
