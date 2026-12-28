<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaUsedExpression ;

/**
 * Whether a record shows a media, written in AQL.
 *
 * The rule itself is that of {@see \oihana\medias\MediaAttacher::uses()} : what is checked here is the text sent to the
 * base.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaUsedExpression' )]
final class MediaUsedExpressionTest extends TestCase
{
    public function testItLooksForOneLinkFromARecordStillThere() :void
    {
        $this->assertSame
        (
            '(LENGTH(FOR mediaUse IN shop_has_media FILTER mediaUse._to == doc._id && DOCUMENT(mediaUse._from) != null LIMIT 1 RETURN 1) > 0)' ,
            mediaUsedExpression( 'shop_has_media' )
        ) ;
    }

    public function testItReadsTheCollectionAndTheRecordItIsGiven() :void
    {
        $this->assertSame
        (
            '(LENGTH(FOR mediaUse IN links FILTER mediaUse._to == media._id && DOCUMENT(mediaUse._from) != null LIMIT 1 RETURN 1) > 0)' ,
            mediaUsedExpression( 'links' , 'media' )
        ) ;
    }
}
