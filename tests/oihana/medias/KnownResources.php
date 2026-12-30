<?php

namespace tests\oihana\medias ;

use oihana\medias\interfaces\MediaResourceGuard ;
use oihana\medias\MediaResource ;

use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * A guard that lets every caller know some resources only, and keeps what it was asked.
 */
final class KnownResources implements MediaResourceGuard
{
    /**
     * @param list<string> $known The keys of the resources everybody may know.
     */
    public function __construct( private readonly array $known )
    {
    }

    /**
     * The type and the keys of each question.
     *
     * @var list<array{0: string, 1: list<string>}>
     */
    public array $asked = [] ;

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public function hidden( ?Request $request , MediaResource $resource , array $ids ) :array
    {
        $this->asked[] = [ $resource->key , $ids ] ;

        return array_values( array_diff( $ids , $this->known ) ) ;
    }
}
