<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaTrashCondition ;

/**
 * Tests of {@see mediaTrashCondition()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaTrashConditionTest extends TestCase
{
    public function testTheMediaOutOfTheTrash() :void
    {
        $this->assertSame( 'doc.trashed == null' , mediaTrashCondition() ) ;
        $this->assertSame( 'doc.trashed == null' , mediaTrashCondition( false ) ) ;
    }

    public function testTheMediaInTheTrash() :void
    {
        $this->assertSame( 'doc.trashed != null' , mediaTrashCondition( true ) ) ;
    }
}
