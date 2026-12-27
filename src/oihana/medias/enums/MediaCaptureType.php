<?php

namespace oihana\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What an application may offer to make on the spot in a catalogue ({@see \oihana\medias\MediaCapture}).
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\enums
 */
class MediaCaptureType
{
    use ConstantsTrait ;

    /**
     * A photo, taken with the camera.
     */
    public const string PHOTO = 'photo' ;

    /**
     * A film, made with the camera.
     */
    public const string VIDEO = 'video' ;

    /**
     * A voice, recorded with the microphone.
     */
    public const string VOICE = 'voice' ;
}
