<?php

namespace tests\oihana\medias ;

use InvalidArgumentException ;

use oihana\arango\enums\Arango ;
use oihana\medias\enums\MediaHistoryType ;
use oihana\medias\enums\MediaRoomCase ;
use oihana\medias\enums\MediaRoomField ;
use oihana\medias\enums\MediaRoomSubject ;
use oihana\medias\MediaHistory ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

#[CoversClass( MediaHistory::class )]
final class MediaHistoryTest extends TestCase
{
    private const int NOW = 1_797_580_800 ; // 2026-12-18T08:00:00Z

    private MediaHistoryModel $model ;

    protected function setUp() :void
    {
        $this->model = new MediaHistoryModel() ;
    }

    private function history( int $keepDays = MediaHistory::KEEP_DAYS , int $now = self::NOW ) :MediaHistory
    {
        return new MediaHistory( $this->model , $keepDays , fn() => $now ) ;
    }

    public function testAMeasureIsACheckActionWithItsRoomAndItsRetention() :void
    {
        $this->history( keepDays : 2 )->writeMeasure( MediaRoomSubject::STORAGE , 'disk' , [ MediaRoomField::FREE_BYTES => 1000 ] ) ;

        $this->assertSame
        (
            [
                Schema::AT_TYPE         => 'CheckAction' ,
                Schema::ADDITIONAL_TYPE => MediaHistoryType::ROOM ,
                Schema::OBJECT          => [ Schema::AT_TYPE => MediaRoomSubject::STORAGE , Schema::ID => 'disk' ] ,
                Schema::RESULT          => [ MediaRoomField::FREE_BYTES => 1000 ] ,
                Schema::START_TIME      => '2026-12-18T08:00:00Z' ,
                MediaHistory::PURGE_AT  => '2026-12-20T08:00:00Z' ,
            ] ,
            $this->model->lines[ 0 ]
        ) ;
    }

    public function testAMeasureCarriesTheTimeItWasTakenAt() :void
    {
        $this->history( keepDays : 2 )->writeMeasure( MediaRoomSubject::CATALOGUE , 'library' , [ MediaRoomField::USED_BYTES => 90 ] , self::NOW - 3600 ) ;

        $line = $this->model->lines[ 0 ] ;

        $this->assertSame( '2026-12-18T07:00:00Z' , $line[ Schema::START_TIME ] ) ;
        $this->assertSame( '2026-12-20T07:00:00Z' , $line[ MediaHistory::PURGE_AT ] , 'kept from that time' ) ;
    }

