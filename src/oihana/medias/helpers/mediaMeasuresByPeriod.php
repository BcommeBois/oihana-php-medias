<?php

namespace oihana\medias\helpers ;

use DateMalformedStringException ;
use DateTimeImmutable ;
use DateTimeZone ;
use InvalidArgumentException ;

use oihana\core\date\Timezone ;
use oihana\enums\Char ;
use oihana\medias\enums\MediaHistoryPeriod ;
use oihana\medias\enums\MediaRoomField ;
use oihana\medias\MediaHistory ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

/**
 * Reads the measures of a catalogue or of a storage by period : one line for each day, week or month that has a measure.
 *
 * - What a measure weighs or counts is that of the **last** measure of the period : a weight does not add up from one day
 *   to the next ;
 * - the media added (`addedCount`) **add up** : each measure tells those entered since the one before. It is missing when
 *   no measure of the period knows it ;
 * - a period without a measure has no line : it is not worth zero.
 *
 * ```php
 * mediaMeasuresByPeriod( $history->measures( MediaRoomSubject::CATALOGUE , 'posters' ) , MediaHistoryPeriod::MONTH , 'Europe/Paris' ) ;
 * // [
 * //     [ 'date' => '2030-02-01' , 'usedBytes' => 2147483648 , 'mediaCount' => 610 , 'addedCount' => 22  ] ,
 * //     [ 'date' => '2030-03-01' , 'usedBytes' => 6227702579 , 'mediaCount' => 748 , 'addedCount' => 140 ] ,
 * // ]
 * ```
 *
 * @param array<object> $measures The lines of the journal, the oldest first ({@see MediaHistory::measures()}).
 *                                A line whose time cannot be read is left out.
 * @param string        $period   The period : a value of {@see MediaHistoryPeriod}.
 * @param string        $timezone The timezone the days are cut in, at midnight.
 *
 * @return list<array<string, mixed>> The periods, the oldest first : the first day of each (`date`), then the fields of
 *                                    {@see MediaRoomField}.
 *
 * @throws DateMalformedStringException
 * @throws InvalidArgumentException When the period is unknown.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaMeasuresByPeriod( array $measures , string $period = MediaHistoryPeriod::DAY , string $timezone = Timezone::UTC ) :array
{
    $first = match ( $period )
    {
        MediaHistoryPeriod::DAY   => 'today' ,
        MediaHistoryPeriod::WEEK  => 'monday this week' ,
        MediaHistoryPeriod::MONTH => 'first day of this month' ,
        default                   => throw new InvalidArgumentException( sprintf
        (
            'The period "%s" is unknown : %s.' ,
            $period ,
            implode( Char::COMMA . Char::SPACE , [ MediaHistoryPeriod::DAY , MediaHistoryPeriod::WEEK , MediaHistoryPeriod::MONTH ] )
        )) ,
    } ;

    $zone    = new DateTimeZone( $timezone ) ;
    $periods = [] ;

    foreach ( $measures as $measure )
    {
        $time = MediaHistory::timeOf( $measure ) ;

        if ( $time === null )
        {
            continue ;
        }

        $date  = new DateTimeImmutable( '@' . $time )->setTimezone( $zone )->modify( $first )->format( Iso8601Format::DATE ) ;
        $room  = array_filter( (array) ( get_object_vars( $measure )[ Schema::RESULT ] ?? [] ) , is_string( ... ) , ARRAY_FILTER_USE_KEY ) ;
        $added = [ $periods[ $date ][ MediaRoomField::ADDED_COUNT ] ?? null , $room[ MediaRoomField::ADDED_COUNT ] ?? null ] ;
        $added = array_filter( $added , is_int( ... ) ) ;

        unset( $room[ MediaRoomField::ADDED_COUNT ] ) ;

        $periods[ $date ] = [ MediaRoomField::DATE => $date , ...$room ] ;

        if ( $added !== [] )
        {
            $periods[ $date ][ MediaRoomField::ADDED_COUNT ] = array_sum( $added ) ;
        }
    }

    return array_values( $periods ) ;
}
