<?php

namespace tests\oihana\medias\commands ;

use Closure ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use PHPUnit\Framework\MockObject\Stub ;

/**
 * The journal the traces of a command are written in : a trace opened, then closed, stays one row.
 *
 * @package tests\oihana\medias\commands
 * @author  Marc Alcaraz
 */
trait TraceJournalTrait
{
    /**
     * Returns a journal that keeps its rows in a list, in the order they are written.
     *
     * @param array<mixed> $traces The list, by reference.
     */
    private function journal( array &$traces ) :Documents&Stub
    {
        $journal = $this->createStub( Documents::class ) ;

        $journal->method( 'insert' )->willReturnCallback( static function( array $init ) use ( &$traces ) :object
        {
            $traces[] = $init[ Arango::DOC ] ?? null ;
            return (object) [ '_key' => (string) count( $traces ) ] ;
        }) ;

        $journal->method( 'update' )->willReturnCallback( static function( array $init ) use ( &$traces ) :object
        {
            $row = (int) $init[ Arango::VALUE ] - 1 ;

            $traces[ $row ] = [ ...(array) $traces[ $row ] , ...$init[ Arango::DOC ] ] ;

            return (object) $traces[ $row ] ;
        }) ;

        return $journal ;
    }

    /**
     * Returns a journal that tells what was there when a trace was opened.
     *
     * @param Closure():mixed $state Reads what is there.
     * @param list<mixed>     $seen  What was there each time, by reference.
     */
    private function witness( Closure $state , array &$seen ) :Documents&Stub
    {
        $journal = $this->createStub( Documents::class ) ;

        $journal->method( 'insert' )->willReturnCallback( static function() use ( $state , &$seen ) :object
        {
            $seen[] = $state() ;
            return (object) [ '_key' => '1' ] ;
        }) ;

        return $journal ;
    }
}
