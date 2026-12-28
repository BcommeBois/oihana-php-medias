<?php

namespace tests\oihana\medias\helpers ;

use RuntimeException ;

use oihana\files\storage\DiskStorage ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\medias\RoomStorage ;

use function oihana\files\deleteDirectory ;
use function oihana\medias\helpers\mediaReadStored ;

/**
 * Tests of `mediaReadStored()` : a file is read by its path, wherever its storage keeps it.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaReadStored' )]
final class MediaReadStoredTest extends TestCase
{
    private const string CONTENT = 'A plan.' ;

    private string $directory ;

    private string $sha256 ;

    private RoomStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-stored-' . bin2hex( random_bytes( 6 ) ) ;
        $this->sha256    = hash( 'sha256' , self::CONTENT ) ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;
        file_put_contents( $this->directory . '/plan.txt' , self::CONTENT ) ;

        $this->storage = new RoomStorage( new DiskStorage( $this->directory . '/storage' ) ) ;
        $this->storage->put( $this->sha256 , $this->directory . '/plan.txt' ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * On a disk, then on a storage that keeps no local file.
     */
    #[TestWith( [ true  ] )]
    #[TestWith( [ false ] )]
    public function testTheFunctionReadsTheFileAndNothingIsLeft( bool $local ) :void
    {
        $this->storage->local = $local ;

        [ $path , $content ] = mediaReadStored( $this->storage , $this->sha256 , static fn( string $file ) :array => [ $file , file_get_contents( $file ) ] ) ;

        $this->assertSame( self::CONTENT , $content ) ;
        $this->assertSame( $local , is_file( $path ) , 'a temporary file goes at once, the file of the storage stays' ) ;
        $this->assertTrue( $this->storage->has( $this->sha256 ) ) ;
    }

    public function testAFunctionThatFailsLeavesNoTemporaryFile() :void
    {
        $this->storage->local = false ;

        $path = '' ;

        try
        {
            mediaReadStored( $this->storage , $this->sha256 , static function( string $file ) use ( &$path ) :never
            {
                $path = $file ;

                throw new RuntimeException( 'Broken.' ) ;
            }) ;

            $this->fail( 'Nothing was thrown.' ) ;
        }
        catch ( RuntimeException $error )
        {
            $this->assertSame( 'Broken.' , $error->getMessage() ) ;
        }

        $this->assertNotSame( '' , $path ) ;
        $this->assertFileDoesNotExist( $path ) ;
    }
}
