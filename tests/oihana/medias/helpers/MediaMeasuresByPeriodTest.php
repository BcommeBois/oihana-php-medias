<?php

namespace tests\oihana\medias\helpers ;

use InvalidArgumentException ;

use oihana\medias\enums\MediaHistoryPeriod ;
use oihana\medias\enums\MediaRoomField ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaMeasuresByPeriod ;

/**
 * Tests of {@see mediaMeasuresByPeriod()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaMeasuresByPeriodTest extends TestCase
{
    /**
     * A line of the journal.
     *
     * @param mixed    $time  Its `startTime`.
     * @param int      $bytes What it weighs.
     * @param int|null $added The media added, when the measure knows it.
     */
    private static function measure( mixed $time , int $bytes , ?int $added = null ) :object
    {
        $room = [ MediaRoomField::USED_BYTES => $bytes ] ;

        if ( $added !== null )
        {
            $room = [ MediaRoomField::ADDED_COUNT => $added , ...$room ] ;
        }

        return (object) [ Schema::START_TIME => $time , Schema::RESULT => $room ] ;
    }

    public function testADayKeepsItsLastMeasureAndAddsUpTheMediaAdded() :void
    {
        $periods = mediaMeasuresByPeriod
        ([
            self::measure( '2030-03-10T02:30:00Z' , 100 , 4 ) ,
            self::measure( '2030-03-10T03:45:00Z' ,  90 , 1 ) ,
            self::measure( '2030-03-12T03:45:00Z' , 120 , 0 ) ,
        ]) ;

        $this->assertSame
        (
            [
                [ 'date' => '2030-03-10' , 'usedBytes' =>  90 , 'addedCount' => 5 ] ,
                [ 'date' => '2030-03-12' , 'usedBytes' => 120 , 'addedCount' => 0 ] ,
            ] ,
            $periods ,
            'the 11 has no measure : it has no line'
        ) ;
    }

    public function testAWeekStartsOnItsMondayAndAMonthOnItsFirstDay() :void
    {
        $measures =
        [
            self::measure( '2030-12-29T03:45:00Z' , 1 , 1 ) , // a Sunday
            self::measure( '2030-12-30T03:45:00Z' , 2 , 1 ) , // a Monday
            self::measure( '2031-01-05T03:45:00Z' , 3 , 1 ) , // the Sunday after
        ] ;

        $this->assertSame
        (
            [ [ 'date' => '2030-12-23' , 'usedBytes' => 1 , 'addedCount' => 1 ] , [ 'date' => '2030-12-30' , 'usedBytes' => 3 , 'addedCount' => 2 ] ] ,
            mediaMeasuresByPeriod( $measures , MediaHistoryPeriod::WEEK ) ,
            'a week goes over the new year'
        ) ;
        $this->assertSame
        (
            [ [ 'date' => '2030-12-01' , 'usedBytes' => 2 , 'addedCount' => 2 ] , [ 'date' => '2031-01-01' , 'usedBytes' => 3 , 'addedCount' => 1 ] ] ,
            mediaMeasuresByPeriod( $measures , MediaHistoryPeriod::MONTH )
        ) ;
    }

    public function testADayIsCutAtMidnightInTheTimezone() :void
    {
        $measures = [ self::measure( '2030-06-30T22:30:00Z' , 1 ) ] ;

        $this->assertSame( '2030-06-30' , mediaMeasuresByPeriod( $measures )[ 0 ][ 'date' ] ) ;
        $this->assertSame( '2030-07-01' , mediaMeasuresByPeriod( $measures , MediaHistoryPeriod::DAY   , 'Europe/Paris' )[ 0 ][ 'date' ] ) ;
        $this->assertSame( '2030-07-01' , mediaMeasuresByPeriod( $measures , MediaHistoryPeriod::WEEK  , 'Europe/Paris' )[ 0 ][ 'date' ] ) ;
        $this->assertSame( '2030-07-01' , mediaMeasuresByPeriod( $measures , MediaHistoryPeriod::MONTH , 'Europe/Paris' )[ 0 ][ 'date' ] ) ;
    }

    public function testTheMediaAddedAreMissingOnlyWhenNoMeasureKnowsThem() :void
    {
        $measures = [ self::measure( '2030-03-01T03:45:00Z' , 1 ) , self::measure( '2030-03-02T03:45:00Z' , 2 , 7 ) , self::measure( '2030-03-03T03:45:00Z' , 3 ) ] ;

        $this->assertSame( [ [ 'date' => '2030-03-01' , 'usedBytes' => 3 , 'addedCount' => 7 ] ] , mediaMeasuresByPeriod( $measures , MediaHistoryPeriod::MONTH ) ) ;
        $this->assertSame( [ 'date' => '2030-03-01' , 'usedBytes' => 1 ] , mediaMeasuresByPeriod( $measures )[ 0 ] , 'unknown is not zero' ) ;
    }

    public function testALineWhoseTimeCannotBeReadIsLeftOut() :void
    {
        $this->assertSame( [] , mediaMeasuresByPeriod( [ self::measure( null , 1 ) , self::measure( 'soon enough' , 2 ) , (object) [] ] ) ) ;
        $this->assertSame( [ [ 'date' => '2030-03-01' ] ] , mediaMeasuresByPeriod( [ (object) [ Schema::START_TIME => '2030-03-01T03:45:00Z' ] ] ) , 'a line that measured nothing' ) ;
    }

    public function testAnUnknownPeriodIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'The period "year" is unknown : day, week, month.' ) ;

        mediaMeasuresByPeriod( [] , 'year' ) ;
    }
}
