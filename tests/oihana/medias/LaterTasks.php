<?php

namespace tests\oihana\medias ;

use Closure ;

use oihana\medias\interfaces\MediaDeferrer ;

/**
 * The tasks an application leaves for after the response : they wait until {@see run()}.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
final class LaterTasks implements MediaDeferrer
{
    /**
     * @var list<Closure>
     */
    private array $tasks = [] ;

    public function defer( Closure $task ) :void
    {
        $this->tasks[] = $task ;
    }

    public function isAvailable() :bool
    {
        return true ;
    }

    /**
     * Sends the response : the tasks run, each once.
     */
    public function run() :void
    {
        while ( $this->tasks !== [] )
        {
            array_shift( $this->tasks )() ;
        }
    }
}
