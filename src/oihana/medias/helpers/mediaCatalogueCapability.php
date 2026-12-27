<?php

namespace oihana\medias\helpers ;

use oihana\enums\Char ;
use oihana\medias\enums\MediaProp ;

/**
 * Returns the capability that reads the media of a catalogue.
 *
 * The capability is checked as `PARAM:<capability>` on the object of the media controller, so a seed grants the
 * catalogue `posters` with :
 *
 * ```toml
 * [[permissions]]
 * subject = "medias:catalogue.posters"
 * object  = "/medias"
 * action  = "PARAM:catalogue.posters"
 * ```
 *
 * ```php
 * echo mediaCatalogueCapability( 'posters' ) ; // catalogue.posters
 * ```
 *
 * @param string $key The key of the catalogue.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaCatalogueCapability( string $key ) :string
{
    return MediaProp::CATALOGUE . Char::DOT . $key ;
}
