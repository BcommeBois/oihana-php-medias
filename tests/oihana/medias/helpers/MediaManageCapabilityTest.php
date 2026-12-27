<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaManageCapability ;

/**
 * Tests of {@see mediaManageCapability()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaManageCapabilityTest extends TestCase
{
    public function testTheCapabilityOfManagingACatalogue() :void
    {
        $this->assertSame( 'manage.posters'     , mediaManageCapability( 'posters' ) ) ;
        $this->assertSame( 'manage.data_sheets' , mediaManageCapability( 'data_sheets' ) ) ;
    }
}
