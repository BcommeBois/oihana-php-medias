<?php

namespace oihana\medias ;

/**
 * What the way in reads of a file before it stores it ({@see MediaRecorder::check()}) : its type, its size, its hash, and
 * its dimensions when it is an image. For an image the catalogue keeps in another type ({@see Catalogue::conversion()}), it is
 * the file kept that is told, and `from` gives the type received.
 *
 * ```php
 * $entry = $recorder->check( 'posters' , '/tmp/upload-7f3a' ) ;
 *
 * $entry->mimeType   ; // 'image/png'
 * $entry->dimensions ; // [ 1280 , 720 ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias
 */
final readonly class MediaEntry
{
    /**
     * Creates what is read of a file.
     *
     * @param string                     $mimeType   The type read in its content, or the one it is kept in.
     * @param int                        $size       Its size, in bytes.
     * @param string                     $sha256     Its hash.
     * @param array{0: int, 1: int}|null $dimensions The width and the height of an image ; null for another file, or a SVG
     *                                               that tells none.
     * @param object|null                $existing   The record that already holds the file, when the rule `reuse` of its
     *                                               catalogue returns it : no other one is written.
     * @param string|null                $from       The type received, when the file is kept in another ; null else.
     */
    public function __construct
    (
        public string  $mimeType ,
        public int     $size ,
        public string  $sha256 ,
        public ?array  $dimensions = null ,
        public ?object $existing   = null ,
        public ?string $from       = null
    )
    {
    }
}
