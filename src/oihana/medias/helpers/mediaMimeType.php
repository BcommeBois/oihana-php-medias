<?php

namespace oihana\medias\helpers ;

use oihana\medias\Catalogue ;
use oihana\medias\MediaTypes ;

use function oihana\files\getMimeType ;
use function oihana\files\getSoundMimeType ;
use function oihana\files\getSvgMimeType ;
use function oihana\files\isTextFile ;
use function oihana\files\matchesMimeType ;
use function oihana\files\normalizeMimeType ;

/**
 * Returns the type of a file a catalogue receives : the one `finfo` reads in its content, or a surer one, the first that counts :
 *
 * - the one its tracks tell, for a sound in the container of a video ({@see getSoundMimeType()}) ;
 * - the one of a SVG, for a drawing that starts with a comment or an empty line ({@see getSvgMimeType()}) ;
 * - the one its name tells, for a text ({@see mediaTextType()}).
 *
 * A type told counts when the catalogue, the media library and the property all take it. One that any of them does not take
 * changes nothing : a catalogue of plain texts still takes a Markdown, as a plain text, a catalogue of videos still
 * takes a voice, as a video, and a catalogue of texts still takes such a SVG, as a text.
 *
 * The type returned is not one the catalogue takes for all that : the caller checks it.
 *
 * ```php
 * mediaMimeType( $catalogue , $types , '/tmp/upload-7f3a' , [ 'README.md' ] ) ; // 'text/markdown'
 * ```
 *
 * @param Catalogue    $rules     The catalogue.
 * @param MediaTypes   $types     The types of file the media library takes.
 * @param string       $file      The path of the file.
 * @param list<mixed>  $names     The names the file may have, the surest first : the first that has an extension counts.
 * @param list<string> $mimeTypes The types the property takes ; none, any.
 *
 * @return string Empty when nothing tells it.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaMimeType( Catalogue $rules , MediaTypes $types , string $file , array $names = [] , array $mimeTypes = [] ) :string
{
    $read = normalizeMimeType( getMimeType( $file ) ?? '' ) ;
    $name = array_find( $names , static fn( mixed $name ) :bool => is_string( $name ) && pathinfo( trim( $name ) , PATHINFO_EXTENSION ) !== '' ) ;

    $told =
    [
        getSoundMimeType( $file ) ,
        getSvgMimeType( $file ) ,
        is_string( $name ) && isTextFile( $file ) ? mediaTextType( $read , $name , $types ) : null ,
    ] ;

    $taken = static fn( ?string $type ) :bool => $type !== null
        && $rules->admits( $type )
        && $types->admits( $type )
        && ( $mimeTypes === [] || matchesMimeType( $type , $mimeTypes ) ) ;

    return array_find( $told , $taken ) ?? $read ;
}
