<?php

namespace tests\oihana\medias ;

use oihana\arango\enums\Arango ;
use oihana\medias\MediaHistory ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

/**
 * A journal of the media library in memory : it keeps the lines inserted, and gives those of a kind between two moments,
 * sorted on `startTime`, as the collection would.
 */
final class MediaHistoryModel implements InsertModel , ListModel
{
    /**
     * Whether every call fails.
     */
    public bool $broken = false ;

    /**
     * The calls of `list()`.
     *
     * @var list<array<string, mixed>>
     */
    public array $calls = [] ;

    /**
     * The lines inserted, in their order.
     *
     * @var list<array<string, mixed>>
     */
    public array $lines = [] ;

    public function insert( array $init = [] ) :mixed
    {
        if ( $this->broken )
        {
            throw new \RuntimeException( 'The journal is down.' ) ;
        }

        $line = $init[ Arango::DOC ] ?? [] ;

        $this->lines[] = $line ;

        return $line ;
    }

    public function list( array $init = [] ) :array
    {
        if ( $this->broken )
        {
            throw new \RuntimeException( 'The journal is down.' ) ;
        }

        $this->calls[] = $init ;

        $binds = $init[ Arango::BINDS ] ?? [] ;
        $since = $binds[ MediaHistory::BIND_SINCE ] ?? null ;
        $until = $binds[ MediaHistory::BIND_UNTIL ] ?? null ;
        $sort  = (string) ( $init[ Arango::SORT ] ?? Schema::START_TIME ) ;

        $found = array_values( array_filter( $this->lines , static fn( array $line ) :bool =>
            ( $line[ Schema::OBJECT ][ Schema::ID ] ?? null ) === ( $binds[ MediaHistory::BIND_KEY ] ?? null )
            && ( $line[ Schema::ADDITIONAL_TYPE ] ?? null ) === ( $binds[ MediaHistory::BIND_KIND ] ?? null )
            && ( $line[ Schema::OBJECT ][ Schema::AT_TYPE ] ?? null ) === ( $binds[ MediaHistory::BIND_SUBJECT ] ?? null )
            && ( $since === null || $line[ Schema::START_TIME ] >= $since )
            && ( $until === null || $line[ Schema::START_TIME ] <  $until )
        ) ) ;

        usort( $found , static fn( array $a , array $b ) :int => strcmp( $a[ Schema::START_TIME ] , $b[ Schema::START_TIME ] ) ) ;

        if ( str_starts_with( $sort , '-' ) )
        {
            $found = array_reverse( $found ) ;
        }

        return array_map( static fn( array $line ) :object => json_decode( (string) json_encode( $line ) ) , array_slice( $found , 0 , $init[ Arango::LIMIT ] ?? null ) ) ;
    }
}
