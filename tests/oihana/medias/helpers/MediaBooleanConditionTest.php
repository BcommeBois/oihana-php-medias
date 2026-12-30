<?php

namespace tests\oihana\medias\helpers ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaBooleanCondition ;

/**
 * The filter on a yes or no the query works out.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaBooleanCondition' )]
final class MediaBooleanConditionTest extends TestCase
{
    /**
     * The key of the filter.
     */
    private const string NAME = 'open' ;

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function filters() :array
    {
        return
        [
            'true'              => [ [ FilterParam::VAL => true  ] , '(doc.open == true)'  ] ,
            'false'             => [ [ FilterParam::VAL => false ] , '(doc.open == false)' ] ,
            'an empty operator' => [ [ FilterParam::OP => '' , FilterParam::VAL => false ] , '(doc.open == false)' ] ,
            'eq'                => [ [ FilterParam::OP => FilterComparator::EQ , FilterParam::VAL => true  ] , '(doc.open == true)'  ] ,
            'ne true'           => [ [ FilterParam::OP => FilterComparator::NE , FilterParam::VAL => true  ] , '(doc.open != true)'  ] ,
            'ne false'          => [ [ FilterParam::OP => FilterComparator::NE , FilterParam::VAL => false ] , '(doc.open != false)' ] ,
        ] ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusals() :array
    {
        $value = 'The filter "open" expects true or false, with the operator eq or ne.' ;

        return
        [
            'no value'                => [ [] , $value ] ,
            'null'                    => [ [ FilterParam::VAL => null    ] , $value ] ,
            'a text'                  => [ [ FilterParam::VAL => 'true'  ] , $value ] ,
            'a number'                => [ [ FilterParam::VAL => 1       ] , $value ] ,
            'a list'                  => [ [ FilterParam::VAL => [ true ] ] , $value ] ,
            'a value with in'         => [ [ FilterParam::OP => FilterComparator::IN  , FilterParam::VAL => true ] , $value ] ,
            'a value with nin'        => [ [ FilterParam::OP => FilterComparator::NIN , FilterParam::VAL => true ] , $value ] ,
            'an operator of a number' => [ [ FilterParam::OP => FilterComparator::GT  , FilterParam::VAL => true ] , 'The filter "open" takes the operators eq, ne, in and nin.' ] ,
            'another parameter'       => [ [ FilterParam::VAL => true , 'alt' => 'upper' ] , 'The filter "open" does not take "alt".' ] ,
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

        mediaBooleanCondition( self::NAME , 'doc.open' , [ FilterParam::KEY => self::NAME , ...$filter ] ) ;
    }

    /**
     * @param array<string, mixed> $filter
     * @param string               $condition
     */
    #[DataProvider( 'filters' )]
    public function testItComparesTheValueOfTheQuery( array $filter , string $condition ) :void
    {
        $this->assertSame( $condition , mediaBooleanCondition( self::NAME , 'doc.open' , [ FilterParam::KEY => self::NAME , ...$filter ] ) ) ;
    }
}
