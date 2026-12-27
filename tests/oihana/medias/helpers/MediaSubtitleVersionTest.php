<?php

namespace tests\oihana\medias\helpers ;

use oihana\medias\MediaSize ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaSubtitleVersion ;

/**
 * Tests of {@see mediaSubtitleVersion()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaSubtitleVersion' )]
final class MediaSubtitleVersionTest extends TestCase
{
    public function testItIsTheStartOfTheHash() :void
    {
        $version = mediaSubtitleVersion( '3f9a1c2e5b7d4a60' . str_repeat( '0' , 48 ) ) ;

        $this->assertSame( '3f9a1c2e5b7d4a60' , $version ) ;
        $this->assertSame( MediaSize::VERSION_LENGTH , strlen( $version ) ) ;
    }
}
