<?php

namespace tests\oihana\medias\helpers ;

use oihana\files\enums\SvgThreat ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\exceptions\MediaRejectedException ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaAssertSafeSvg ;

/**
 * The refusal of a SVG that does more than draw.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaAssertSafeSvg' )]
final class MediaAssertSafeSvgTest extends TestCase
{
    public function testASafeSvgPasses() :void
    {
        $this->expectNotToPerformAssertions() ;

        mediaAssertSafeSvg( 'icons' , [] ) ;
    }

    public function testTheRefusalNamesTheCatalogueAndEveryReason() :void
    {
        try
        {
            mediaAssertSafeSvg( 'icons' , [ SvgThreat::EVENT , SvgThreat::SCRIPT ] ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( MediaRejection::UNSAFE_SVG , $rejection->reason ) ;
            $this->assertSame( 'icons' , $rejection->catalogue ) ;
            $this->assertSame( [ 'threats' => [ 'event' , 'script' ] ] , $rejection->details ) ;
            $this->assertSame( 'The SVG is not safe : event, script.' , $rejection->getMessage() ) ;
            return ;
        }

        $this->fail( 'The SVG should be refused.' ) ;
    }
}
