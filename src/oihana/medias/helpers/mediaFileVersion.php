<?php

namespace oihana\medias\helpers ;

use oihana\medias\MediaSize ;

/**
 * Returns the version of a file sent as it is : the first characters of its hash.
 *
 * Its address carries it — the subtitles of a video (`?subtitle=fr&v=…`), an image no copy stands for (`?v=…`,
 * {@see mediaIsShownByItself()}) — : a reader may keep the file for good, and another file has another address. It is no
 * secret, as the version of a copy ({@see mediaCopyVersion()}).
 *
 * ```php
 * mediaFileVersion( '3f9a1c2e5b7d4a60c81e…' ) ; // '3f9a1c2e5b7d4a60'
 * ```
 *
 * @param string $sha256 The SHA-256 hash of the file.
 *
 * @return string {@see MediaSize::VERSION_LENGTH} hexadecimal characters.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaFileVersion( string $sha256 ) :string
{
    return substr( $sha256 , 0 , MediaSize::VERSION_LENGTH ) ;
}
