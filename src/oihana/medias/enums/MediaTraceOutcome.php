<?php

namespace oihana\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * How far a long change went, in its trace ({@see \oihana\medias\commands\traits\MediaTraceTrait::openTrace()}).
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\enums
 */
class MediaTraceOutcome
{
    use ConstantsTrait ;

    /**
     * It stopped before its end : the trace tells why, when it is known.
     */
    public const string FAILURE = 'failure' ;

    /**
     * It started. The command no longer runs, and its trace still tells so : it was cut.
     */
    public const string STARTED = 'started' ;

    /**
     * It went to its end.
     */
    public const string SUCCESS = 'success' ;
}
