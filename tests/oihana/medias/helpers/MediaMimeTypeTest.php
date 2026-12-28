<?php

namespace tests\oihana\medias\helpers ;

use oihana\medias\Catalogue ;
use oihana\medias\MediaTypes ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaMimeType ;

/**
 * Tests of {@see mediaMimeType()} : the type the content of a file gives, and the one its name tells.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaMimeType' )]
final class MediaMimeTypeTest extends TestCase
{
    /**
     * The file of the test.
     */
    private string $file ;

    protected function setUp() :void
    {
        $this->file = sys_get_temp_dir() . '/media-mime-type-' . bin2hex( random_bytes( 6 ) ) ;
    }

    protected function tearDown() :void
    {
        unlink( $this->file ) ;
    }

    /**
     * @return array<string, array{string, list<string>, list<string|null>, list<string>, string}>
     */
    public static function files() :array
    {
        $drawn = "<!-- Logo -->\n" . '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>' ;
        $texts = [ 'text/plain' , 'text/markdown' ] ;
        $both  = [ 'image/svg+xml' , ...$texts ] ;

        return
        [
            'the name tells the kind of text'      => [ 'Oak and pine.' , $texts                , [ 'README.md' ]             , []               , 'text/markdown'   ] ,
            'the first name with an end counts'    => [ 'Oak and pine.' , $texts                , [ null , 'notes' , 'a.md' ] , []               , 'text/markdown'   ] ,
            'without a name, the content does'     => [ 'Oak and pine.' , $texts                , []                          , []               , 'text/plain'      ] ,
            'a type the catalogue does not take'   => [ 'Oak and pine.' , [ 'text/plain' ]      , [ 'README.md' ]             , []               , 'text/plain'      ] ,
            'a type the property does not take'    => [ 'Oak and pine.' , $texts                , [ 'README.md' ]             , [ 'text/plain' ] , 'text/plain'      ] ,
            'the name never makes a PDF'           => [ 'Oak and pine.' , [ 'application/pdf' ] , [ 'plan.pdf' ]              , []               , 'text/plain'      ] ,
            'nor hides one'                        => [ "%PDF-1.4\n"    , $texts                , [ 'README.md' ]             , []               , 'application/pdf' ] ,
            'a SVG that starts with a comment'     => [ $drawn          , [ 'image/svg+xml' ]   , [ 'logo.svg' ]              , []               , 'image/svg+xml'   ] ,
            'its name does not count'              => [ $drawn          , $both                 , [ 'logo.md' ]               , []               , 'image/svg+xml'   ] ,
            'a catalogue of texts keeps the text'  => [ $drawn          , $texts                , [ 'logo.svg' ]              , []               , 'text/plain'      ] ,
            'and still listens to the name'        => [ $drawn          , $texts                , [ 'logo.md' ]               , []               , 'text/markdown'   ] ,
            'a property without SVG'               => [ $drawn          , $both                 , [ 'logo.svg' ]              , [ 'text/plain' ] , 'text/plain'      ] ,
            'a Markdown that shows a SVG'          => [ "# Logo\n$drawn" , $both                 , [ 'README.md' ]             , []               , 'text/markdown'   ] ,
            'a page is never a SVG'                => [ "<html>$drawn"  , $both                 , [ 'logo.svg' ]              , []               , 'text/html'       ] ,
        ] ;
    }

    /**
     * @param list<string>      $admitted
     * @param list<string|null> $names
     * @param list<string>      $mimeTypes
     */
    #[DataProvider( 'files' )]
    public function testTheTypeOfAFile( string $content , array $admitted , array $names , array $mimeTypes , string $expected ) :void
    {
        file_put_contents( $this->file , $content ) ;

        $this->assertSame( $expected , mediaMimeType( new Catalogue( 'notes' , 'Notes' , $admitted , 1024 ) , new MediaTypes() , $this->file , $names , $mimeTypes ) ) ;
    }
}
