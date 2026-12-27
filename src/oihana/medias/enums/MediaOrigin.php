<?php

namespace oihana\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Who set a link between a media and a resource : a person, through the routes, or a source — a connector names
 * itself, and changes only the links it set.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\enums
 */
class MediaOrigin
{
    use ConstantsTrait ;

    /**
     * A person, through the routes of the resource.
     */
    public const string MANUAL = 'manual' ;
}
