<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaConvertedName ;

/**
 * Tests of {@see mediaConvertedName()} : the extension of a name follows the type its file is kept in.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaConvertedName' )]
final class MediaConvertedNameTest extends TestCase
{
    public function testTheExtensionOfTheTypeReceivedBecomesTheOneOfTheTypeKept() :void
    {
        $this->assertSame( 'logo.webp'     , mediaConvertedName( 'logo.png'     , 'image/png'  , 'image/webp' ) ) ;
        $this->assertSame( 'Logo.webp'     , mediaConvertedName( 'Logo.PNG'     , 'image/png'  , 'image/webp' ) ) ;
        $this->assertSame( 'logo.v2.webp'  , mediaConvertedName( 'logo.v2.png'  , 'image/png'  , 'image/webp' ) ) ;
        $this->assertSame( 'Façade.webp'   , mediaConvertedName( 'Façade.jpg'   , 'image/jpeg' , 'image/webp' ) ) ;
        $this->assertSame( 'facade.webp'   , mediaConvertedName( 'facade.jpeg'  , 'image/jpeg' , 'image/webp' ) ) ;
    }

    public function testANameWithoutThisExtensionStaysAsItIs() :void
    {
        $this->assertSame( 'Spring fair' , mediaConvertedName( 'Spring fair' , 'image/png'       , 'image/webp' ) ) ;
        $this->assertSame( 'logo.gif'    , mediaConvertedName( 'logo.gif'    , 'image/png'       , 'image/webp' ) ) ;
        $this->assertSame( '.png'        , mediaConvertedName( '.png'        , 'image/png'       , 'image/webp' ) , 'nothing would be left of it' ) ;
        $this->assertSame( ''            , mediaConvertedName( ''            , 'image/png'       , 'image/webp' ) ) ;
        $this->assertSame( 'logo.png'    , mediaConvertedName( 'logo.png'    , 'unknown/unknown' , 'image/webp' ) ) ;
        $this->assertSame( 'logo.png'    , mediaConvertedName( 'logo.png'    , 'image/png'       , 'unknown/unknown' ) ) ;
    }
}
