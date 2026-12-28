<?php

namespace oihana\medias\helpers ;

use oihana\arango\db\enums\AQL ;

use org\schema\constants\Schema ;

use function oihana\arango\db\functions\arrays\length ;
use function oihana\arango\db\functions\document ;
use function oihana\arango\db\operations\aqlFilter ;
use function oihana\arango\db\operations\aqlFor ;
use function oihana\arango\db\operations\aqlLimit ;
use function oihana\arango\db\operations\aqlReturn ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\compile ;
use function oihana\core\strings\key ;

/**
 * Writes in AQL whether a record still there shows a media, `true` or `false` : the value a filter compares
 * ({@see mediaUsedCondition()}) and a facet counts.
 *
 * ```php
 * echo mediaUsedExpression( 'shop_has_media' ) ;
 * ```
 *
 * ```aql
 * (LENGTH(FOR mediaUse IN shop_has_media
 *     FILTER mediaUse._to == doc._id && DOCUMENT(mediaUse._from) != null
 *     LIMIT 1
 *     RETURN 1) > 0)
 * ```
 *
 * It stops at the first record found. A link whose record is gone is no use : nothing shows the media there.
 *
 * 🚨 The rule is that of {@see \oihana\medias\MediaAttacher::uses()}, which refuses to throw away a media that is used,
 * written once there and once here : they change together.
 *
 * @param string $links  The collection of the links between the records and the media.
 * @param string $docRef The reference of the media in the query.
 *
 * @return string The expression, between parentheses.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaUsedExpression( string $links , string $docRef = AQL::DOC ) :string
{
    $use = 'mediaUse' ;

    $uses = length( compile
    ([
        aqlFor   ( [ AQL::DOC_REF => $use , AQL::IN => $links ] ) ,
        aqlFilter
        ([
            equal   ( key( Schema::_TO , $use ) , key( Schema::_ID , $docRef ) ) ,
            notEqual( document( key( Schema::_FROM , $use ) ) , AQL::NULL ) ,
        ]) ,
        aqlLimit ( 1 ) ,
        aqlReturn( 1 ) ,
    ]) ) ;

    return betweenParentheses( greaterThan( $uses , 0 ) , trim : false ) ;
}
