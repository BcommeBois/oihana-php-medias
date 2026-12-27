<?php

namespace tests\oihana\medias\exceptions ;

use RuntimeException ;

use oihana\medias\enums\MediaStorageRefusal ;
use oihana\medias\exceptions\MediaStorageRefusedException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaStorageRefusedException} : a change of a storage refused.
 *
 * @package tests\oihana\medias\exceptions
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaStorageRefusedException::class )]
final class MediaStorageRefusedExceptionTest extends TestCase
{
    public function testItTellsTheStorageTheReasonAndTheCause() :void
    {
        $previous  = new RuntimeException( 'The cause.' ) ;
        $exception = new MediaStorageRefusedException( MediaStorageRefusal::IN_USE , 'disk' , 'The storage is used.' , $previous ) ;

        $this->assertSame( [ MediaStorageRefusal::IN_USE , 'disk' ] , [ $exception->reason , $exception->storage ] ) ;
        $this->assertSame( 'The storage is used.' , $exception->getMessage() ) ;
        $this->assertSame( $previous , $exception->getPrevious() ) ;
    }
}
