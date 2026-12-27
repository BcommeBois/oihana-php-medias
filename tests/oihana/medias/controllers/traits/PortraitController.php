<?php

namespace tests\oihana\medias\controllers\traits ;

use DI\Container ;

use oihana\controllers\Controller ;
use oihana\medias\controllers\traits\MediaPortraitWriteTrait ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * A controller that changes the photo of the person its route names.
 *
 * @package tests\oihana\medias\controllers\traits
 * @author  Marc Alcaraz
 */
final class PortraitController extends Controller
{
    /**
     * @param array<string, mixed> $init
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccounts( $container , $init ) ;
        $this->initializeMediaPortraits( $container , $init ) ;
    }

    use MediaPortraitWriteTrait ;

    /**
     * @param array<string, string> $args
     */
    public function delete( ?Request $request , ?Response $response , array $args ) :mixed
    {
        return $this->clearPortrait( $request , $response , $args[ 'id' ] ?? '' ) ;
    }

    /**
     * @param array<string, string> $args
     */
    public function post( ?Request $request , ?Response $response , array $args ) :mixed
    {
        return $this->receivePortrait( $request , $response , $args[ 'id' ] ?? '' ) ;
    }
}
