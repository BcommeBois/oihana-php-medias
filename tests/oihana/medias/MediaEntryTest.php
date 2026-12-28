<?php

namespace tests\oihana\medias ;

use oihana\medias\MediaEntry ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaEntry} : what the way in reads of a file.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaEntry::class )]
final class MediaEntryTest extends TestCase
{
    public function testAFileThatIsNoImageAndIsNotThereYetTellsNeitherDimensionsNorRecord() :void
    {
        $entry = new MediaEntry( 'application/pdf' , 2048 , hash( 'sha256' , 'datasheet' ) ) ;

        $this->assertSame( [ 'application/pdf' , 2048 , hash( 'sha256' , 'datasheet' ) ] , [ $entry->mimeType , $entry->size , $entry->sha256 ] ) ;
        $this->assertNull( $entry->dimensions ) ;
        $this->assertNull( $entry->existing ) ;
        $this->assertNull( $entry->from ) ;
    }

    public function testAnImageKeptInAnotherTypeTellsTheTypeReceived() :void
    {
        $this->assertSame( 'image/png' , new MediaEntry( 'image/webp' , 256 , hash( 'sha256' , 'logo' ) , [ 40 , 20 ] , from : 'image/png' )->from ) ;
    }

    public function testAnImageAlreadyThereTellsItsDimensionsAndTheRecordThatHoldsIt() :void
    {
        $record = (object) [ Schema::_KEY => '1048576' ] ;
        $entry  = new MediaEntry( 'image/png' , 512 , hash( 'sha256' , 'poster' ) , [ 1280 , 720 ] , $record ) ;

        $this->assertSame( [ 1280 , 720 ] , $entry->dimensions , 'the width, then the height' ) ;
        $this->assertSame( $record , $entry->existing ) ;
    }
}
