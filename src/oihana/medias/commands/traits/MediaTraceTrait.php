<?php

namespace oihana\medias\commands\traits ;

use Closure ;
use Throwable ;

use DI\Container ;

use oihana\arango\auth\traits\models\AuditLogsModelTrait ;
use oihana\arango\enums\Arango ;
use oihana\medias\enums\MediaTraceOutcome ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use xyz\oihana\schema\constants\Oihana ;

use function oihana\core\env\processUserName ;

/**
 * The trace of what a command of the media library changes, in the journal of the audit : the user of the system who runs
 * it, the command and its action, what changes, before and after.
 *
 * The command tells the start of its events in `EVENT_PREFIX` — `medias.catalogues.` — ; without the model of the audit,
 * nothing is written. A trace that cannot be written never stops the command : the change is done.
 *
 * A change that takes long — an import, a move of files, a destruction — opens its trace before it starts, and closes it at its
 * end ({@see self::openTrace()}, {@see self::traced()}) : one cut on the way leaves its trace too. The two tell how far it went,
 * in `outcome` ({@see MediaTraceOutcome}).
 *
 * With {@see self::PURGE_AFTER}, a trace carries the date it is removed, `purgeAt` : an index TTL on the collection of the audit
 * removes it that day. Without it, a trace is kept for ever.
 *
 * ```php
 * use MediaTraceTrait ;
 *
 * private const string EVENT_PREFIX = 'medias.catalogues.' ;
 *
 * $this->trace( 'archive' , AuditActionType::UPDATE , 'posters' , $before , $after ) ; // medias.catalogues.archive
 *
 * $count = $this->traced( 'trash' , AuditActionType::UPDATE , 'posters' , $before , $work , $result ) ;
 * ```
 *
 * @package oihana\medias\commands\traits
 * @author  Marc Alcaraz
 */
trait MediaTraceTrait
{
    use AuditLogsModelTrait ;

    /**
     * The option of the days a trace is kept ; `0`, the default, keeps it for ever.
     */
    public const string PURGE_AFTER = 'purgeAfter' ;

    /**
     * The field of the user of the system who runs the command.
     */
    private const string AUDIT_ACTOR = 'actor' ;

    /**
     * The field of what stopped a change.
     */
    private const string AUDIT_ERROR_MESSAGE = 'errorMessage' ;

    /**
     * The field of the event.
     */
    private const string AUDIT_EVENT = 'event' ;

    /**
     * The method of a change made by a command, where a route has its verb.
     */
    private const string AUDIT_METHOD = 'CLI' ;

    /**
     * The field of the date a trace is removed.
     */
    private const string AUDIT_PURGE_AT = 'purgeAt' ;

    /**
     * What changes is of the media library, as for its routes : the first segment of their path.
     */
    private const string AUDIT_RESOURCE = 'medias' ;

    /**
     * The seconds of a day.
     */
    private const int DAY_SECONDS = 86400 ;

    /**
     * How many days a trace is kept ; `0` for ever.
     */
    protected int $purgeAfter = 0 ;

    /**
     * Sets where the traces are written, and how long they are kept.
     *
     * @param array<string, mixed> $init      The options of the command : {@see self::AUDIT_LOGS_MODEL}, the model of the audit, and
     *                                        {@see self::PURGE_AFTER}, a number of days.
     * @param Container            $container The DI container.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeMediaTraces( array $init , Container $container ) :static
    {
        $purgeAfter = $init[ self::PURGE_AFTER ] ?? null ;

        $this->purgeAfter = is_int( $purgeAfter ) ? $purgeAfter : 0 ;

        return $this->initializeAuditLogsModel( $init , $container ) ;
    }

    /**
     * Opens the trace of a change that takes long, before it starts : it tells {@see MediaTraceOutcome::STARTED}.
     *
     * What is returned closes it, with its outcome, what the change left, and what stopped it. The journal that could not be
     * written at the start is given the whole trace at the end.
     *
     * @param string      $action The action of the command, the end of the event.
     * @param string      $type   What the change does, one of {@see \xyz\oihana\schema\enumerations\AuditActionType}.
     * @param string      $key    The key of what changes.
     * @param object|null $before What it was ; null when it is new.
     * @param object|null $after  What is known of it already ; null when nothing is.
     *
     * @return Closure( string , object|null=, string|null= ) :void
     */
    private function openTrace( string $action , string $type , string $key , ?object $before , ?object $after = null ) :Closure
    {
        $trace = $this->traceOf( $action , $type , $key , $before , $after ) ;
        $open  = $this->writeTrace( [ ...$trace , Oihana::OUTCOME => MediaTraceOutcome::STARTED ] ) ;

        return function( string $outcome , ?object $result = null , ?string $error = null ) use ( $trace , $open ) :void
        {
            $end =
            [
                Oihana::OUTCOME => $outcome ,
                ...( $result === null ? [] : [ Schema::RESULT            => $result ] ) ,
                ...( $error  === null ? [] : [ self::AUDIT_ERROR_MESSAGE => $error  ] ) ,
            ] ;

            if ( $open === null )
            {
                $this->writeTrace( [ ...$trace , ...$end ] ) ;
                return ;
            }

            try
            {
                $this->auditLogsModel?->update( [ Arango::VALUE => $open , Arango::DOC => $end ] ) ;
            }
            catch ( Throwable )
            {
                // The trace stays open : it tells that the change started.
            }
        } ;
    }

