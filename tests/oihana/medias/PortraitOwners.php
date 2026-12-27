<?php

namespace tests\oihana\medias ;

use oihana\medias\MediaPortraitOwners ;

/**
 * Tells whose photo a record shows, and keeps what was asked.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
final class PortraitOwners implements MediaPortraitOwners
{
    /**
     * @param array<array-key, string> $persons The keys of the persons, by the key of the record.
     */
    public function __construct( private readonly array $persons )
    {
    }

    /**
     * The records asked, one list for each reading.
     *
     * @var list<list<string>>
     */
    public array $asked = [] ;

    public function persons( array $records ) :array
    {
        $this->asked[] = $records ;

        return array_intersect_key( $this->persons , array_flip( $records ) ) ;
    }
}
