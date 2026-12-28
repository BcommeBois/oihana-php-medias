<?php

namespace tests\oihana\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaAdmissionCondition ;

/**
 * Tests of {@see mediaAdmissionCondition()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaAdmissionConditionTest extends TestCase
{
    public function testKeepsTheMediaTheirCatalogueNoLongerTakes() :void
    {
        $binds = [] ;

        $condition = mediaAdmissionCondition
        (
            [ 'posters' => [ 'image/gif' => 3 , 'image/bmp' => 1 ] , 'sheets' => [ 'text/plain' => 2 ] ] ,
            $binds ,
            false ,
            'unadmitted'
        ) ;

        $this->assertSame( '[doc.catalogue, (doc.nature == \'embedded\' ? doc.source.name : doc.encodingFormat)] IN @unadmitted' , $condition ) ;
        $this->assertSame
        (
            [ 'unadmitted' => [ [ 'posters' , 'image/gif' ] , [ 'posters' , 'image/bmp' ] , [ 'sheets' , 'text/plain' ] ] ] ,
            $binds
        ) ;
    }

    public function testKeepsTheMediaTheirCatalogueTakes() :void
    {
        $binds = [] ;

        $condition = mediaAdmissionCondition( [ 'posters' => [ 'image/gif' => 3 ] ] , $binds , true , 'admitted' ) ;

        $this->assertSame( '[doc.catalogue, (doc.nature == \'embedded\' ? doc.source.name : doc.encodingFormat)] NOT IN @admitted' , $condition ) ;
        $this->assertSame( [ 'admitted' => [ [ 'posters' , 'image/gif' ] ] ] , $binds ) ;
    }

    /**
     * The count tells a media without a type under an empty text ; its record holds nothing at all : the list must find it too.
     */
    public function testAMediaWithoutATypeIsFoundWhateverItsRecordHolds() :void
    {
        foreach ( [ false , true ] as $admitted )
        {
            $binds = [] ;

            mediaAdmissionCondition( [ 'posters' => [ '' => 1 , 'image/gif' => 3 ] , 'sheets' => [ 'text/plain' => 2 ] ] , $binds , $admitted , 'formats' ) ;

            $this->assertSame
            (
                [ 'formats' => [ [ 'posters' , '' ] , [ 'posters' , null ] , [ 'posters' , 'image/gif' ] , [ 'sheets' , 'text/plain' ] ] ] ,
                $binds
            ) ;
        }
    }

    public function testWithoutATypeNoLongerTakenTheListIsEmpty() :void
    {
        $binds = [ 'other' => 1 ] ;

        $this->assertSame( '[doc.catalogue, (doc.nature == \'embedded\' ? doc.source.name : doc.encodingFormat)] IN @unadmitted' , mediaAdmissionCondition( [] , $binds , false , 'unadmitted' ) ) ;
        $this->assertSame( [ 'other' => 1 , 'unadmitted' => [] ] , $binds ) ;
    }
}
