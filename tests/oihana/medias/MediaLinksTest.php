<?php

namespace tests\oihana\medias ;

use InvalidArgumentException ;

use oihana\medias\MediaLinks ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\http\helpers\signatures\signUrl ;

/**
 * The signed links : a path signed with its query, alive until it expires, opened by the secret that signed it only.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaLinks::class )]
final class MediaLinksTest extends TestCase
{
    private const string SECRET = 'a-fictitious-secret' ;

    public function testALinkSignedOpens() :void
    {
        $links = new MediaLinks( self::SECRET ) ;
        $path  = $links->sign( '/files/42?size=medium' , 600 ) ;

        $this->assertStringStartsWith( '/files/42?' , $path ) ;
        $this->assertStringContainsString( 'size=medium' , $path ) ;
        $this->assertTrue( $links->verify( $path ) ) ;
    }

    public function testTheOrderOfTheQueryDoesNotMatter() :void
    {
        $links = new MediaLinks( self::SECRET ) ;
        $path  = $links->sign( '/files/42?size=medium' , 600 ) ;

        parse_str( (string) parse_url( $path , PHP_URL_QUERY ) , $query ) ;

        $this->assertTrue( $links->verify( '/files/42?' . http_build_query( array_reverse( $query ) ) ) ) ;
    }

    public function testAnotherMediaAnotherSizeOrAnotherSecretDoNotOpen() :void
    {
        $links = new MediaLinks( self::SECRET ) ;
        $path  = $links->sign( '/files/42?size=medium' , 600 ) ;

        $this->assertFalse( $links->verify( str_replace( '/42' , '/43' , $path ) ) ) ;
        $this->assertFalse( $links->verify( str_replace( 'size=medium' , 'size=large' , $path ) ) ) ;
        $this->assertFalse( $links->verify( str_replace( '&size=medium' , '' , $path ) ) ) ;
        $this->assertFalse( new MediaLinks( 'another-secret' )->verify( $path ) ) ;
    }

    public function testAnExpiredLinkOrALinkWithoutExpiryDoesNotOpen() :void
    {
        $links = new MediaLinks( self::SECRET ) ;
        $path  = $links->sign( '/files/42' , 600 ) ;

        $this->assertSame( time() + 600 , $links->expiry( $path ) ) ;

        $expired = preg_replace( '/exp=\d+/' , 'exp=' . ( time() - 1 ) , $path ) ;

        $this->assertIsString( $expired ) ;
        $this->assertFalse( $links->verify( $expired ) ) ;

        $this->assertNull( $links->expiry( '/files/42?sig=abc' ) ) ;
        $this->assertFalse( $links->verify( signUrl( '/files/42' , self::SECRET ) ) ) ;
    }

    public function testWithoutASecretNoLinkIsMadeAndNoneOpens() :void
    {
        $signed = new MediaLinks( self::SECRET )->sign( '/files/42' , 600 ) ;
        $links  = new MediaLinks() ;

        $this->assertFalse( $links->enabled() ) ;
        $this->assertFalse( $links->verify( $signed ) ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $links->sign( '/files/42' , 600 ) ;
    }

    public function testADurationOutOfItsBoundsIsRefused() :void
    {
        $links = new MediaLinks( self::SECRET , 60 , 120 ) ;

        $this->assertTrue( $links->verify( $links->sign( '/files/42' , 120 ) ) ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $links->sign( '/files/42' , 121 ) ;
    }

    public function testTheDurationsAreChecked() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaLinks( self::SECRET , 600 , 60 ) ;
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: string}>
     */
    public static function durationsUnderASecond() :array
    {
        return
        [
            'the default one' => [  0 , 60 , 'A link must live at least one second : ttl 0, maxTtl 60 given.'  ] ,
            'the longest one' => [ 60 , -1 , 'A link must live at least one second : ttl 60, maxTtl -1 given.' ] ,
        ] ;
    }

    #[DataProvider( 'durationsUnderASecond' )]
    public function testALinkLivesASecondAtLeast( int $ttl , int $maxTtl , string $message ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( $message ) ;

        new MediaLinks( self::SECRET , $ttl , $maxTtl ) ;
    }

    public function testTheConfiguration() :void
    {
        $links = MediaLinks::fromConfig( [ 'links' => [ 'secret' => ' ' . self::SECRET . ' ' , 'ttl' => 60 , 'maxTtl' => 120 ] ] ) ;

        $this->assertSame( self::SECRET , $links->secret ) ;
        $this->assertSame( 60  , $links->ttl ) ;
        $this->assertSame( 120 , $links->maxTtl ) ;

        $none = MediaLinks::fromConfig( null ) ;

        $this->assertFalse( $none->enabled() ) ;
        $this->assertSame( MediaLinks::TTL     , $none->ttl ) ;
        $this->assertSame( MediaLinks::MAX_TTL , $none->maxTtl ) ;
        $this->assertFalse( MediaLinks::fromConfig( [ 'storages' => [] ] )->enabled() ) ;
    }

    public function testAConfigurationOfTheWrongTypeIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        MediaLinks::fromConfig( [ 'links' => [ 'ttl' => '3600' ] ] ) ;
    }

    public function testLinksThatAreNoTableAreRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'The links of the media library must be a table.' ) ;

        MediaLinks::fromConfig( [ 'links' => self::SECRET ] ) ;
    }

    public function testALinkBoundToAScopeOpensInThisScopeOnly() :void
    {
        $links  = new MediaLinks( 'a-fictitious-secret' ) ;
        $open   = $links->sign( '/files/100042' , 600 ) ;
        $closed = $links->sign( '/files/100042' , 600 , '101' ) ;

        $this->assertTrue( $links->verify( $open ) ) ;
        $this->assertFalse( $links->verify( $open , '101' ) , 'made before the folder was closed' ) ;
        $this->assertTrue( $links->verify( $closed , '101' ) ) ;
        $this->assertFalse( $links->verify( $closed , '102' ) , 'another closed folder' ) ;
        $this->assertFalse( $links->verify( $closed ) , 'the folder is open again' ) ;
        $this->assertStringNotContainsString( '101' , (string) preg_replace( '/(signature|expires)=[^&]*/' , '' , $closed ) , 'the address does not tell the folder' ) ;
    }
}
