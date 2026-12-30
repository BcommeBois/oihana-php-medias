<?php

namespace tests\oihana\medias\helpers ;

use InvalidArgumentException ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaHeldCondition ;
use function oihana\medias\helpers\mediaHeldExpression ;

/**
 * The filter of the records by the media they show.
 *
 * What it takes and refuses is that of every filter on a yes or no ({@see MediaBooleanConditionTest}).
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaHeldCondition' )]
final class MediaHeldConditionTest extends TestCase
{
    /**
     * The collection of the links.
     */
    private const string LINKS = 'shop_has_media' ;

    /**
     * The property that holds the media.
     */
    private const string LOGO = 'logo' ;

    public function testARefusalNamesTheProperty() :void
    {
        $this->expectExceptionObject( new RequestValidationException( 'The filter "logo" expects true or false, with the operator eq or ne.' ) ) ;

        mediaHeldCondition( self::LINKS , self::LOGO , [ FilterParam::KEY => self::LOGO , FilterParam::VAL => 'false' ] ) ;
    }

    public function testItComparesWhetherTheRecordShowsAMedia() :void
    {
        $this->assertSame
        (
            '(' . mediaHeldExpression( self::LINKS , self::LOGO , 'shop' ) . ' != true)' ,
            mediaHeldCondition( self::LINKS , self::LOGO , [ FilterParam::KEY => self::LOGO , FilterParam::OP => FilterComparator::NE , FilterParam::VAL => true ] , 'shop' )
        ) ;
    }

    public function testItReadsTheRecordOfTheQueryByDefault() :void
    {
        $this->assertSame
        (
            '(' . mediaHeldExpression( self::LINKS , self::LOGO ) . ' == false)' ,
            mediaHeldCondition( self::LINKS , self::LOGO , [ FilterParam::KEY => self::LOGO , FilterParam::VAL => false ] )
        ) ;
    }

    public function testThePropertyMustBeOneAPropertyMayHave() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        mediaHeldCondition( self::LINKS , 'the logo' , [ FilterParam::VAL => true ] ) ;
    }
}
