<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\files\formatFileSize ;
use function oihana\medias\helpers\mediaTrashLabel ;

/**
 * Tests of {@see mediaTrashLabel()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaTrashLabelTest extends TestCase
{
    public function testAnEmptyTrashShowsItsCountAlone() :void
    {
        $this->assertSame( '0' , mediaTrashLabel( 0 , 0 ) ) ;
    }

    public function testATrashThatHoldsMediaShowsTheirBytes() :void
    {
        $this->assertSame( '3 (' . formatFileSize( 9437184 ) . ')' , mediaTrashLabel( 3 , 9437184 ) ) ;
    }
}
