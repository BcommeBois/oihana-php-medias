<?php

namespace oihana\medias\controllers\traits ;

use DateMalformedStringException ;
use DateTimeImmutable ;
use InvalidArgumentException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\controllers\enums\ControllerParam ;
use oihana\core\date\Timezone ;
use oihana\enums\Char ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\medias\enums\MediaHistoryParam ;
use oihana\medias\enums\MediaHistoryPeriod ;
use oihana\medias\enums\MediaRoomSubject ;
use oihana\medias\MediaHistory ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;
use function oihana\core\date\isDate ;
use function oihana\core\date\isValidTimezone ;
use function oihana\core\date\parseDateTime ;
use function oihana\medias\helpers\mediaMeasuresByPeriod ;

/**
 * The reading of the journal of the media library by the controllers of the catalogues and of the storages : the measures
 * of one of them, day after day, or by week or month — the routes `GET …/{id}/history`.
 *
 * ```
 * GET /medias/catalogues/posters/history?by=month&since=2030-01-01
 * ```
 *
 * A measure tells what a catalogue weighs and holds, or the room of a storage ; never who added a file.
 *
 * Without {@see self::JOURNAL}, the routes answer `404`.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\controllers\traits
 */
trait MediaHistoryTrait
{
    /**
     * The method that reads the measures, the one its route calls.
     */
    public const string HISTORY = 'history' ;

    /**
     * The option of the journal of the media library : a {@see MediaHistory} instance, or its service in the container.
     */
    public const string JOURNAL = 'journal' ;

    /**
     * The last segment of the route that reads the measures, the one its right names.
     */
    public const string ROUTE_HISTORY = 'history' ;

    /**
     * The journal the measures are read from ; null when the routes read none.
     *
     * @var MediaHistory|null
     */
    protected ?MediaHistory $journal = null ;

    /**
     * The timezone the days are cut in.
     *
     * @var string
     */
    protected string $timezone = Timezone::UTC ;

    /**
     * Reads the options of the journal : {@see self::JOURNAL}, and the timezone its days are cut in
     * ({@see ControllerParam::TIMEZONE}, the one of PHP when it is missing).
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws DependencyException
     * @throws InvalidArgumentException When the timezone is not one PHP knows.
     * @throws NotFoundException
     */
    protected function initializeMediaHistory( Container $container , array $init = [] ) :static
    {
        $journal  = resolveDependency( $init[ self::JOURNAL ] ?? null , $container ) ;
        $timezone = $init[ ControllerParam::TIMEZONE ] ?? date_default_timezone_get() ;

        if ( !is_string( $timezone ) || !isValidTimezone( $timezone ) )
        {
            throw new InvalidArgumentException( sprintf( 'The timezone "%s" is not one PHP knows.' , is_string( $timezone ) ? $timezone : get_debug_type( $timezone ) ) ) ;
        }

        $this->journal  = $journal instanceof MediaHistory ? $journal : null ;
        $this->timezone = $timezone ;

        return $this ;
    }

    /**
     * Whether the caller holds the right of the route that reads the measures, and there is a journal to read.
     *
     * @param Request|null $request The request.
     *
     * @return bool
     *
     * @throws CasbinException When the right cannot be checked.
     */
    protected function mayReadHistory( ?Request $request ) :bool
    {
        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        return $this->journal !== null && is_string( $userId ) && $userId !== Char::EMPTY
            && ( $this->capabilityEnforcer?->enforceObjectAction( $userId , $this->capabilityObject . Char::SLASH . Char::COLON . Arango::ID . Char::SLASH . self::ROUTE_HISTORY , HttpMethod::GET ) ?? false ) ;
    }

    /**
     * Answers the measures of a catalogue or of a storage, by period ({@see mediaMeasuresByPeriod()}).
     *
     * The query takes `by` ({@see MediaHistoryPeriod}), `since` and `until` ({@see MediaHistoryParam}) — days, in the timezone
     * of the controller. One that cannot be read answers `422`, its name under `reason`.
     *
     * The measures older than the catalogue, or the storage, are never read : they are those of another one, destroyed, that
     * had the same key.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param MediaHistory  $journal  The journal.
     * @param string        $subject  What is measured : a value of {@see MediaRoomSubject}.
     * @param string        $key      Its key.
     *
     * @return mixed The response, or the periods without a response.
     *
     * @throws BindException
     * @throws DateMalformedStringException
     */
    protected function measures( ?Request $request , ?Response $response , MediaHistory $journal , string $subject , string $key ) :mixed
    {
        $query = $request?->getQueryParams() ?? [] ;
        $by    = $query[ MediaHistoryParam::BY ] ?? Char::EMPTY ;
        $by    = $by === Char::EMPTY ? MediaHistoryPeriod::DAY : $by ;
        $since = $this->dayOf( $query[ MediaHistoryParam::SINCE ] ?? null ) ;
        $until = $this->dayOf( $query[ MediaHistoryParam::UNTIL ] ?? null ) ;

        $refused = match ( true )
        {
            !is_string( $by ) || !in_array( $by , MediaHistoryPeriod::enums() , true ) => MediaHistoryParam::BY    ,
            $since === false                                                           => MediaHistoryParam::SINCE ,
            $until === false                                                           => MediaHistoryParam::UNTIL ,
            default                                                                    => null ,
        } ;

        if ( $refused !== null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The parameter "%s" of the history cannot be read.' , $refused ) , [ Output::REASON => $refused ] ) ;
        }

        $from  = max( $this->createdAt( $key ) ?? 0 , $since?->getTimestamp() ?? 0 ) ;
        $lines = $journal->measures( $subject , $key , $from > 0 ? $from : null , $until?->getTimestamp() ) ;

        return $this->success( $request , $response , mediaMeasuresByPeriod( $lines , $by , $this->timezone ) ) ;
    }

    /**
     * Returns when a document of the model was made.
     *
     * @param string $key Its key.
     *
     * @return int|null Its Unix time ; null when no date is written.
     */
    private function createdAt( string $key ) :?int
    {
        $document = $this->model->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => [ Schema::CREATED => Filter::DEFAULT ] ,
            Arango::VALUE        => $key ,
        ]) ;

        $created = is_object( $document ) ? ( get_object_vars( $document )[ Schema::CREATED ] ?? null ) : null ;

        return is_string( $created ) ? parseDateTime( $created )?->getTimestamp() : null ;
    }

    /**
     * Reads a day of the query, at midnight in the timezone of the controller.
     *
     * @param mixed $value The value of the query.
     *
     * @return DateTimeImmutable|false|null Null without a value, false when it is not a day, as `2030-01-01`.
     */
    private function dayOf( mixed $value ) :DateTimeImmutable|false|null
    {
        if ( $value === null || $value === Char::EMPTY )
        {
            return null ;
        }

        // The shape first : isDate() cannot read a text that holds a null byte.
        if ( !is_string( $value ) || preg_match( '/^\d{4}-\d{2}-\d{2}$/D' , $value ) !== 1 || !isDate( $value ) )
        {
            return false ;
        }

        return parseDateTime( $value , $this->timezone ) ?? false ;
    }
}
