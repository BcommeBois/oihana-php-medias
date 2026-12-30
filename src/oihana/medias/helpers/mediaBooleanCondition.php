<?php

namespace oihana\medias\helpers ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;

use function oihana\arango\db\helpers\aqlValue ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\betweenParentheses ;

/**
 * Writes the condition of a filter on a yes or no the query works out : what {@see mediaHeldCondition()} and
 * {@see mediaUsedCondition()} share.
 *
 * ```php
 * echo mediaBooleanCondition( 'open' , 'doc.open' , [ 'key' => 'open' , 'val' => false ] ) ; // (doc.open == false)
 * ```
 *
 * It takes `eq` (the default) and `ne`, with `true` or `false` ({@see mediaFilterOperator()}). Another value is refused.
 *
 * @param string       $name       The key of the filter, for the refusals.
 * @param string       $expression The AQL expression of the value compared.
 * @param array<mixed> $init       The filter of the request : `key`, `op`, `val`.
 *
 * @return string The condition, between parentheses : a `not` written before it bears on all of it.
 *
 * @throws RequestValidationException When the filter cannot be read — a `400`.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaBooleanCondition( string $name , string $expression , array $init ) :string
{
    $operator = mediaFilterOperator( $name , $init ) ;
    $value    = $init[ FilterParam::VAL ] ?? null ;

    if ( !is_bool( $value ) || !in_array( $operator , [ FilterComparator::EQ , FilterComparator::NE ] , true ) )
    {
        throw new RequestValidationException( sprintf
        (
            'The filter "%s" expects true or false, with the operator eq or ne.' ,
            $name
        ) ) ;
    }

    $expected  = aqlValue( $value ) ;
    $condition = $operator === FilterComparator::EQ ? equal( $expression , $expected ) : notEqual( $expression , $expected ) ;

    return betweenParentheses( $condition , trim : false ) ;
}
