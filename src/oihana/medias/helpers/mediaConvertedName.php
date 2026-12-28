<?php

namespace oihana\medias\helpers ;

use oihana\files\enums\FileMimeType ;

/**
 * Returns the name of a media whose file is kept in another type : the extension of the type received becomes the one of
 * the type kept. A name without it stays as it is.
 *
 * ```php
 * mediaConvertedName( 'logo.PNG'    , 'image/png' , 'image/webp' ) ; // 'logo.webp'
 * mediaConvertedName( 'Spring fair' , 'image/png' , 'image/webp' ) ; // 'Spring fair'
 * ```
 *
 * @param string $name The name.
 * @param string $from The type received.
 * @param string $to   The type kept.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaConvertedName( string $name , string $from , string $to ) :string
{
    $extensionsOf = static fn( string $mimeType ) :array => array_values( array_filter( (array) FileMimeType::getExtension( $mimeType ) , is_string( ... ) ) ) ;

    $kept      = $extensionsOf( $to )[ 0 ] ?? null ;
    $lower     = strtolower( $name ) ;
    $extension = array_find( $extensionsOf( $from ) , static fn( string $extension ) :bool => $lower !== $extension && str_ends_with( $lower , $extension ) ) ;

    return $kept === null || $extension === null ? $name : substr( $name , 0 , -strlen( $extension ) ) . $kept ;
}
