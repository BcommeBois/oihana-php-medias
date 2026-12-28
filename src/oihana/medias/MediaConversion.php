<?php

namespace oihana\medias ;

use InvalidArgumentException ;

use oihana\files\enums\ImageMimeType ;
use oihana\files\enums\WriteImageOption ;

use xyz\oihana\schema\constants\Oihana ;

use function oihana\medias\helpers\mediaHasPixels ;

/**
 * What a catalogue does with an image of a type : it keeps it in another one, a PNG as a WebP.
 *
 * ```php
 * $logo  = new MediaConversion( 'image/png' , 'image/webp' , lossless : true ) ;
 * $photo = MediaConversion::fromArray( [ 'from' => 'image/jpeg' , 'to' => 'image/webp' , 'quality' => 90 ] , 'posters' ) ;
 *
 * $photo->toArray() ; // [ 'from' => 'image/jpeg' , 'to' => 'image/webp' , 'lossless' => false , 'quality' => 90 ]
 * ```
 *
 * The file received is not kept, nor the images that follow the first one, in an animated GIF. The conversion is made when
 * the file enters ({@see MediaRecorder}) : the media already in the catalogue stay as they are.
 *
 * `lossless` keeps every point, for a logo or a drawing ; a photo weighs far more this way. A PNG always does, a JPEG
 * never can.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias
 */
final readonly class MediaConversion
{
    /**
     * Creates a conversion.
     *
     * @param string    $from     The type received : an image made of pixels, by its full type.
     * @param string    $to       The type kept : one of {@see Catalogue::COPY_FORMATS}.
     * @param bool|null $lossless Whether every point is kept ; null for the choice of the type : true for a PNG only.
     * @param int|null  $quality  The quality, from 1 to 100, when it is not lossless ; null for
     *                            {@see WriteImageOption::DEFAULT_QUALITY}.
     *
     * @throws InvalidArgumentException If a value cannot be read, or the two types are the same.
     */
    public function __construct( public string $from , public string $to , ?bool $lossless = null , ?int $quality = null )
    {
        if ( preg_match( Catalogue::MIME_TYPE_PATTERN , $from ) !== 1 || str_ends_with( $from , '*' ) || !mediaHasPixels( $from ) )
        {
            throw new InvalidArgumentException( sprintf( 'A conversion receives an image made of pixels, by its full type, "%s" given.' , $from ) ) ;
        }

        if ( !in_array( $to , Catalogue::COPY_FORMATS , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'A conversion keeps one of %s, "%s" given.' , implode( ', ' , Catalogue::COPY_FORMATS ) , $to ) ) ;
        }

        if ( $from === $to )
        {
            throw new InvalidArgumentException( sprintf( 'A conversion keeps another type than the one it receives, "%s" given twice.' , $from ) ) ;
        }

        if ( $to === ImageMimeType::JPEG && $lossless === true )
        {
            throw new InvalidArgumentException( sprintf( 'The conversion of "%s" cannot be lossless : a JPEG loses some of the image.' , $from ) ) ;
        }

        if ( $to === ImageMimeType::PNG && $lossless === false )
        {
            throw new InvalidArgumentException( sprintf( 'The conversion of "%s" is lossless : a PNG keeps the whole image.' , $from ) ) ;
        }

        $this->lossless = $lossless ?? $to === ImageMimeType::PNG ;

        if ( $quality !== null && $this->lossless )
        {
            throw new InvalidArgumentException( sprintf( 'The conversion of "%s" is lossless : it has no quality.' , $from ) ) ;
        }

        if ( $quality !== null && ( $quality < 1 || $quality > 100 ) )
        {
            throw new InvalidArgumentException( sprintf( 'The quality of the conversion of "%s" must be from 1 to 100, %d given.' , $from , $quality ) ) ;
        }

        $this->quality = $this->lossless ? null : $quality ?? WriteImageOption::DEFAULT_QUALITY ;
    }

    /**
     * The keys a conversion may hold.
     */
    private const array KEYS =
    [
        Oihana::FROM     ,
        Oihana::LOSSLESS ,
        Oihana::QUALITY  ,
        Oihana::TO       ,
    ] ;

    /**
     * Whether every point of the image is kept.
     */
    public bool $lossless ;

    /**
     * The quality, from 1 to 100 ; null when it is lossless.
     */
    public ?int $quality ;

    /**
     * Creates a conversion from one entry of the `conversions` of a catalogue.
     *
     * @param array<mixed> $definition The entry, with the keys `from`, `to`, `lossless` and `quality`.
     * @param string       $catalogue  The key of the catalogue, for the messages.
     *
     * @return MediaConversion
     *
     * @throws InvalidArgumentException If the entry cannot be read, or holds a key a conversion does not know.
     */
    public static function fromArray( array $definition , string $catalogue ) :MediaConversion
    {
        $unknown = array_diff( array_map( strval( ... ) , array_keys( $definition ) ) , self::KEYS ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'A conversion of the catalogue "%s" has keys it does not know : %s.' , $catalogue , implode( ', ' , $unknown ) ) ) ;
        }

        $from     = $definition[ Oihana::FROM     ] ?? null ;
        $to       = $definition[ Oihana::TO       ] ?? null ;
        $lossless = $definition[ Oihana::LOSSLESS ] ?? null ;
        $quality  = $definition[ Oihana::QUALITY  ] ?? null ;

        if ( !is_string( $from ) || !is_string( $to ) )
        {
            throw new InvalidArgumentException( sprintf( 'A conversion of the catalogue "%s" must have two types, "%s" and "%s", as strings.' , $catalogue , Oihana::FROM , Oihana::TO ) ) ;
        }

        if ( $lossless !== null && !is_bool( $lossless ) )
        {
            throw new InvalidArgumentException( sprintf( 'The conversion of "%s" of the catalogue "%s" must be lossless or not : true or false.' , $from , $catalogue ) ) ;
        }

        if ( $quality !== null && !is_int( $quality ) )
        {
            throw new InvalidArgumentException( sprintf( 'The conversion of "%s" of the catalogue "%s" must give its quality as a number.' , $from , $catalogue ) ) ;
        }

        return new MediaConversion( $from , $to , $lossless , $quality ) ;
    }

    /**
     * Returns the conversion as it is written and served : `lossless` is always given, the quality when it is not.
     *
     * @return array{from: string, to: string, lossless: bool, quality?: int}
     */
    public function toArray() :array
    {
        return
        [
            Oihana::FROM     => $this->from ,
            Oihana::TO       => $this->to ,
            Oihana::LOSSLESS => $this->lossless ,
            ...( $this->quality === null ? [] : [ Oihana::QUALITY => $this->quality ] ) ,
        ] ;
    }
}
