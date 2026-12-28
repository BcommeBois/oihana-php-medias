<?php

namespace oihana\medias\commands\traits ;

use Throwable ;

use DI\Container ;

use oihana\arango\auth\traits\models\AuditLogsModelTrait ;
use oihana\arango\enums\Arango ;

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
 * With {@see self::PURGE_AFTER}, a trace carries the date it is removed, `purgeAt` : an index TTL on the collection of the audit
 * removes it that day. Without it, a trace is kept for ever.
 *
 * ```php
 * use MediaTraceTrait ;
 *
 * private const string EVENT_PREFIX = 'medias.catalogues.' ;
 *
 * $this->trace( 'archive' , AuditActionType::UPDATE , 'posters' , $before , $after ) ; // medias.catalogues.archive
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
        if ( $this->auditLogsModel === null )
        {
            return ;
        }

        try
        {
            $trace =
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

            if ( $this->purgeAfter > 0 )
            {
                $trace[ self::AUDIT_PURGE_AT ] = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + $this->purgeAfter * self::DAY_SECONDS ) ;
            }

            $this->auditLogsModel->insert( [ Arango::DOC => $trace ] ) ;
        }
        catch ( Throwable )
        {
            // The trace failed : the change is done all the same.
        }
    }
}