    /**
     * Writes the trace of a change.
     *
     * @param string      $action The action of the command, the end of the event.
     * @param string      $type   What the change does, one of {@see \xyz\oihana\schema\enumerations\AuditActionType}.
     * @param string      $key    The key of what changes.
     * @param object|null $before What it was ; null when it is new.
     * @param object|null $after  What it is ; null when it is gone.
     *
     * @return void
     */
    private function trace( string $action , string $type , string $key , ?object $before , ?object $after ) :void
    {
        $this->writeTrace( $this->traceOf( $action , $type , $key , $before , $after ) ) ;
    }

    /**
     * Does a change that takes long, its trace opened before and closed after.
     *
     * What the change throws goes on : the trace only keeps its message.
     *
     * @template T
     *
     * @param string                     $action The action of the command, the end of the event.
     * @param string                     $type   What the change does, one of {@see \xyz\oihana\schema\enumerations\AuditActionType}.
     * @param string                     $key    The key of what changes.
     * @param object|null                $before What it was.
     * @param Closure():T                $work   Does the change.
     * @param Closure( T ):?object       $after  Tells what the change left.
     * @param (Closure( T ):bool)|null   $whole  Tells whether it went to its end ; null when it did as soon as it returned
     *                                           something.
     *
     * @return T What the change returned.
     *
     * @throws Throwable What the change throws.
     */
    private function traced( string $action , string $type , string $key , ?object $before , Closure $work , Closure $after , ?Closure $whole = null ) :mixed
    {
        $close = $this->openTrace( $action , $type , $key , $before ) ;

        try
        {
            $done   = $work() ;
            $result = $after( $done ) ;
            $ended  = $whole === null ? $done !== null : $whole( $done ) ;
        }
        catch ( Throwable $exception )
        {
            $close( MediaTraceOutcome::FAILURE , null , $exception->getMessage() ) ;

            throw $exception ;
        }

        $close( $ended ? MediaTraceOutcome::SUCCESS : MediaTraceOutcome::FAILURE , $result ) ;

        return $done ;
    }

    /**
     * Returns the trace of a change, before it is written.
     *
     * @return array<string, mixed>
     */
    private function traceOf( string $action , string $type , string $key , ?object $before , ?object $after ) :array
    {
        return
        [
            Schema::ADDITIONAL_TYPE => $type ,
            self::AUDIT_EVENT       => self::EVENT_PREFIX . $action ,
            self::AUDIT_ACTOR       => [ Schema::NAME => processUserName() ] ,
            Oihana::METHOD          => self::AUDIT_METHOD ,
            Oihana::PATH            => trim( $this->getName() . ' ' . $action ) ,
            Oihana::RESOURCE        => self::AUDIT_RESOURCE ,
            Oihana::RESOURCE_ID     => $key ,
            Schema::OBJECT          => $before ,
            Schema::RESULT          => $after ,
        ] ;
    }

    /**
     * Writes a trace in the journal.
     *
     * @param array<string, mixed> $trace
     *
     * @return string|null Its key ; null without a journal, or when it cannot be written.
     */
    private function writeTrace( array $trace ) :?string
    {
        if ( $this->purgeAfter > 0 )
        {
            $trace[ self::AUDIT_PURGE_AT ] = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + $this->purgeAfter * self::DAY_SECONDS ) ;
        }

        try
        {
            $written = $this->auditLogsModel?->insert( [ Arango::DOC => $trace ] ) ;
        }
        catch ( Throwable )
        {
            return null ; // The trace failed : the change is done all the same.
        }

        $key = $written->{ Schema::_KEY } ?? null ;

        return is_string( $key ) ? $key : null ;
    }
}
