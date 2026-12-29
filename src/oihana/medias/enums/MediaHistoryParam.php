<?php

namespace oihana\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the query of the routes `…/history` takes. A parameter that cannot be read answers `422`, its name under `reason`.
 *
 * ```
 * ?by=month&since=2030-01-01&until=2030-04-01
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\enums
 */
class MediaHistoryParam
{
    use ConstantsTrait ;

    /**
     * The period the measures are read by : a value of {@see MediaHistoryPeriod}, `day` when it is missing.
     */
    public const string BY = 'by' ;

    /**
     * The first day read, as `2030-01-01`.
     */
    public const string SINCE = 'since' ;

    /**
     * The day the reading stops at, as `2030-04-01` : it is not read.
     */
    public const string UNTIL = 'until' ;
}
