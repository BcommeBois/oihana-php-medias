<?php

namespace tests\oihana\medias ;

use Psr\Log\AbstractLogger ;
use Stringable ;

/**
 * A logger of the tests : it keeps its lines.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
final class MemoryLogger extends AbstractLogger
{
    /**
     * The lines : the level, the message and the context of each.
     *
     * @var list<array{mixed, string, array<mixed>}>
     */
    public array $lines = [] ;

    /**
     * @param mixed        $level
     * @param array<mixed> $context
     */
    public function log( $level , string|Stringable $message , array $context = [] ) :void
    {
        $this->lines[] = [ $level , (string) $message , $context ] ;
    }
}
