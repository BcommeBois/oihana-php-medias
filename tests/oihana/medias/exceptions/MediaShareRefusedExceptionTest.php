<?php

namespace tests\oihana\medias\exceptions ;

use RuntimeException ;

use oihana\medias\enums\MediaShareRefusal ;
use oihana\medias\exceptions\MediaShareRefusedException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaShareRefusedException} : a share that is not made or not changed.
 *
 * @package tests\oihana\medias\exceptions
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareRefusedException::class )]
final class MediaShareRefusedExceptionTest extends TestCase
{
    public function testItNamesTheShareAlreadyThere() :void
    {
        $previous  = new RuntimeException( 'The cause.' ) ;
        $exception = new MediaShareRefusedException( MediaShareRefusal::ALREADY_SHARED , 'The folder is shared with this user.' , '9001' , $previous ) ;

        $this->assertSame( [ MediaShareRefusal::ALREADY_SHARED , '9001' ] , [ $exception->reason , $exception->share ] ) ;
        $this->assertSame( 'The folder is shared with this user.' , $exception->getMessage() ) ;
        $this->assertSame( $previous , $exception->getPrevious() ) ;
    }

    public function testAnyOtherRefusalNamesNoShare() :void
    {
        $this->assertNull( new MediaShareRefusedException( MediaShareRefusal::SELF , 'Nobody shares with themselves.' )->share ) ;
    }
}
