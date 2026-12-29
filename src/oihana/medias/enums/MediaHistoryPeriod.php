<?php

namespace oihana\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The periods the measures of the journal of the media library are read by : the `by` of the routes `…/history`.
 *
 * | Period  | It starts               | Its `date`                  |
 * |---------|-------------------------|-----------------------------|
 * | `day`   | every day, at midnight  | `2030-03-14`                |
 * | `week`  | every Monday (ISO 8601) | its Monday, `2030-03-11`    |
 * | `month` | the first of the month  | its first day, `2030-03-01` |
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\enums
 */
class MediaHistoryPeriod
{
    use ConstantsTrait ;

    /**
     * One day after the other.
     */
    public const string DAY = 'day' ;

    /**
     * One calendar month after the other.
     */
    public const string MONTH = 'month' ;

    /**
     * One week after the other, from Monday to Sunday.
     */
    public const string WEEK = 'week' ;
}
