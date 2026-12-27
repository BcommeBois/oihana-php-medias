<?php

namespace tests\oihana\medias\controllers\traits ;

use DI\Container ;

use oihana\arango\controllers\DocumentsController ;
use oihana\medias\controllers\traits\MediaHeldDocumentsTrait ;

/**
 * A controller of the persons : each holds roles, whose icon it shows.
 *
 * @package tests\oihana\medias\controllers\traits
 * @author  Marc Alcaraz
 */
final class PersonsController extends DocumentsController
{
    /**
     * @param array<string, mixed> $init
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeMediaHeld( $container , $init ) ;
    }

    use MediaHeldDocumentsTrait ;
}
