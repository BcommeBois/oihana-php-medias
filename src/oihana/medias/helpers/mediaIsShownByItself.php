<?php

namespace oihana\medias\helpers ;

use oihana\medias\Catalogue ;

/**
 * Tells whether an image is shown by its own file, because no copy stands for it : a drawing (SVG), never copied, or any
 * image of a catalogue that makes no copies.
 *
 * Its address then carries its version ({@see mediaFileVersion()}), so that a reader may keep it for good, as a copy. The
 * original of an image that has copies is not shown by itself, nor is a document, a video or a sound.
 *
 * ```php
 * mediaIsShownByItself( $icons  , 'image/svg+xml'   ) ; // true
 * mediaIsShownByItself( $photos , 'image/jpeg'      ) ; // false, its copies are shown
 * mediaIsShownByItself( $sheets , 'application/pdf' ) ; // false
 * ```
 *
 * @param Catalogue|null $catalogue The catalogue of the media ; null when it is no longer declared.
 * @param string         $mimeType  The type of its file.
 *
 * @return bool
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaIsShownByItself( ?Catalogue $catalogue , string $mimeType ) :bool
{
    return str_starts_with( $mimeType , Catalogue::IMAGE_FAMILY ) && !( $catalogue?->hasCopies() === true && mediaHasPixels( $mimeType ) ) ;
}
