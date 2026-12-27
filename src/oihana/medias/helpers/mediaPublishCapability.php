<?php

namespace oihana\medias\helpers ;

use oihana\enums\Char ;
use oihana\medias\enums\MediaCapability ;

/**
 * Returns the capability that publishes the media of a catalogue.
 *
 * The capability is checked as `PARAM:<capability>` on the object of the media controller, beside the permission of
 * the route : a caller may manage a catalogue without being able to publish its media. A seed grants the catalogue
 * `posters` with :
 *
 * ```toml
 * [[permissions]]
 * subject = "medias:publish.posters"
 * object  = "/medias"
 * action  = "PARAM:publish.posters"
 * ```
 *
 * ```php
 * echo mediaPublishCapability( 'posters' ) ; // publish.posters
 * ```
 *
 * @param string $key The key of the catalogue.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaPublishCapability( string $key ) :string
{
    return MediaCapability::PUBLISH . Char::DOT . $key ;
}
