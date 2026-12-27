<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaBrokenLinkCondition ;

/**
 * Tests of {@see mediaBrokenLinkCondition()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaBrokenLinkConditionTest extends TestCase
{
    /**
     * Between parentheses : a condition beside it, such as the type of the links, applies to both cases.
     */
    public function testALinkWhoseResourceOrMediaIsGone() :void
    {
        $this->assertSame( '(DOCUMENT(doc._from) == null || DOCUMENT(doc._to) == null)' , mediaBrokenLinkCondition() ) ;
    }
}
