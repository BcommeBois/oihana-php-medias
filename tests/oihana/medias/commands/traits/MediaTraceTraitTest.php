<?php

namespace tests\oihana\medias\commands\traits ;

use Closure ;
use RuntimeException ;

use oihana\arango\models\Documents ;
use oihana\medias\commands\traits\MediaTraceTrait ;
use oihana\medias\enums\MediaTraceOutcome ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\medias\commands\TraceAssertionTrait ;
use tests\oihana\medias\commands\TraceJournalTrait ;
use tests\oihana\medias\controllers\ControllerContainer ;

use xyz\oihana\schema\enumerations\AuditActionType ;

/**
 * Tests of {@see MediaTraceTrait::traced()} : one row for a long change, opened before it, closed after, whatever happens.
 *
 * @package tests\oihana\medias\commands\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaTraceTrait::class )]
final class MediaTraceTraitTest extends TestCase
{
    use TraceAssertionTrait ,
        TraceJournalTrait   ;

    /**
     * The rows of the journal.
     *
     * @var list<array<string, mixed>>
     */
    private array $traces = [] ;

    /**
     * Does a change with its trace.
     *
     * @param Documents|null  $journal The journal ; null for none.
     * @param Closure():mixed $work    Does the change.
     */
    private function change( ?Documents $journal , Closure $work , ?Closure $whole = null , int $purgeAfter = 0 ) :mixed
    {
        $command = new class
        {
            use MediaTraceTrait ;

            private const string EVENT_PREFIX = 'shops.' ;

            public function change( ?Documents $journal , Closure $work , ?Closure $whole , int $purgeAfter ) :mixed
            {
                $this->initializeMediaTraces( [ self::AUDIT_LOGS_MODEL => $journal , self::PURGE_AFTER => $purgeAfter ] , ControllerContainer::create() ) ;

                return $this->traced( 'close' , AuditActionType::UPDATE , '505' , (object) [ 'open' => true ] , $work , static fn( mixed $done ) :?object => $done === null ? null : (object) [ 'done' => $done ] , $whole ) ;
            }

            public function getName() :string
            {
                return 'command:shops' ;
            }
        } ;

        return $command->change( $journal , $work , $whole , $purgeAfter ) ;
    }

    /**
     * How each trace ends : its outcome, what the change left, what stopped it.
     *
     * @return list<array{mixed, mixed, mixed}>
     */
    private function ends() :array
    {
        return array_map( static fn( array $trace ) :array => [ $trace[ 'outcome' ] ?? null , $trace[ 'result' ]->done ?? null , $trace[ 'errorMessage' ] ?? null ] , $this->traces ) ;
    }

    public function testTheTraceIsOpenedBeforeAndClosedAfter() :void
    {
        $during = [] ;

        $done = $this->change( $this->journal( $this->traces ) , function() use ( &$during ) :int
        {
            $during = $this->ends() ;
            return 3 ;
        }) ;

        $this->assertSame( 3 , $done ) ;
        $this->assertSame( [ [ MediaTraceOutcome::STARTED , null , null ] ] , $during ) ;
        $this->assertSame( [ [ MediaTraceOutcome::SUCCESS , 3 , null ] ] , $this->ends() ) ;

        $trace = $this->traces[ 0 ] ;

        $this->assertSame( [ 'shops.close' , 'command:shops close' , 'CLI' , '505' ] , [ $trace[ 'event' ] , $trace[ 'path' ] , $trace[ 'method' ] , $trace[ 'resourceId' ] ] ) ;
        $this->assertTrue( $trace[ 'object' ]->open ?? null ) ;
        $this->assertArrayNotHasKey( 'purgeAt' , $trace ) ;
    }

    public function testAChangeThatStopsKeepsItsMessageAndGoesOn() :void
    {
        $error  = new RuntimeException( 'The base is gone.' ) ;
        $thrown = null ;

        try
        {
            $this->change( $this->journal( $this->traces ) , static fn() :never => throw $error ) ;
        }
        catch ( RuntimeException $thrown )
        {
        }

        $this->assertSame( $error , $thrown ) ;
        $this->assertSame( [ [ MediaTraceOutcome::FAILURE , null , 'The base is gone.' ] ] , $this->ends() ) ;
    }

    public function testAChangeThatDidNotGoToItsEndIsAFailure() :void
    {
        $this->change( $this->journal( $this->traces ) , static fn() :null => null ) ;
        $this->change( $this->journal( $this->traces ) , static fn() :int  => 2    , static fn( mixed $done ) :bool => $done === 5 ) ;

        $this->assertSame( [ [ MediaTraceOutcome::FAILURE , null , null ] , [ MediaTraceOutcome::FAILURE , 2 , null ] ] , $this->ends() , 'what it did is told all the same' ) ;
    }

    /**
     * The journal comes back while the change is done : it is given the whole trace, once.
     */
    public function testAJournalThatWasDownAtTheStartIsGivenTheWholeTrace() :void
    {
        $down    = true ;
        $journal = $this->createStub( Documents::class ) ;

        $journal->method( 'insert' )->willReturnCallback( function( array $init ) use ( &$down ) :object
        {
            if ( $down )
            {
                throw new RuntimeException( 'down' ) ;
            }

            $this->traces[] = $init[ 'doc' ] ;

            return (object) [ '_key' => '1' ] ;
        }) ;

        $since = time() ;
        $done  = $this->change( $journal , static function() use ( &$down ) :int
        {
            $down = false ;
            return 3 ;
        } , purgeAfter : 10 ) ;

        $this->assertSame( 3 , $done ) ;
        $this->assertSame( [ [ MediaTraceOutcome::SUCCESS , 3 , null ] ] , $this->ends() ) ;
        $this->assertSame( 'shops.close' , $this->traces[ 0 ][ 'event' ] ) ;
        $this->assertTracesEndInTenDays( $this->traces , $since ) ;
    }

    public function testAJournalThatGoesDownLeavesTheTraceOpen() :void
    {
        $journal = $this->createStub( Documents::class ) ;

        $journal->method( 'insert' )->willReturnCallback( function( array $init ) :object
        {
            $this->traces[] = $init[ 'doc' ] ;
            return (object) [ '_key' => '1' ] ;
        }) ;

        $journal->method( 'update' )->willThrowException( new RuntimeException( 'down' ) ) ;

        $this->assertSame( 3 , $this->change( $journal , static fn() :int => 3 ) , 'the change is done all the same' ) ;
        $this->assertSame( [ [ MediaTraceOutcome::STARTED , null , null ] ] , $this->ends() ) ;
    }

    public function testAChangeIsDoneWithoutAJournal() :void
    {
        $this->assertSame( 3 , $this->change( null , static fn() :int => 3 ) ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testATraceOpenedCarriesTheDateItIsRemoved() :void
    {
        $since = time() ;

        $this->change( $this->journal( $this->traces ) , static fn() :int => 3 , purgeAfter : 10 ) ;

        $this->assertTracesEndInTenDays( $this->traces , $since ) ;
    }
}
