<?php

namespace tests\oihana\medias ;

use InvalidArgumentException ;
use LogicException ;

use oihana\medias\enums\MediaRejection ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\MediaPortraitFallback ;
use oihana\medias\MediaPortraits ;
use oihana\medias\MediaRecorder ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

/**
 * Tests of {@see MediaPortraits} : the photo of the persons, given, replaced, taken out, and shown.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaPortraits::class )]
final class MediaPortraitsTest extends PortraitTestCase
{
    public function testAPhotoEntersTheCatalogueAndIsLinkedToThePerson() :void
    {
        $this->portraits->replace( '12' , $this->photo() , 'u7' ) ;

        $this->assertCount( 1 , $this->records->records ) ;

        $record = $this->records->records[ 0 ] ;

        $this->assertSame( [ 'avatars' , 'uploaded' , '12' , 'u7' ] , [ $record[ 'catalogue' ] ?? null , $record[ 'provenance' ] ?? null , $record[ 'owner' ] ?? null , $record[ 'author' ] ?? null ] ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'users/12' , 'image' ) ) ;
        $this->assertSame( [ true ] , array_column( $this->links->edges , 'own' ) , 'sent for this person' ) ;
        $this->assertSame( '1' , $this->portraits->find( '12' )->_key ?? null ) ;
    }

    public function testAPhotoHasTheNameOfItsPerson() :void
    {
        $persons = new MediaShareEndsModel
        ([
            '12' => [ Schema::GIVEN_NAME => 'Léa'   , Schema::FAMILY_NAME => 'Dubois' ] ,
            '13' => [ Schema::GIVEN_NAME => 'Marie' , Schema::FAMILY_NAME => null     ] ,
            '14' => [ Schema::EMAIL => 'paul@example.org' ] ,
        ]) ;

        $portraits = new MediaPortraits( $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $this->records , $this->catalogues , $this->users , self::USERS , persons : $persons ) ;

        foreach ( [ '12' , '13' , '14' , '15' ] as $person )
        {
            $portraits->replace( $person , $this->photo() , '12' ) ;
        }

        $this->assertSame( [ '12' => 'Léa Dubois' , '13' => 'Marie' , '14' => null , '15' => null ] , array_column( $this->records->records , Schema::NAME , Schema::OWNER ) , 'the one of the photo, whoever sends it' ) ;

        $persons->documents[ '12' ][ Schema::FAMILY_NAME ] = 'Martin' ;

        $portraits->replace( '12' , $this->photo( 'red' ) ) ;

        $this->assertSame( 'Léa Martin' , $portraits->find( '12' )->name ?? null , 'as they are named when it is sent' ) ;
    }

    public function testWithoutTheModelOfThePersonsAPhotoHasNoName() :void
    {
        $this->portraits->replace( '12' , $this->photo() ) ;

        $this->assertNull( $this->records->records[ 0 ][ Schema::NAME ] ?? null ) ;
    }

    public function testTheServiceThatSendsAPhotoIsKept() :void
    {
        $this->portraits->replace( '12' , $this->photo() , null , '72002' ) ;

        $this->assertSame( [ null , '72002' ] , [ $this->records->records[ 0 ][ 'author' ] ?? null , $this->records->records[ 0 ][ 'service' ] ?? null ] ) ;
    }

    /**
     * The photo replaced leaves for good : its record, its link and its file.
     */
    public function testAPhotoTakesThePlaceOfTheOneThere() :void
    {
        $this->portraits->replace( '12' , $this->photo( 'red' ) ) ;
        $this->portraits->replace( '12' , $this->photo( 'blue' ) ) ;

        $this->assertCount( 1 , $this->records->records ) ;
        $this->assertCount( 1 , $this->links->edges ) ;
        $this->assertSame( 1 , $this->stored() ) ;
        $this->assertNotNull( $this->portraits->find( '12' ) ) ;
    }

    /**
     * A photo refused by the property leaves no file, and the one there stays.
     */
    public function testAPhotoRefusedLeavesNothingAndKeepsTheOneThere() :void
    {
        $this->portraits->replace( '12' , $this->photo( 'red' ) ) ;

        $before = [ $this->records->records , $this->links->edges ] ;

        foreach ( [ 'too small, for the property' => $this->photo( 'blue' , 5 ) , 'not an image, for the catalogue' => $this->pdf() ] as $case => $file )
        {
            try
            {
                $this->portraits->replace( '12' , $file ) ;
                $this->fail( $case ) ;
            }
            catch ( MediaRejectedException $rejection )
            {
                $this->assertNotSame( MediaRejection::UNKNOWN_PROPERTY , $rejection->reason , $case ) ;
            }

            $this->assertSame( $before , [ $this->records->records , $this->links->edges ] , $case ) ;
            $this->assertSame( 1 , $this->stored() , $case ) ;
        }
    }

    public function testAPhotoWithoutARecordIsAFailureAndKeepsTheOneThere() :void
    {
        $this->portraits->replace( '12' , $this->photo( 'red' ) ) ;

        $before = [ $this->records->records , $this->links->edges ] ;
        $model  = $this->createStubForIntersectionOfInterfaces( [ InsertModel::class , ListModel::class ] ) ;

        $model->method( 'insert' )->willReturn( null ) ;

        $portraits = new MediaPortraits
        (
            $this->attacher ,
            new MediaRecorder( $this->catalogues , $this->storages , $model ) ,
            $this->releaser() ,
            $this->purger() ,
            $this->records ,
            $this->catalogues ,
            $this->users ,
            self::USERS
        ) ;

        try
        {
            $portraits->replace( '12' , $this->photo( 'blue' ) ) ;
            $this->fail( 'No record was written.' ) ;
        }
        catch ( LogicException $exception )
        {
            $this->assertSame( 'The way in wrote no record.' , $exception->getMessage() ) ;
        }

        $this->assertSame( $before , [ $this->records->records , $this->links->edges ] ) ;
    }

    public function testTheSameFileMakesAPhotoForEachPerson() :void
    {
        $this->portraits->replace( '12' , $this->photo( 'red' ) ) ;
        $this->portraits->replace( '13' , $this->photo( 'red' ) ) ;

        $this->assertCount( 2 , $this->records->records ) ;

        $this->portraits->clear( '12' ) ;

        $this->assertNull( $this->portraits->find( '12' ) ) ;
        $this->assertNotNull( $this->portraits->find( '13' ) , 'the photo of someone else stays' ) ;
        $this->assertSame( 1 , $this->stored() , 'its file too' ) ;
    }

    public function testAPhotoIsTakenOut() :void
    {
        $this->portraits->clear( '12' ) ;

        $this->portraits->replace( '12' , $this->photo() ) ;
        $this->portraits->clear( '12' ) ;

        $this->assertSame( [ [] , [] , 0 ] , [ $this->records->records , $this->links->edges , $this->stored() ] ) ;
    }

    public function testAPersonIsShownWithThePhoto() :void
    {
        $this->portraits->replace( '12' , $this->photo() ) ;

        $person = (object) [ '_key' => '12' , 'name' => 'Lea' ] ;

        $this->portraits->show( $person ) ;

        $this->assertIsObject( $person ) ;

        $image = $person->image ?? null ;

        $this->assertIsArray( $image ) ;
        $this->assertSame( [ '_key' , 'encodingFormat' , 'contentUrl' , 'thumbnail' ] , array_keys( $image ) , 'neither its catalogue nor its storage' ) ;
        $this->assertSame( [ '1' , 'image/png' , self::USERS . '/12/image' ] , [ $image[ '_key' ] , $image[ 'encodingFormat' ] , $image[ 'contentUrl' ] ] ) ;
        $this->assertIsArray( $image[ 'thumbnail' ] ) ;
        $this->assertSame( [ 'small' , 'medium' ] , array_column( $image[ 'thumbnail' ] , 'name' ) ) ;
        $this->assertStringContainsString( self::USERS . '/12/image?size=small&v=' , json_encode( $image[ 'thumbnail' ] , JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) ) ;
        $this->assertSame( $image , $this->portraits->of( '12' ) ) ;
    }

    /**
     * A list is read at once, whatever its length, and each person gets the photo of his own.
     */
    public function testAListIsReadAtOnce() :void
    {
        $this->portraits->replace( '12' , $this->photo( 'red' ) ) ;
        $this->portraits->replace( '14' , $this->photo( 'blue' ) ) ;

        $this->records->lists = [] ;

        $persons = [ (object) [ '_key' => '12' ] , [ '_key' => '13' ] , [ '_key' => '14' ] , 'nobody' ] ;

        $this->portraits->show( $persons ) ;

        $persons = json_decode( (string) json_encode( $persons ) , true ) ;

        $this->assertIsArray( $persons ) ;
        $this->assertSame( [ '1' , null , '2' ] , array_map( static fn( mixed $person ) :mixed => is_array( $person ) && is_array( $person[ 'image' ] ?? null ) ? $person[ 'image' ][ '_key' ] : null , array_slice( $persons , 0 , 3 ) ) ) ;
        $this->assertIsArray( $persons[ 1 ] ) ;
        $this->assertArrayHasKey( 'image' , $persons[ 1 ] , 'null, and told so' ) ;
        $this->assertSame( 'nobody' , $persons[ 3 ] ) ;
        $this->assertCount( 1 , $this->records->lists ) ;
    }

    public function testNothingIsReadWithoutAPersonOrAPhoto() :void
    {
        $this->records->lists = [] ;

        foreach ( [ null , [] , 'text' , (object) [ 'name' => 'Lea' ] ] as $result )
        {
            $shown = $result ;

            $this->portraits->show( $shown ) ;

            $this->assertSame( $result , $shown ) ;
        }

        $person = [ '_key' => '12' ] ;

        $this->portraits->show( $person ) ;

        $this->assertSame( [ '_key' => '12' , 'image' => null ] , $person ) ;
        $this->assertSame( [] , $this->records->lists ) ;
    }

    public function testAPhotoInTheTrashIsNotShown() :void
    {
        $this->portraits->replace( '12' , $this->photo() ) ;

        $this->records->records[ 0 ][ 'trashed' ] = '2026-12-01T10:00:00Z' ;

        $this->assertNull( $this->portraits->find( '12' ) ) ;
    }

    public function testTheKeyOfAPersonIsNoPath() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->portraits->find( '12/other' ) ;
    }

    /**
     * Only the persons without a photo here are looked for elsewhere, all at once, and the photo found has no key.
     */
    public function testThePhotoFoundElsewhereComesSecond() :void
    {
        $fallback = new class implements MediaPortraitFallback
        {
            /**
             * What was asked.
             *
             * @var list<list<string>>
             */
            public array $asked = [] ;

            public function addresses( array $persons ) :array
            {
                $this->asked[] = $persons ;

                return array_intersect_key( [ '7' => 'https://id.example.org/7' , '12' => 'https://id.example.org/12' ] , array_flip( $persons ) ) ;
            }
        } ;

        $portraits = new MediaPortraits( $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $this->records , $this->catalogues , $this->users , self::USERS , fallback : $fallback ) ;

        $portraits->replace( '12' , $this->photo() ) ;

        $persons = [ (object) [ '_key' => '12' ] , [ '_key' => '7' ] , (object) [ '_key' => '9' ] ] ;

        $portraits->show( $persons ) ;

        $this->assertIsArray( $persons ) ;
        $this->assertSame( [ [ '7' , '9' ] ] , $fallback->asked ) ;

        $images = array_map( static fn( mixed $person ) :mixed => ( (array) $person )[ 'image' ] ?? null , $persons ) ;

        $this->assertIsArray( $images[ 0 ] ) ;
        $this->assertSame( self::USERS . '/12/image' , $images[ 0 ][ 'contentUrl' ] ?? null , 'the one of the media library goes first' ) ;
        $this->assertSame( [ 'contentUrl' => 'https://id.example.org/7' ] , $images[ 1 ] ) ;
        $this->assertNull( $images[ 2 ] ) ;

        $this->assertSame( [ 'contentUrl' => 'https://id.example.org/7' ] , $portraits->of( '7' ) ) ;
        $this->assertNull( $portraits->find( '7' ) , 'there is no file to serve' ) ;

        $portraits->clear( '12' ) ;

        $this->assertSame( [ 'contentUrl' => 'https://id.example.org/12' ] , $portraits->of( '12' ) , 'taken out, it lets the other one show' ) ;
    }

    /**
     * The records are read at once.
     */
    public function testARecordShowsThePhotoOfThePersonItIsLinkedTo() :void
    {
        $this->portraits->replace( '12' , $this->photo() ) ;
        $this->portraits->replace( '501' , $this->photo( 'black' ) ) ;

        $this->records->lists = [] ;

        $owners  = new PortraitOwners( [ '501' => '12' , '502' => '12' , '503' => '13' ] ) ;
        $records = [ (object) [ '_key' => '501' ] , [ '_key' => '502' ] , [ '_key' => '503' ] , [ '_key' => '504' ] , 'nobody' ] ;

        $this->portraits->show( $records , $owners ) ;

        $this->assertIsArray( $records ) ;

        $images = array_map( static fn( mixed $record ) :mixed => ( (array) $record )[ 'image' ] ?? null , array_slice( $records , 0 , 4 ) ) ;

        $this->assertIsArray( $images[ 0 ] ) ;
        $this->assertSame( self::USERS . '/12/image' , $images[ 0 ][ 'contentUrl' ] ?? null , 'the address of the person, never of the record' ) ;
        $this->assertSame( $images[ 0 ] , $images[ 1 ] ) ;
        $this->assertNull( $images[ 2 ] , 'a person without a photo' ) ;
        $this->assertNull( $images[ 3 ] , 'no person' ) ;
        $this->assertIsArray( $records[ 3 ] ) ;
        $this->assertArrayHasKey( 'image' , $records[ 3 ] , 'null, and told so' ) ;
        $this->assertSame( 'nobody' , $records[ 4 ] ) ;

        $this->assertSame( [ [ '501' , '502' , '503' , '504' ] ] , $owners->asked ) ;
        $this->assertCount( 1 , $this->records->lists ) ;
    }

    /**
     * The person of two records is looked for once.
     */
    public function testAPhotoFoundElsewhereIsShownInTheRecordToo() :void
    {
        $fallback = $this->createMock( MediaPortraitFallback::class ) ;

        $fallback->expects( $this->once() )->method( 'addresses' )->with( [ '7' ] )->willReturn( [ '7' => 'https://id.example.org/7' ] ) ;

        $portraits = new MediaPortraits( $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $this->records , $this->catalogues , $this->users , self::USERS , fallback : $fallback ) ;
        $records   = [ [ '_key' => '501' ] , [ '_key' => '502' ] ] ;
        $image     = [ 'contentUrl' => 'https://id.example.org/7' ] ;

        $portraits->show( $records , new PortraitOwners( [ '501' => '7' , '502' => '7' ] ) ) ;

        $this->assertSame( [ [ '_key' => '501' , 'image' => $image ] , [ '_key' => '502' , 'image' => $image ] ] , $records ) ;
    }

    public function testNoPhotoIsLookedForWhenNoRecordHasAPerson() :void
    {
        $fallback = $this->createMock( MediaPortraitFallback::class ) ;

        $fallback->expects( $this->never() )->method( 'addresses' ) ;

        $portraits = new MediaPortraits( $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $this->records , $this->catalogues , $this->users , self::USERS , fallback : $fallback ) ;
        $owners    = new PortraitOwners( [] ) ;
        $record    = [ '_key' => '501' ] ;
        $nothing   = [] ;

        $portraits->show( $record  , $owners ) ;
        $portraits->show( $nothing , $owners ) ;

        $this->assertSame( [ '_key' => '501' , 'image' => null ] , $record ) ;
        $this->assertSame( [ [ '501' ] ] , $owners->asked , 'an empty list asks nothing' ) ;
    }

    public function testNobodyIsLookedForWhenEveryPersonHasAPhoto() :void
    {
        $fallback = $this->createMock( MediaPortraitFallback::class ) ;

        $fallback->expects( $this->never() )->method( 'addresses' ) ;

        $portraits = new MediaPortraits( $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $this->records , $this->catalogues , $this->users , self::USERS , fallback : $fallback ) ;

        $portraits->replace( '12' , $this->photo() ) ;

        $this->assertIsArray( $portraits->of( '12' ) ) ;
    }
}
