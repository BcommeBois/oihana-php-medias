<?php

namespace oihana\medias\helpers ;

use oihana\medias\Catalogues ;
use oihana\medias\enums\MediaProp ;

use function oihana\core\objects\setObjectValue ;

/**
 * Tells in the media served what their publication gives now, in `publication` ({@see mediaPublication()}).
 *
 * ```php
 * mediaPublications( $catalogues , $media ) ; // $media->publication : 'public', 'paused' or 'none'
 * ```
 *
 * @param Catalogues $catalogues The register of the catalogues.
 * @param mixed      $result     A record, a list of records, or anything else ; a record without `catalogue` is left as
 *                               it is.
 *
 * @return void
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaPublications( Catalogues $catalogues , mixed $result ) :void
{
    foreach ( is_array( $result ) ? $result : [ $result ] as $media )
    {
        $key = is_object( $media ) ? ( $media->{ MediaProp::CATALOGUE } ?? null ) : null ;

        if ( is_object( $media ) && is_string( $key ) )
        {
            setObjectValue( $media , MediaProp::PUBLICATION , mediaPublication( $catalogues->get( $key ) , $media ) ) ;
        }
    }
}
