<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaCopyName ;

/**
 * Tests of {@see mediaCopyName()} : the name of the record without the extension of its original.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaCopyName' )]
final class MediaCopyNameTest extends TestCase
{
    public function testLeavesOutTheExtensionOfTheOriginalOnly() :void
    {
        $this->assertSame( 'deck'      , mediaCopyName( 'deck.JPG'  , 'image/jpeg' ) ) ;
        $this->assertSame( 'deck'      , mediaCopyName( 'deck.jpeg' , 'image/jpeg' ) ) ;
        $this->assertSame( 'deck'      , mediaCopyName( 'deck'      , 'image/jpeg' ) ) ;
        $this->assertSame( 'deck.png'  , mediaCopyName( 'deck.png'  , 'image/jpeg' ) , 'not its own' ) ;
        $this->assertSame( 'plan.v2'   , mediaCopyName( 'plan.v2'   , 'image/png'  ) ) ;
    }
}
