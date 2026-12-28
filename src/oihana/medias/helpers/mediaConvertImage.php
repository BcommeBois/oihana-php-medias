<?php

namespace oihana\medias\helpers ;

use Imagick ;
use ImagickException ;
use ImagickPixel ;
use LogicException ;

use oihana\enums\Char ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\enums\WriteImageOption ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;
use oihana\medias\Catalogue ;
use oihana\medias\MediaConversion ;

use function oihana\files\images\orientImage ;
use function oihana\files\images\writeImage ;

/**
 * Writes an image in the type a conversion keeps, in a temporary file, and returns the path of that file : the caller
 * removes it. The image given is left as it is.
 *
 * The image is turned upright, and keeps its dimensions. What a camera wrote in it is not copied. Its first image is
 * written, when it holds several. A JPEG has no transparency : what lies behind is white. The colors of a printer (CMYK)
 * become those of a screen.
 *
 * ```php
 * $path = mediaConvertImage( '/tmp/logo.png' , new MediaConversion( 'image/png' , 'image/webp' , lossless : true ) ) ;
 * ```
 *
 * @param string          $file       The path of the image.
 * @param MediaConversion $conversion The type it is written in, and how.
 *
 * @return string
 *
 * @throws DirectoryException When the temporary directory cannot be used.
 * @throws FileException      When the image cannot be written.
 * @throws ImagickException   When the image cannot be read, or is too large for the type : a WebP has 16 383 pixels a side
 *                            at most.
 * @throws LogicException     When no temporary file can be made.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaConvertImage( string $file , MediaConversion $conversion ) :string
{
    $image     = new Imagick( $file . Char::LEFT_BRACKET . 0 . Char::RIGHT_BRACKET ) ;
    $temporary = null ;
    $written   = false ;

    try
    {
        $temporary = tempnam( sys_get_temp_dir() , 'media-conversion-' ) ;

        if ( $temporary === false )
        {
            // tempnam() fails only when the temporary directory of the system cannot be written either.
            // @codeCoverageIgnoreStart
            throw new LogicException( 'No temporary file can be made to convert an image.' ) ;
            // @codeCoverageIgnoreEnd
        }

        orientImage( $image ) ;

        if ( $image->getImageColorspace() === Imagick::COLORSPACE_CMYK )
        {
            $image->transformImageColorspace( Imagick::COLORSPACE_SRGB ) ; // a JPEG would keep them
        }

        if ( $conversion->to === ImageMimeType::JPEG && $image->getImageAlphaChannel() )
        {
            $image->setImageBackgroundColor( new ImagickPixel( 'white' ) ) ;
            $image->setImageAlphaChannel( Imagick::ALPHACHANNEL_REMOVE ) ;
        }

        writeImage
        (
            $image ,
            $temporary ,
            [
                WriteImageOption::FORMAT   => array_search( $conversion->to , Catalogue::COPY_FORMATS , true ) ,
                WriteImageOption::LOSSLESS => $conversion->lossless ,
                WriteImageOption::QUALITY  => $conversion->quality ?? WriteImageOption::DEFAULT_QUALITY ,
            ]
        ) ;

        clearstatcache( true , $temporary ) ;

        $written = true ;

        return $temporary ;
    }
    finally
    {
        $image->clear() ;

        if ( !$written && is_string( $temporary ) && is_file( $temporary ) )
        {
            unlink( $temporary ) ;
        }
    }
}
