<?php

namespace oihana\medias\helpers ;

use InvalidArgumentException ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\exceptions\RequestValidationException ;

/**
 * Writes the condition of the filter of a property : the records that show a media under it, or those that show none
 * ({@see mediaHeldExpression()}). The key of the filter is the name of the property.
 *
 * ```
 * ?filter={"key":"logo","val":true}
 * ?filter={"key":"logo","val":false}
 * ```
 *
 * It is a filter of the model of the records, given the collection of their links with the media :
 *
 * ```php
 * AQL::FILTERS =>
 * [
 *     'logo' => fn( array $init , array &$binds , string $docRef ) :string
 *         => mediaHeldCondition( 'shop_has_media' , 'logo' , $init , $docRef ) ,
 * ]
 * ```
 *
 * It takes `eq` (the default) and `ne`, with `true` or `false`. Another value is refused.
 *
 * @param string       $links    The collection of the links between the records and the media.
 * @param string       $property The name of the property : `logo`.
 * @param array<mixed> $init     The filter of the request : `key`, `op`, `val`.
 * @param string       $docRef   The reference of the record in the query.
 *
 * @return string The condition, between parentheses : a `not` written before it bears on all of it.
 *
 * @throws InvalidArgumentException   If the name of the property is not one a property may have.
 * @throws RequestValidationException When the filter cannot be read — a `400`.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaHeldCondition( string $links , string $property , array $init , string $docRef = AQL::DOC ) :string
{
    return mediaBooleanCondition( $property , mediaHeldExpression( $links , $property , $docRef ) , $init ) ;
}
