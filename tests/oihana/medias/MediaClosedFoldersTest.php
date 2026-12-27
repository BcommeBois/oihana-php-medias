<?php

namespace tests\oihana\medias ;

use Closure ;

use oihana\arango\enums\Arango ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\MediaAttacher ;
use oihana\medias\MediaClosedFolders ;
use oihana\medias\MediaDoctor ;
use oihana\medias\MediaFolders ;
use oihana\medias\MediaProperties ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;
use oihana\medias\MediaShares ;
use oihana\medias\Storages ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaClosedFolders} : who is in charge of a closed folder, the alert when nobody is, the order of the list
 * and the emptying of a folder.
 *
 * The closed folder « Contracts » (100). The user Paul (4711) is active, Zoe (4713) is disabled.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaClosedFolders::class )]
#[CoversClass( MediaDoctor::class )]
#[CoversClass( MediaShares::class )]
final class MediaClosedFoldersTest extends TestCase
{
    private MediaSharesModel $edges ;

    private MediaFoldersModel $folders ;

    private MediaRecordsModel $medias ;

    protected function setUp() :void
    {
        $this->folders = new MediaFoldersModel() ;
        $this->edges   = new MediaSharesModel() ;
        $this->medias  = new MediaRecordsModel() ;

        $this->close( $this->folders->add( 'Contracts' , 'posters' ) ) ;
    }

