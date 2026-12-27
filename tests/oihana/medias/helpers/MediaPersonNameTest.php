<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaPersonName ;

/**
 * Tests of {@see mediaPersonName()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaPersonNameTest extends TestCase
{
    /**
     * @return array<string, array{mixed, string}>
     */
    public static function persons() :array
    {
        return
        [
            'an object'              => [ (object) [ 'familyName' => 'Martin' , 'givenName' => 'Paul' ] , 'Paul Martin' ] ,
            'an array'               => [ [ 'familyName' => 'Martin' , 'givenName' => 'Paul' ]          , 'Paul Martin' ] ,
            'names between spaces'   => [ [ 'familyName' => ' Martin ' , 'givenName' => 'Paul ' ]       , 'Paul Martin' ] ,
            'a given name alone'     => [ [ 'familyName' => null , 'givenName' => 'Paul' ]              , 'Paul'        ] ,
            'a family name alone'    => [ [ 'familyName' => 'Martin' , 'givenName' => '' ]              , 'Martin'      ] ,
            'names that are no text' => [ [ 'familyName' => 12 , 'givenName' => [ 'Paul' ] ]            , ''            ] ,
            'no name'                => [ [ 'email' => 'paul@example.org' ]                             , ''            ] ,
            'nobody'                 => [ null                                                          , ''            ] ,
            'a text'                 => [ 'Paul'                                                        , ''            ] ,
        ] ;
    }

    #[DataProvider( 'persons' )]
    public function testNamesAPerson( mixed $person , string $name ) :void
    {
        $this->assertSame( $name , mediaPersonName( $person ) ) ;
    }
}