    public function testAnAlertKeepsItsCase() :void
    {
        $this->history()->writeAlert( MediaRoomSubject::CATALOGUE , 'library' , MediaRoomCase::REFUSED , [ MediaRoomField::USED_BYTES => 90 ] ) ;

        $line = $this->model->lines[ 0 ] ;

        $this->assertSame( MediaHistoryType::ROOM_ALERT , $line[ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( [ MediaRoomField::CASE => MediaRoomCase::REFUSED , MediaRoomField::USED_BYTES => 90 ] , $line[ Schema::RESULT ] ) ;
    }

    public function testTheLastLineIsReadByItsKindItsSubjectAndItsKey() :void
    {
        $this->history( now : self::NOW       )->writeMeasure( MediaRoomSubject::STORAGE        , 'disk' , [ MediaRoomField::FREE_BYTES => 1 ] ) ;
        $this->history( now : self::NOW + 60  )->writeMeasure( MediaRoomSubject::STORAGE        , 'disk' , [ MediaRoomField::FREE_BYTES => 2 ] ) ;
        $this->history( now : self::NOW + 120 )->writeMeasure( MediaRoomSubject::STORAGE_COPIES , 'disk' , [ MediaRoomField::FREE_BYTES => 3 ] ) ;
        $this->history( now : self::NOW + 180 )->writeAlert  ( MediaRoomSubject::STORAGE        , 'disk' , MediaRoomCase::ALERT ) ;

        $history = $this->history() ;

        $this->assertSame( 2 , $history->lastMeasure( MediaRoomSubject::STORAGE , 'disk' )?->{ Schema::RESULT }->{ MediaRoomField::FREE_BYTES } ) ;
        $this->assertSame( MediaRoomCase::ALERT , $history->lastAlert( MediaRoomSubject::STORAGE , 'disk' )?->{ Schema::RESULT }->{ MediaRoomField::CASE } ) ;
        $this->assertNull( $history->lastAlert( MediaRoomSubject::CATALOGUE , 'disk' ) ) ;

        $call = $this->model->calls[ 0 ] ;

        $this->assertSame( '-' . Schema::START_TIME , $call[ Arango::SORT ] ) ;
        $this->assertSame( 1 , $call[ Arango::LIMIT ] ) ;
    }

    public function testTheLastLineIsAskedInAqlTheBaseCanRead() :void
    {
        $this->history()->lastAlert( MediaRoomSubject::STORAGE , 'disk' ) ;

        $call = $this->model->calls[ 0 ] ;

        $this->assertSame
        (
            [
                'doc.object.id == @' . MediaHistory::BIND_KEY ,
                'doc.additionalType == @' . MediaHistory::BIND_KIND ,
                'doc.object.`@type` == @' . MediaHistory::BIND_SUBJECT ,
            ] ,
            $call[ Arango::CONDITIONS ] ,
            'a bare @type is a bind parameter AQL refuses'
        ) ;
        $this->assertSame
        (
            [ MediaHistory::BIND_KEY , MediaHistory::BIND_KIND , MediaHistory::BIND_SUBJECT ] ,
            array_keys( $call[ Arango::BINDS ] )
        ) ;
    }

    public function testTheMeasuresOfACatalogueAreReadFromTheOldest() :void
    {
        foreach ( [ 2 , 0 , 1 ] as $day )
        {
            $this->history()->writeMeasure( MediaRoomSubject::CATALOGUE , 'posters' , [ MediaRoomField::USED_BYTES => $day ] , self::NOW + $day * 86400 ) ;
        }

        $this->history()->writeMeasure( MediaRoomSubject::CATALOGUE , 'notes'   , [ MediaRoomField::USED_BYTES => 70 ] ) ;
        $this->history()->writeMeasure( MediaRoomSubject::STORAGE   , 'posters' , [ MediaRoomField::USED_BYTES => 80 ] ) ;
        $this->history()->writeAlert  ( MediaRoomSubject::CATALOGUE , 'posters' , MediaRoomCase::ALERT , [ MediaRoomField::USED_BYTES => 90 ] ) ;

        $read = fn( ?int $since = null , ?int $until = null ) :array => array_map
        (
            static fn( object $line ) :mixed => $line->{ Schema::RESULT }->{ MediaRoomField::USED_BYTES } ,
            $this->history()->measures( MediaRoomSubject::CATALOGUE , 'posters' , $since , $until )
        ) ;

        $this->assertSame( [ 0 , 1 , 2 ] , $read() ) ;
        $this->assertSame( [ 1 , 2 ]     , $read( self::NOW + 86400 ) , 'the first moment is read' ) ;
        $this->assertSame( [ 0 ]         , $read( until : self::NOW + 86400 ) , 'the last one is not' ) ;
        $this->assertSame( [ 1 ]         , $read( self::NOW + 1 , self::NOW + 2 * 86400 ) ) ;
    }

    public function testTheMeasuresAreAskedInAqlTheBaseCanRead() :void
    {
        $this->history()->measures( MediaRoomSubject::CATALOGUE , 'posters' , self::NOW , self::NOW + 60 ) ;

        $call = $this->model->calls[ 0 ] ;

        $this->assertSame
        (
            [
                'doc.object.id == @' . MediaHistory::BIND_KEY ,
                'doc.additionalType == @' . MediaHistory::BIND_KIND ,
                'doc.object.`@type` == @' . MediaHistory::BIND_SUBJECT ,
                'doc.startTime >= @' . MediaHistory::BIND_SINCE ,
                'doc.startTime < @' . MediaHistory::BIND_UNTIL ,
            ] ,
            $call[ Arango::CONDITIONS ]
        ) ;
        $this->assertSame( '2026-12-18T08:00:00Z' , $call[ Arango::BINDS ][ MediaHistory::BIND_SINCE ] , 'written as the time of a line' ) ;
        $this->assertSame( '2026-12-18T08:01:00Z' , $call[ Arango::BINDS ][ MediaHistory::BIND_UNTIL ] ) ;
        $this->assertSame( Schema::START_TIME , $call[ Arango::SORT ] ) ;
        $this->assertArrayNotHasKey( Arango::LIMIT , $call ) ;

        $this->history()->measures( MediaRoomSubject::CATALOGUE , 'posters' ) ;

        $this->assertCount( 3 , $this->model->calls[ 1 ][ Arango::CONDITIONS ] ) ;
        $this->assertCount( 3 , $this->model->calls[ 1 ][ Arango::BINDS ] , 'the base refuses a bind variable the query does not use' ) ;
    }

    public function testTheTimeOfALine() :void
    {
        $this->assertSame( self::NOW , MediaHistory::timeOf( (object) [ Schema::START_TIME => '2026-12-18T08:00:00Z' ] ) ) ;
        $this->assertNull( MediaHistory::timeOf( null ) ) ;
        $this->assertNull( MediaHistory::timeOf( (object) [ Schema::START_TIME => 42 ] ) ) ;
    }

    public function testALineKeptLessThanADayIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaHistory( $this->model , 0 ) ;
    }
}
