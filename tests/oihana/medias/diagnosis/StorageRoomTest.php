<?php

namespace tests\oihana\medias\diagnosis ;

use oihana\medias\diagnosis\StorageRoom ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see StorageRoom} : the room of a storage.
 *
 * @package tests\oihana\medias\diagnosis
 * @author  Marc Alcaraz
 */
#[CoversClass( StorageRoom::class )]
final class StorageRoomTest extends TestCase
{
    public function testItTellsTheRoomOfItsMediumAndWhatItKeeps() :void
    {
        $room = new StorageRoom( 1024 , 4096 , 3 , 2048 ) ;

        $this->assertSame( [ 1024 , 4096 ] , [ $room->free , $room->total ] , 'the medium' ) ;
        $this->assertSame( [ 3    , 2048 ] , [ $room->files , $room->bytes ] , 'the files' ) ;
    }

    public function testAStorageThatMeasuresNothingTellsNothing() :void
    {
        $room = new StorageRoom() ;

        $this->assertSame( [ null , null , null , null ] , [ $room->free , $room->total , $room->files , $room->bytes ] , 'unknown is not zero' ) ;
    }
}
