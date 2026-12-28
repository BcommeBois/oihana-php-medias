<?php

namespace tests\oihana\medias\commands ;

use DateTimeImmutable ;
use DateTimeZone ;

/**
 * Checks the date the traces of a command are removed.
 *
 * @package tests\oihana\medias\commands
 * @author  Marc Alcaraz
 */
trait TraceAssertionTrait
{
    /**
     * The traces of a command that keeps them ten days : each ends in ten days, in UTC.
     *
     * @param array<mixed> $traces What the audit was given, in the order of the command.
     * @param int          $since  When the command was run, in seconds.
     */
    private function assertTracesEndInTenDays( array $traces , int $since ) :void
    {
        $this->assertNotSame( [] , $traces ) ;

        foreach ( $traces as $trace )
        {
            $end = is_array( $trace ) ? ( $trace[ 'purgeAt' ] ?? null ) : null ;

            $this->assertIsString( $end ) ;

            $date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z' , $end , new DateTimeZone( 'UTC' ) ) ;

            $this->assertInstanceOf( DateTimeImmutable::class , $date , $end ) ;
            $this->assertGreaterThanOrEqual( $since + 864000 , $date->getTimestamp() ) ;
            $this->assertLessThanOrEqual( time() + 864000 , $date->getTimestamp() ) ;
        }
    }
}
