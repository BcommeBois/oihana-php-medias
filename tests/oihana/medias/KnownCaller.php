<?php

namespace tests\oihana\medias ;

use oihana\medias\interfaces\MediaCaller ;

/**
 * The service that calls, as an application tells it ; null for a person.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
final readonly class KnownCaller implements MediaCaller
{
    public function __construct( private ?string $key )
    {
    }

    public function verifiedKey() :?string
    {
        return $this->key ;
    }
}
