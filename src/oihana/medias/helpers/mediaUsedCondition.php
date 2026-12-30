<?php

namespace oihana\medias\helpers ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\exceptions\RequestValidationException ;
use oihana\medias\enums\MediaProp ;

/**
 * Writes the condition of the filter `used` : the media a record still there shows, or those none shows
 * ({@see mediaUsedExpression()}).
 *
 * ```
 * ?filter={"key":"used","val":true}
 * ?filter={"key":"used","val":false}
 * ```
 *
 * 🚨 A media no record shows is not a media nobody needs : it may be shared, or its public address copied elsewhere.
 *
 * It is a filter of a model, given the collection of the links between the records and the media :
 *
 * ```php
 * AQL::FILTERS =>
 * [
 *     MediaProp::USED => fn( array $init , array &$binds , string $docRef ) :string
 *         => mediaUsedCondition( 'shop_has_media' , $init , $docRef ) ,
 * ]
 * ```
 *
 * It takes `eq` (the default) and `ne`, with `true` or `false`. Another value is refused.
 *
 * @param string       $links  The collection of the links between the records and the media.
 * @param array<mixed> $init   The filter of the request : `key`, `op`, `val`.
 * @param string       $docRef The reference of the media in the query.
 *
 * @return string The condition, between parentheses : a `not` written before it bears on all of it.
 *
 * @throws RequestValidationException When the filter cannot be read — a `400`.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaUsedCondition( string $links , array $init , string $docRef = AQL::DOC ) :string
{
    return mediaBooleanCondition( MediaProp::USED , mediaUsedExpression( $links , $docRef ) , $init ) ;
}
