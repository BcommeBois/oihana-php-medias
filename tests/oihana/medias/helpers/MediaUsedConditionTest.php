<?php

namespace tests\oihana\medias\helpers ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;
use oihana\medias\enums\MediaProp ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaUsedCondition ;
use function oihana\medias\helpers\mediaUsedExpression ;

/**
 * The filter `used` of the media.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaUsedCondition' )]
final class MediaUsedConditionTest extends TestCase
{
    /**
     * The collection of the links.
     */
    private const string LINKS = 'shop_has_media' ;

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function filters() :array
    {
        return
        [
            'used'              => [ [ FilterParam::VAL => true  ] , '== true'  ] ,
            'not used'          => [ [ FilterParam::VAL => false ] , '== false' ] ,
            'an empty operator' => [ [ FilterParam::OP => '' , FilterParam::VAL => false ] , '== false' ] ,
            'eq'                => [ [ FilterParam::OP => FilterComparator::EQ , FilterParam::VAL => true ] , '== true' ] ,
            'ne'                => [ [ FilterParam::OP => FilterComparator::NE , FilterParam::VAL => true ] , '!= true' ] ,
        ] ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusals() :array
    {
        $value = 'The filter "used" expects true or false, with the operator eq or ne.' ;

        return
        [
            'no value'                => [ [] , $value ] ,
            'null'                    => [ [ FilterParam::VAL => null ] , $value ] ,
            'a text'                  => [ [ FilterParam::VAL => 'false' ] , $value ] ,
            'a number'                => [ [ FilterParam::VAL => 0 ] , $value ] ,
            'a list'                  => [ [ FilterParam::VAL => [ true ] ] , $value ] ,
            'a list with in'          => [ [ FilterParam::OP => FilterComparator::IN , FilterParam::VAL => [ true , false ] ] , $value ] ,
            'a value with nin'        => [ [ FilterParam::OP => FilterComparator::NIN , FilterParam::VAL => true ] , $value ] ,
            'an operator of a number' => [ [ FilterParam::OP => FilterComparator::LE , FilterParam::VAL => true ] , 'The filter "used" takes the operators eq, ne, in and nin.' ] ,
            'another parameter'       => [ [ FilterParam::VAL => true , 'alt' => 'upper' ] , 'The filter "used" does not take "alt".' ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $filter
     * @param string               $message
     */
    #[DataProvider( 'refusals' )]
    public function testAFilterThatCannotBeReadIsRefused( array $filter , string $message ) :void
    {
        $this->expectExceptionObject( new RequestValidationException( $message ) ) ;

        mediaUsedCondition( self::LINKS , [ FilterParam::KEY => MediaProp::USED , ...$filter ] ) ;
    }

    /**
     * @param array<string, mixed> $filter
     * @param string               $comparison
     */
    #[DataProvider( 'filters' )]
    public function testItComparesWhetherARecordShowsTheMedia( array $filter , string $comparison ) :void
    {
        $this->assertSame
        (
            '(' . mediaUsedExpression( self::LINKS , 'media' ) . ' ' . $comparison . ')' ,
            mediaUsedCondition( self::LINKS , [ FilterParam::KEY => MediaProp::USED , ...$filter ] , 'media' )
        ) ;
    }

    public function testItReadsTheRecordOfTheQueryByDefault() :void
    {
        $this->assertSame
        (
            '(' . mediaUsedExpression( self::LINKS ) . ' == false)' ,
            mediaUsedCondition( self::LINKS , [ FilterParam::KEY => MediaProp::USED , FilterParam::VAL => false ] )
        ) ;
    }
}
