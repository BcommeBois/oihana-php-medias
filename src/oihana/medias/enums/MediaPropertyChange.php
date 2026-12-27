<?php

namespace oihana\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What an import does to a property of a type of resource ({@see \oihana\medias\MediaProperties::import()}).
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\enums
 */
class MediaPropertyChange
{
    use ConstantsTrait ;

    /**
     * The property was not there : it is made.
     */
    public const string CREATED = 'created' ;

    /**
     * The property is there, the same : nothing is written.
     */
    public const string UNCHANGED = 'unchanged' ;

    /**
     * The property is there, different : it is rewritten.
     */
    public const string UPDATED = 'updated' ;
}
