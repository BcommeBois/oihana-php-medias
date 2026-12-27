<?php

namespace tests\oihana\medias\diagnosis ;

use oihana\files\enums\SvgThreat ;
use oihana\medias\diagnosis\FileIssue ;
use oihana\medias\enums\MediaCompanionRole ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see FileIssue} : a record whose file must be looked at.
 *
 * @package tests\oihana\medias\diagnosis
 * @author  Marc Alcaraz
 */
#[CoversClass( FileIssue::class )]
final class FileIssueTest extends TestCase
{
    public function testAMissingFileTellsWhereItShouldBeAndNothingMore() :void
    {
        $issue = new FileIssue( '1048576' , 'posters' , 'disk' , hash( 'sha256' , 'poster' ) ) ;

        $this->assertSame( [ '1048576' , 'posters' , 'disk' , hash( 'sha256' , 'poster' ) ] , [ $issue->key , $issue->catalogue , $issue->storage , $issue->sha256 ] ) ;
        $this->assertNull( $issue->expected ) ;
        $this->assertNull( $issue->actual ) ;
        $this->assertNull( $issue->companion , 'the file of the media itself' ) ;
        $this->assertSame( [] , $issue->threats ) ;
    }

    public function testAFileOfAnotherWeightTellsBoth() :void
    {
        $issue = new FileIssue( '1048576' , 'posters' , 'disk' , hash( 'sha256' , 'poster' ) , 2048 , 512 , MediaCompanionRole::THUMBNAIL ) ;

        $this->assertSame( 2048 , $issue->expected , 'what the record says' ) ;
        $this->assertSame( 512  , $issue->actual   , 'what the file weighs' ) ;
        $this->assertSame( MediaCompanionRole::THUMBNAIL , $issue->companion ) ;
    }

    public function testASvgThatIsNotSafeTellsWhy() :void
    {
        $issue = new FileIssue( '1048576' , 'icons' , 'disk' , hash( 'sha256' , 'icon' ) , threats : [ SvgThreat::EVENT , SvgThreat::SCRIPT ] ) ;

        $this->assertSame( [ SvgThreat::EVENT , SvgThreat::SCRIPT ] , $issue->threats ) ;
        $this->assertNull( $issue->expected ) ;
    }
}
