<?php

namespace tests\oihana\medias ;

use Closure ;

/**
 * A transaction in memory where someone else writes first : what the base does with two changes made at the same moment, the
 * second one waits, then reads what the first one wrote.
 *
 * It refuses a transaction in a transaction : in the base, the second one would wait for the first, without end.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
trait ChangesMeanwhile
{
    /**
     * The count of the transactions run.
     */
    private int $transactions = 0 ;

    /**
     * Returns a transaction ; the change of someone else is made as the first one starts, before its work.
     *
     * @param Closure():mixed|null $change The change of someone else ; null when there is none.
     *
     * @return Closure(Closure():mixed):mixed
     */
    private function meanwhile( ?Closure $change = null ) :Closure
    {
        $running = false ;

        return function( Closure $work ) use ( &$change , &$running ) :mixed
        {
            self::assertFalse( $running , 'never a transaction in a transaction' ) ;

            $other   = $change ;
            $change  = null ;
            $running = true ;

            $this->transactions++ ;

            try
            {
                $other?->__invoke() ;

                return $work() ;
            }
            finally
            {
                $running = false ;
            }
        } ;
    }
}
