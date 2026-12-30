<?php

namespace tests\oihana\medias\helpers ;

use InvalidArgumentException ;

use oihana\arango\db\enums\AQL ;
use oihana\medias\enums\MediaProp ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaHeldExpression ;
use function oihana\medias\helpers\mediaPropertyRelation ;

/**
 * Whether a record shows a media under a property, written in AQL.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaHeldExpression' )]
final class MediaHeldExpressionTest extends TestCase
{
    public function testItLooksForOneMediaTheRecordShows() :void
    {
        $this->assertSame
        (
            '(LENGTH(FOR mediaHeld IN shop_has_media FILTER mediaHeld._from == doc._id && mediaHeld.property == \'logo\' '
            . 'LET mediaShown = DOCUMENT(mediaHeld._to) '
            . 'FILTER mediaShown != null && mediaShown.closedIn == null && mediaShown.trashed == null LIMIT 1 RETURN 1) > 0)' ,
            mediaHeldExpression( 'shop_has_media' , 'logo' )
        ) ;
    }

    public function testItReadsTheCollectionThePropertyAndTheRecordItIsGiven() :void
    {
        $expression = mediaHeldExpression( 'links' , 'logoDark' , 'shop' ) ;

        $this->assertStringContainsString( 'FOR mediaHeld IN links FILTER mediaHeld._from == shop._id && mediaHeld.property == \'logoDark\'' , $expression ) ;
        $this->assertStringNotContainsString( 'doc.' , $expression ) ;
    }

    /**
     * The record and the filter follow one rule, written twice : a condition added to the relation alone would leave the
     * filter count a media the record does not show.
     */
    public function testItKeepsTheMediaTheRelationKeepsButForTheCatalogues() :void
    {
        $conditions = array_column( mediaPropertyRelation( 'shopHasMedia' , 'logo' , '/medias' )[ AQL::WHERE ] , 0 ) ;

        $this->assertSame( [ MediaProp::CATALOGUE , MediaProp::CLOSED_IN , MediaProp::TRASHED ] , $conditions ) ;

        $expression = mediaHeldExpression( 'shop_has_media' , 'logo' ) ;

        foreach ( array_diff( $conditions , [ MediaProp::CATALOGUE ] ) as $name )
        {
            $this->assertStringContainsString( sprintf( 'mediaShown.%s == null' , $name ) , $expression ) ;
        }
    }

    public function testThePropertyMustBeOneAPropertyMayHave() :void
    {
        $this->expectExceptionObject( new InvalidArgumentException( 'The name of a media property must match' ) ) ;

        mediaHeldExpression( 'shop_has_media' , "logo' || true" ) ;
    }
}
