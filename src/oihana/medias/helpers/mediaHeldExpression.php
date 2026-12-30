<?php

namespace oihana\medias\helpers ;

use InvalidArgumentException ;

use oihana\arango\db\enums\AQL ;
use oihana\medias\enums\MediaLinkField ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\MediaProperty ;

use org\schema\constants\Schema ;

use function oihana\arango\db\functions\arrays\length ;
use function oihana\arango\db\functions\document ;
use function oihana\arango\db\helpers\aqlString ;
use function oihana\arango\db\operations\aqlFilter ;
use function oihana\arango\db\operations\aqlFor ;
use function oihana\arango\db\operations\aqlLet ;
use function oihana\arango\db\operations\aqlLimit ;
use function oihana\arango\db\operations\aqlReturn ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\compile ;
use function oihana\core\strings\key ;

/**
 * Writes in AQL whether a record shows a media under a property, `true` or `false` : the value a filter compares
 * ({@see mediaHeldCondition()}) and a facet counts.
 *
 * ```php
 * echo mediaHeldExpression( 'shop_has_media' , 'logo' ) ;
 * ```
 *
 * ```aql
 * (LENGTH(FOR mediaHeld IN shop_has_media
 *     FILTER mediaHeld._from == doc._id && mediaHeld.property == 'logo'
 *     LET mediaShown = DOCUMENT(mediaHeld._to)
 *     FILTER mediaShown != null && mediaShown.closedIn == null && mediaShown.trashed == null
 *     LIMIT 1
 *     RETURN 1) > 0)
 * ```
 *
 * It stops at the first media found. A media of the trash or of a closed folder does not count : the record does not show it.
 *
 * 🚨 The rule is that of {@see mediaPropertyRelation()}, which gives the record its media, written once there and once here :
 * they change together. One part is left out, the catalogues the caller reads : for a property whose catalogue is not read by
 * everyone who reads the records, this value tells that a media is there to a person the record does not show it to.
 *
 * @param string $links    The collection of the links between the records and the media.
 * @param string $property The name of the property : `logo`.
 * @param string $docRef   The reference of the record in the query.
 *
 * @return string The expression, between parentheses.
 *
 * @throws InvalidArgumentException If the name of the property is not one a property may have.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaHeldExpression( string $links , string $property , string $docRef = AQL::DOC ) :string
{
    if ( preg_match( MediaProperty::NAME_PATTERN , $property ) !== 1 )
    {
        throw new InvalidArgumentException( sprintf
        (
            'The name of a media property must match %s, "%s" given.' ,
            MediaProperty::NAME_PATTERN ,
            $property
        ) ) ;
    }

    $link  = 'mediaHeld'  ;
    $media = 'mediaShown' ;

    $medias = length( compile
    ([
        aqlFor   ( [ AQL::DOC_REF => $link , AQL::IN => $links ] ) ,
        aqlFilter
        ([
            equal( key( Schema::_FROM            , $link ) , key( Schema::_ID , $docRef ) ) ,
            equal( key( MediaLinkField::PROPERTY , $link ) , aqlString( $property ) ) ,
        ]) ,
        aqlLet   ( $media , document( key( Schema::_TO , $link ) ) ) ,
        aqlFilter
        ([
            notEqual( $media                               , AQL::NULL ) ,
            equal   ( key( MediaProp::CLOSED_IN , $media ) , AQL::NULL ) ,
            equal   ( key( MediaProp::TRASHED   , $media ) , AQL::NULL ) ,
        ]) ,
        aqlLimit ( 1 ) ,
        aqlReturn( 1 ) ,
    ]) ) ;

    return betweenParentheses( greaterThan( $medias , 0 ) , trim : false ) ;
}
