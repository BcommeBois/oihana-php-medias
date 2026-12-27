<?php

namespace oihana\medias\helpers ;

use oihana\files\enums\FileMimeType ;
use oihana\medias\Catalogue ;

/**
 * Tells whether a browser shows a type of file in its page : an image, a sound, a video or a PDF. It can only save any
 * other.
 *
 * ```php
 * mediaIsShown( 'application/pdf' ) ; // true
 * mediaIsShown( 'application/zip' ) ; // false
 * ```
 *
 * @param string $mimeType The MIME type, normalized.
 *
 * @return bool
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaIsShown( string $mimeType ) :bool
{
    return str_starts_with( $mimeType , Catalogue::AUDIO_FAMILY )
        || str_starts_with( $mimeType , Catalogue::IMAGE_FAMILY )
        || str_starts_with( $mimeType , Catalogue::VIDEO_FAMILY )
        || $mimeType === FileMimeType::PDF ;
}
