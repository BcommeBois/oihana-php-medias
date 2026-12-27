<?php

namespace tests\oihana\medias\diagnosis ;

use oihana\medias\diagnosis\OrphanFile ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see OrphanFile} : a file no record holds.
 *
 * @package tests\oihana\medias\diagnosis
 * @author  Marc Alcaraz
 */
#[CoversClass( OrphanFile::class )]
final class OrphanFileTest extends TestCase
{
    public function testItTellsWhereItIsItsWeightAndSinceWhen() :void
    {
        $orphan = new OrphanFile( 'disk' , hash( 'sha256' , 'poster' ) , 2048 , 1799740800 ) ;

        $this->assertSame( [ 'disk' , hash( 'sha256' , 'poster' ) , 2048 , 1799740800 ] , [ $orphan->storage , $orphan->key , $orphan->bytes , $orphan->modified ] ) ;
    }

    public function testAStorageThatCannotTellItsDateLeavesItUnknown() :void
    {
        $this->assertNull( new OrphanFile( 'disk' , hash( 'sha256' , 'poster' ) , 2048 )->modified ) ;
    }
}
