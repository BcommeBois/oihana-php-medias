<?php

namespace tests\oihana\medias ;

use InvalidArgumentException ;
use Memcached ;

use oihana\medias\exceptions\MediaShareCodesUnavailableException ;
use oihana\medias\MediaShareLinkCodes ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaShareLinkCodes} : the codes that open the personal share links.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareLinkCodes::class )]
final class MediaShareLinkCodesTest extends TestCase
{
    use MediaCountersTrait ;

    /**
     * @return array<string, array{mixed, string|null}>
     */
    public static function typed() :array
    {
        return
        [
            'six digits'         => [ '482913'         , '482913' ] ,
            'a zero first'       => [ '000042'         , '000042' ] ,
            'spaces'             => [ ' 482 913 '      , '482913' ] ,
            'a no-break space'   => [ "482\u{00A0}913" , '482913' ] ,
            'five digits'        => [ '48291'          , null     ] ,
            'seven digits'       => [ '4829133'        , null     ] ,
            'letters'            => [ '48291a'         , null     ] ,
            'digits of a script' => [ '٤٨٢٩١٣'         , null     ] ,
            'a number'           => [ 482913           , null     ] ,
            'nothing'            => [ null             , null     ] ,
        ] ;
    }

    public function testDrawsSixDigits() :void
    {
        for ( $i = 0 ; $i < 200 ; $i++ )
        {
            $this->assertMatchesRegularExpression( '/^[0-9]{6}$/' , MediaShareLinkCodes::draw() ) ;
        }
    }

    #[DataProvider( 'typed' )]
    public function testReadsACodeAsItIsTyped( mixed $typed , ?string $code ) :void
    {
        $this->assertSame( $code , MediaShareLinkCodes::read( $typed ) ) ;
    }

    public function testReadsTheLifeOfACodeInTheConfiguration() :void
    {
        $this->assertSame( 60  , MediaShareLinkCodes::fromConfig( $this->memcached() , [ 'shares' => [ 'codeTtl' => 60 ] ] )->ttl ) ;
        $this->assertSame( 900 , MediaShareLinkCodes::fromConfig( $this->memcached() , [ 'shares' => [] ] )->ttl ) ;
        $this->assertSame( 900 , MediaShareLinkCodes::fromConfig( $this->memcached() , null )->ttl ) ;
    }

    public function testALifeThatIsNoNumberIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        MediaShareLinkCodes::fromConfig( $this->memcached() , [ 'shares' => [ 'codeTtl' => '900' ] ] ) ;
    }

    public function testACodeLivesASecondAtLeast() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaShareLinkCodes( $this->memcached() , 0 ) ;
    }

    public function testACodeServesOnceForItsLinkOnly() :void
    {
        $codes = new MediaShareLinkCodes( $this->memcached() , 600 ) ;

        $codes->keep( '9001' , 'seal' ) ;

        $this->assertSame( [ 600 ] , array_values( $this->lives ) , 'the cache lets it fall at its end' ) ;
        $this->assertFalse( $codes->uses( '9002' , 'seal' ) , 'another link' ) ;
        $this->assertFalse( $codes->uses( '9001' , 'other' ) ) ;
        $this->assertTrue ( $codes->uses( '9001' , 'seal' ) ) ;
        $this->assertFalse( $codes->uses( '9001' , 'seal' ) , 'used already' ) ;
    }

    public function testAnotherCodeReplacesTheFormerOne() :void
    {
        $codes = new MediaShareLinkCodes( $this->memcached() ) ;

        $codes->keep( '9001' , 'former' ) ;
        $codes->keep( '9001' , 'latter' ) ;

        $this->assertFalse( $codes->uses( '9001' , 'former' ) ) ;
        $this->assertTrue ( $codes->uses( '9001' , 'latter' ) ) ;
    }

    public function testACodeFallsAfterFiveWrongTries() :void
    {
        $codes = new MediaShareLinkCodes( $this->memcached() ) ;

        $codes->keep( '9001' , 'seal' ) ;

        for ( $i = 0 ; $i < 4 ; $i++ )
        {
            $this->assertFalse( $codes->uses( '9001' , 'wrong' ) ) ;
        }

        $this->assertTrue( $codes->uses( '9001' , 'seal' ) , 'the fifth try may be right' ) ;

        $codes->keep( '9001' , 'next' ) ;

        for ( $i = 0 ; $i < 5 ; $i++ )
        {
            $this->assertFalse( $codes->uses( '9001' , 'wrong' ) ) ;
        }

        $this->assertFalse( $codes->uses( '9001' , 'next' ) , 'the right one comes too late' ) ;

        $codes->keep( '9001' , 'last' ) ;

        $this->assertTrue( $codes->uses( '9001' , 'last' ) , 'another code has its own tries' ) ;
    }

    public function testACodeAMinuteIsSentAndFiveAnHour() :void
    {
        $codes = new MediaShareLinkCodes( $this->memcached() ) ;

        $this->assertSame( 0 , $codes->ask( '9001' ) ) ;

        $wait = $codes->ask( '9001' ) ;

        $this->assertGreaterThanOrEqual( 59 , $wait ) ;
        $this->assertLessThanOrEqual( 60 , $wait ) ;
        $this->assertSame( 0 , $codes->ask( '9002' ) , 'another link has its own' ) ;

        $waits = [] ;

        for ( $i = 0 ; $i < 5 ; $i++ )
        {
            $codes->forget( '9001' ) ;

            $waits[] = $codes->ask( '9001' ) ;
        }

        $this->assertSame( [ 0 , 0 , 0 , 0 ] , array_slice( $waits , 0 , 4 ) ) ;
        $this->assertGreaterThan( 0 , $waits[ 4 ] , 'the sixth of the hour' ) ;
        $this->assertLessThanOrEqual( 3600 , $waits[ 4 ] ) ;
    }

    /**
     * A cache where another visitor makes the count between the moment it is missed and the moment it is made.
     *
     * @param int|false $count The count, once made by the other.
     */
    private function outrun( int|false $count ) :Memcached
    {
        $memcached = $this->createStub( Memcached::class ) ;

        $memcached->method( 'add'              )->willReturnOnConsecutiveCalls( true , false ) ; // the pause, then the count
        $memcached->method( 'increment'        )->willReturnOnConsecutiveCalls( false , $count ) ;
        $memcached->method( 'getResultMessage' )->willReturn( 'SERVER IS DOWN' ) ;

        return $memcached ;
    }

    public function testTheCountAnotherVisitorMakesFirstIsGoneOnWith() :void
    {
        $this->assertSame( 0 , new MediaShareLinkCodes( $this->outrun( 2 ) )->ask( '9001' ) ) ;
        $this->assertGreaterThan( 0 , new MediaShareLinkCodes( $this->outrun( 6 ) )->ask( '9001' ) , 'the sixth of the hour' ) ;
    }

    public function testACountThatCannotBeMadeNorReadIsAFailure() :void
    {
        $this->expectException( MediaShareCodesUnavailableException::class ) ;
        $this->expectExceptionMessage( 'SERVER IS DOWN' ) ;

        new MediaShareLinkCodes( $this->outrun( false ) )->ask( '9001' ) ;
    }

    public function testACodeWhoseMailDidNotLeaveIsForgotten() :void
    {
        $codes = new MediaShareLinkCodes( $this->memcached() ) ;

        $codes->ask( '9001' ) ;
        $codes->keep( '9001' , 'seal' ) ;
        $codes->forget( '9001' ) ;

        $this->assertFalse( $codes->uses( '9001' , 'seal' ) ) ;
        $this->assertSame( 0 , $codes->ask( '9001' ) , 'another may be asked for at once' ) ;
    }

    public function testNothingIsSentNorCheckedWithoutTheCache() :void
    {
        $codes = new MediaShareLinkCodes( $this->memcached() ) ;

        $codes->keep( '9001' , 'seal' ) ;

        $this->cacheDown = true ;

        foreach
        (
            [
                static fn() :int  => $codes->ask( '9001' ) ,
                static fn()       => $codes->keep( '9001' , 'seal' ) ,
                static fn() :bool => $codes->uses( '9001' , 'seal' ) ,
            ]
            as $call
        )
        {
            try
            {
                $call() ;
                $this->fail( 'The cache does not answer.' ) ;
            }
            catch ( MediaShareCodesUnavailableException $error )
            {
                $this->assertStringContainsString( 'SERVER IS DOWN' , $error->getMessage() ) ;
            }
        }
    }
}