    /**
     * Closes a folder.
     */
    private function close( string $key ) :void
    {
        $this->folders->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::CLOSED => true , MediaProp::CLOSED_IN => $key ] ] ) ;
    }

    private function closed( Catalogues $catalogues = new Catalogues( [] ) , ?MediaAttacher $attacher = null ) :MediaClosedFolders
    {
        $shares = new MediaShares
        (
            $this->edges ,
            [
                'folder' => $this->folders ,
                'media'  => new MediaShareEndsModel() ,
                'user'   => new MediaShareEndsModel( [ '4711' => [ 'givenName' => 'Paul' , 'status' => 'active' ] , '4713' => [ 'givenName' => 'Zoe' , 'status' => 'disabled' ] ] ) ,
                'role'   => new MediaShareEndsModel( [ 'sellers' => [ 'name' => 'Sellers' ] ] ) ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => '2027-01-12T08:00:00.000Z'
        ) ;

        $tree = new MediaFolders( $this->folders , $this->medias , static fn( Closure $work ) :mixed => $work() ) ;

        return new MediaClosedFolders( $tree , $shares , $catalogues , attacher : $attacher ) ;
    }

    /**
     * Gives a share of the folder.
     */
    private function give( string $to , string $role , ?string $expires = null , string $folder = '100' ) :void
    {
        $this->edges->insert( [ Arango::DOC => [ Schema::_FROM => 'medias_folders/' . $folder , Schema::_TO => $to , 'role' => $role , 'expires' => $expires ] ] ) ;
    }

    /**
     * Puts a media of 10 bytes in the closed folder « Contracts », and returns its key.
     *
     * @param array<string, mixed> $fields
     */
    private function media( string $key , array $fields = [] ) :string
    {
        $this->medias->records[] =
        [
            Schema::_KEY         => $key ,
            MediaProp::CATALOGUE => 'posters' ,
            Schema::CONTENT_SIZE => 10 ,
            MediaProp::ANCESTORS => [ '100' ] ,
            MediaProp::CLOSED_IN => '100' ,
            MediaProp::TRASHED   => null ,
            ...$fields ,
        ] ;

        return $key ;
    }

    /**
     * The register that holds the catalogue of the folder, whose trash keeps a media ten days.
     */
    private static function posters() :Catalogues
    {
        return new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'application/pdf' ] , 1048576 , trashDays : 10 ) ] ) ;
    }

    /**
     * @return array<string, array{string, string, ?string, int}>
     */
    public static function shares() :array
    {
        return
        [
            'an active user who manages'   => [ 'users/4711'    , 'manage' , null                       , 1 ] ,
            'until later'                  => [ 'users/4711'    , 'manage' , '2027-02-01T00:00:00.000Z' , 1 ] ,
            'ended'                        => [ 'users/4711'    , 'manage' , '2027-01-01T00:00:00.000Z' , 0 ] ,
            'a user who only changes it'   => [ 'users/4711'    , 'contribute' , null                       , 0 ] ,
            'a disabled user'              => [ 'users/4713'    , 'manage' , null                       , 0 ] ,
            'a user who is gone'           => [ 'users/9999'    , 'manage' , null                       , 0 ] ,
            'a role'                       => [ 'roles/sellers' , 'manage' , null                       , 0 ] ,
        ] ;
    }

    #[DataProvider( 'shares' )]
    public function testWhoIsInChargeOfAClosedFolder( string $to , string $role , ?string $expires , int $managers ) :void
    {
        $this->give( $to , $role , $expires ) ;

        $closed = $this->closed() ;

        $this->assertCount( $managers , $closed->managersOf( '100' ) ) ;
        $this->assertSame( $managers , $closed->find( '100' )->managers ?? null ) ;
        $this->assertCount( 1 - $managers , $closed->orphans() ) ;
    }

    public function testNoClosedFolderAsksNothingMore() :void
    {
        $this->folders->folders = [] ;

        $this->assertSame( [] , $this->closed()->all() ) ;
        $this->assertNull( $this->closed()->find( '100' ) ) ;
    }

    public function testAClosedFolderNobodyManagesIsAnAlert() :void
    {
        $doctor    = new MediaDoctor( new Catalogues( [] ) , new Storages( [] ) , new MediaDoctorModel() , closed : $this->closed() ) ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertSame( [ '100' ] , array_column( $diagnosis->unmanaged ?? [] , Schema::_KEY ) ) ;
        $this->assertSame( [ '1 closed folder(s) nobody manages any longer : name someone.' ] , $doctor->alerts( $diagnosis ) ) ;

        $this->give( 'users/4711' , 'manage' ) ;

        $this->assertSame( [] , $doctor->alerts( $doctor->diagnose() ) ) ;
        $this->assertNull( new MediaDoctor( new Catalogues( [] ) , new Storages( [] ) , new MediaDoctorModel() )->diagnose()->unmanaged , 'without them, not looked for' ) ;
    }

    public function testTheFoldersNobodyManagesComeFirstThenByName() :void
    {
        foreach ( [ 'zinc' , 'Alpha' , 'beta' ] as $name )
        {
            $this->close( $this->folders->add( $name , 'posters' ) ) ;
        }

        $this->give( 'users/4711' , 'manage' ) ;
        $this->give( 'users/4711' , 'manage' , folder : '102' ) ;

        $this->assertSame( [ 'beta' , 'zinc' , 'Alpha' , 'Contracts' ] , array_column( $this->closed()->all() , Schema::NAME ) , 'whatever the case of their names' ) ;
    }

    /**
     * A folder that is not closed itself lies in the closed one above it : it is counted there, never listed.
     */
    public function testAFolderThatLiesInAClosedOneIsCountedInIt() :void
    {
        foreach ( [ '2026' , '2027' ] as $name )
        {
            $this->folders->update( [ Arango::VALUE => $this->folders->add( $name , 'posters' , '100' ) , Arango::DOC => [ MediaProp::CLOSED_IN => '100' ] ] ) ;
        }

        $this->folders->add( 'Fences' , 'posters' ) ;
        $this->close( $this->folders->add( 'Alone' , 'posters' ) ) ;

        $this->assertSame( [ 'Alone' => 0 , 'Contracts' => 2 ] , array_column( $this->closed()->all() , 'folders' , Schema::NAME ) ) ;
    }

    public function testAnEmptiedFolderKeepsItsMediaTheDaysOfTheirCatalogue() :void
    {
        $this->media( '1' ) ;
        $this->media( '2' , [ MediaProp::TRASHED => '2027-01-02T10:00:00Z' , MediaProp::TRASHED_BY => '4713' ] ) ;
        $this->media( '3' , [ MediaProp::ANCESTORS => [] , MediaProp::CLOSED_IN => null ] ) ;

        $this->assertSame( 1 , $this->closed( self::posters() )->sweep( '100' , '4711' ) ) ;

        $swept   = $this->medias->find( '1' ) ;
        $trashed = $swept[ MediaProp::TRASHED    ] ?? null ;
        $purged  = $swept[ MediaProp::PURGE_DATE ] ?? null ;

        $this->assertIsString( $trashed ) ;
        $this->assertIsString( $purged ) ;
        $this->assertSame( '4711' , $swept[ MediaProp::TRASHED_BY ] ?? null ) ;
        $this->assertSame( strtotime( $trashed . ' +10 days' ) , strtotime( $purged ) ) ;
        $this->assertSame( '4713' , $this->medias->find( '2' )[ MediaProp::TRASHED_BY ] ?? null , 'thrown away before, by another' ) ;
        $this->assertNull( $this->medias->find( '3' )[ MediaProp::TRASHED ] ?? null , 'it lies elsewhere' ) ;
    }

    public function testWithoutItsCatalogueAFolderIsEmptiedWithoutADayOfPurge() :void
    {
        $this->media( '1' ) ;

        $this->assertSame( 1 , $this->closed()->sweep( '100' , '4711' ) ) ;

        $swept = $this->medias->find( '1' ) ;

        $this->assertIsString( $swept[ MediaProp::TRASHED ] ?? null ) ;
        $this->assertArrayHasKey( MediaProp::PURGE_DATE , $swept ) ;
        $this->assertNull( $swept[ MediaProp::PURGE_DATE ] ) ;
    }

    /**
     * A media already in the trash is needed by nobody : it does not keep the others.
     */
    public function testAFolderThatHoldsAMediaAPropertyNeedsIsNotEmptied() :void
    {
        $shops      = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $shops ] ) , self::posters() ) ;
        $attacher   = new MediaAttacher( $links = new MediaLinksModel() , $this->medias , $properties , 'medias' ) ;
        $closed     = $this->closed( self::posters() , $attacher ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'plan' , 'catalogues' => [ 'posters' ] , 'required' => true ] ) ;

        $this->media( '1' ) ;

        foreach ( [ $this->media( '2' ) , $this->media( '3' , [ MediaProp::TRASHED => '2027-01-02T10:00:00Z' ] ) ] as $index => $media )
        {
            $links->insert( [ Arango::DOC => [ Schema::_FROM => 'places/1' . $index , Schema::_TO => 'medias/' . $media , Schema::ADDITIONAL_TYPE => 'shops' , 'property' => 'plan' , 'position' => 0 ] ] ) ;
        }

        try
        {
            $closed->sweep( '100' , '4711' ) ;

            $this->fail( 'The folder should not be emptied.' ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( [ MediaRejection::REQUIRED_PROPERTY , [ 'count' => 1 ] ] , [ $rejection->reason , $rejection->details ] ) ;
        }

        $this->assertNull( $this->medias->find( '1' )[ MediaProp::TRASHED ] ?? null , 'none goes' ) ;

        $this->medias->update( [ Arango::VALUE => '2' , Arango::DOC => [ MediaProp::TRASHED => '2027-01-03T10:00:00Z' ] ] ) ;

        $this->assertSame( 1 , $closed->sweep( '100' , '4711' ) ) ;
        $this->assertIsString( $this->medias->find( '1' )[ MediaProp::TRASHED ] ?? null ) ;
    }
}
