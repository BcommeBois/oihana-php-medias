<?php

namespace tests\oihana\medias\helpers ;

use ZipArchive ;

use oihana\medias\MediaDepositExaminer ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaUnreadThreat ;

/**
 * Tests of `mediaUnreadThreat()` : what an antivirus may have left aside without a word.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaUnreadThreat' )]
final class MediaUnreadThreatTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function files() :array
    {
        return
        [
            'a document with a password' => [ 'META-INF/manifest.xml' , '<manifest:manifest><manifest:encryption-data/></manifest:manifest>' , MediaDepositExaminer::LOCKED ] ,
            'an archive in an archive'   => [ 'plan.txt'              , "Rar!\x1A\x07\x01\x00"                                               , MediaDepositExaminer::OPAQUE ] ,
            'an ordinary archive'        => [ 'plan.txt'              , 'A plan.'                                                            , null                         ] ,
        ] ;
    }

    #[DataProvider( 'files' )]
    public function testItNamesWhatWasLeftAside( string $name , string $content , ?string $expected ) :void
    {
        $file = (string) tempnam( sys_get_temp_dir() , 'media-unread-' ) ;
        $zip  = new ZipArchive() ;

        $zip->open( $file , ZipArchive::OVERWRITE ) ;
        $zip->addFromString( $name , $content ) ;
        $zip->close() ;

        try
        {
            $this->assertSame( $expected , mediaUnreadThreat( $file ) ) ;
        }
        finally
        {
            unlink( $file ) ;
        }
    }
}
