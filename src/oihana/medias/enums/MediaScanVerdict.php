<?php

namespace oihana\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What an examiner says of a file ({@see \oihana\medias\MediaScanner}). Only {@see self::CLEAN} lets in a file received by a share
 * link ; {@see self::INFECTED} refuses any.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\enums
 */
class MediaScanVerdict
{
    use ConstantsTrait ;

    /**
     * The whole file was examined, and nothing was found.
     */
    public const string CLEAN = 'clean' ;

    /**
     * Something harmful was found.
     */
    public const string INFECTED = 'infected' ;

    /**
     * The file was not examined, or not whole : it is encrypted, too large, or too long to open. Nothing says it is harmful,
     * nothing says it is not : someone decides for a file received by a share link, and a file sent by an account enters.
     */
    public const string UNEXAMINED = 'unexamined' ;
}
