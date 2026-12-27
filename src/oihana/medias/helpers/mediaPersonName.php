<?php

namespace oihana\medias\helpers ;

use oihana\enums\Char ;

use org\schema\constants\Schema ;

/**
 * Names a person : the given name, then the family name ; the one there is, when the other is missing.
 *
 * ```php
 * echo mediaPersonName( (object) [ 'givenName' => 'Paul' , 'familyName' => 'Martin' ] ) ; // Paul Martin
 * echo mediaPersonName( [ 'familyName' => 'Martin' ] ) ;                                  // Martin
 * echo mediaPersonName( null ) ;                                                          // (an empty text)
 * ```
 *
 * @param mixed $person The person, an object or an array ; anything else has no name.
 *
 * @return string Empty without a name.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaPersonName( mixed $person ) :string
{
    $person = is_object( $person ) ? (array) $person : $person ;
    $names  = is_array( $person ) ? [ $person[ Schema::GIVEN_NAME ] ?? null , $person[ Schema::FAMILY_NAME ] ?? null ] : [] ;

    return trim( implode( Char::SPACE , array_map( trim( ... ) , array_filter( $names , is_string( ... ) ) ) ) ) ;
}
