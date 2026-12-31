<?php

namespace tests\oihana\medias\commands ;

use InvalidArgumentException ;
use RuntimeException ;

use oihana\arango\enums\Arango ;
use oihana\files\storage\DiskStorage ;
use oihana\files\storage\Storage ;
use oihana\files\storage\StorageInventory ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\commands\MediasTrashPurgeCommand ;
use oihana\medias\enums\MediaNature ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\MediaDeposits ;
use oihana\medias\MediaPurger ;
use oihana\medias\MediaShareLinks ;
use oihana\medias\MediaShares ;
use oihana\medias\Storages ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\medias\controllers\ControllerContainer ;
use tests\oihana\medias\MediaDepositsFixtureTrait ;
use tests\oihana\medias\MediaDepositsModel ;
use tests\oihana\medias\MediaRecordsModel ;
use tests\oihana\medias\MediaShareEndsModel ;
use tests\oihana\medias\MediaSharesModel ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasTrashPurgeCommand} : a dry run by default, the purge with `--yes`.
 *
 * @package tests\oihana\medias\commands
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasTrashPurgeCommand::class )]
final class MediasTrashPurgeCommandTest extends TestCase
{
    use MediaDepositsFixtureTrait ;

    /**
     * What the model of the edges of the shares does.
     */
    private const array EDGES = [ CountModel::class , DeleteModel::class , GetModel::class , InsertModel::class , ListModel::class , UpdateModel::class ] ;

    /**
     * The records, in memory.
     */
    private MediaRecordsModel $model ;

    /**
     * The root of the disk storage.
     */
    private string $root ;

    protected function setUp() :void
    {
        $this->root  = sys_get_temp_dir() . '/medias-trash-purge-' . bin2hex( random_bytes( 6 ) ) ;
        $this->model = new MediaRecordsModel() ;

        mkdir( $this->root , 0700 , true ) ;

        $this->model->records[] =
        [
            Schema::_KEY         => '7' ,
            Schema::NAME         => 'Old poster' ,
            Schema::SHA256       => str_repeat( 'a' , 64 ) ,
            MediaProp::CATALOGUE => 'posters' ,
            MediaProp::NATURE    => MediaNature::REMOTE ,
            MediaProp::TRASHED   => '2027-01-01T00:00:00.000Z' ,
        ] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->root ) ;
    }

    /**
     * The shares : one ended on 2027-01-01, purged after thirty days ; one ended on 2027-02-20, kept.
     */
    private function shares( MediaSharesModel $edges ) :MediaShares
    {
        $edges->edges[ '9001' ] = [ '_key' => '9001' , '_from' => 'medias_folders/200' , '_to' => 'users/4711' , 'expires' => '2027-01-01T00:00:00Z' ] ;
        $edges->edges[ '9002' ] = [ '_key' => '9002' , '_from' => 'medias_folders/200' , '_to' => 'users/4713' , 'expires' => '2027-02-20T00:00:00Z' ] ;

        return $this->sharesOf( $edges ) ;
    }

    /**
     * The shares, over the model of their edges.
     */
    private function sharesOf( CountModel&DeleteModel&GetModel&InsertModel&ListModel&UpdateModel $edges ) :MediaShares
    {
        $ends = new MediaShareEndsModel() ;

        return new MediaShares
        (
            $edges ,
            [ 'folder' => $ends , 'media' => $ends , 'user' => $ends , 'role' => $ends ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            $ends ,
            static fn() :string => '2027-03-01T08:00:00.000Z'
        ) ;
    }

    private function tester( ?MediaShares $shares = null , ?MediaShareLinks $links = null , ?MediaDeposits $deposits = null , ( CountModel&DeleteModel&ListModel )|null $model = null ) :CommandTester
    {
        $purger = new MediaPurger
        (
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 1048576 ) ] ) ,
            new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ,
            $model ?? $this->model ,
            fn() :string => '2027-03-01T08:00:00.000Z'
        ) ;

        return new CommandTester
        (
            new MediasTrashPurgeCommand
            (
                'command:medias:trash:purge' ,
                ControllerContainer::create( [ MediaPurger::class => $purger ] ) ,
                [
                    MediasTrashPurgeCommand::DEPOSITS => $deposits ,
                    MediasTrashPurgeCommand::LINKS    => $links ,
                    MediasTrashPurgeCommand::PURGER   => MediaPurger::class ,
                    MediasTrashPurgeCommand::SHARES   => $shares ,
                ]
            )
        ) ;
    }

    public function testADryRunListsAndRemovesNothing() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( '7 · posters · Old poster' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 media would be purged' , $tester->getDisplay() ) ;
        $this->assertCount( 1 , $this->model->records ) ;
    }

    public function testYesPurges() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '1 media purged' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->records ) ;
    }

    /**
     * One record the base does not remove : it stays, the next one leaves.
     */
    public function testAMediaThatCannotBePurgedIsToldAndStopsNothing() :void
    {
        $this->model->records[] = [ ...$this->model->records[ 0 ] , Schema::_KEY => '8' , Schema::NAME => 'Older poster' ] ;

        $model = $this->createStubForIntersectionOfInterfaces( [ CountModel::class , DeleteModel::class , ListModel::class ] ) ;

        $model->method( 'list' )->willReturnCallback( $this->model->list( ... ) ) ;
        $model->method( 'delete' )->willReturnCallback( function( array $init ) :?object
        {
            return $init[ Arango::VALUE ] === '7' ? throw new RuntimeException( 'The database is down.' ) : $this->model->delete( $init ) ;
        }) ;

        $tester = $this->tester( model : $model ) ;

        $this->assertSame( 1 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertMatchesRegularExpression( '/7 · posters · Old poster .* — failed : The database is down\./' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 media purged, 1 failed ; 0 files erased.' , $tester->getDisplay() ) ;
        $this->assertSame( [ '7' ] , array_column( $this->model->records , Schema::_KEY ) ) ;
    }

    /**
     * The media is restored while the command runs, after it was listed : it stays, the next one leaves.
     */
    public function testAMediaRestoredMeanwhileIsKeptAndTold() :void
    {
        $this->model->records[] = [ ...$this->model->records[ 0 ] , Schema::_KEY => '8' , Schema::NAME => 'Older poster' ] ;

        $this->model->before = function() :void
        {
            $this->model->records[ 0 ][ MediaProp::TRASHED ] = null ;
        } ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertMatchesRegularExpression( '/7 · posters · Old poster .* — kept, out of the trash meanwhile/' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 media kept, out of the trash meanwhile.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 media purged ; 0 files erased.' , $tester->getDisplay() ) ;
        $this->assertSame( [ '7' ] , array_column( $this->model->records , Schema::_KEY ) ) ;
    }

    public function testNothingToPurge() :void
    {
        $this->model->records = [] ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'No media to purge' , $tester->getDisplay() ) ;
    }

    public function testADryRunListsTheExpiredSharesToo() :void
    {
        $edges  = new MediaSharesModel() ;
        $tester = $this->tester( $this->shares( $edges ) ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'share 9001 · medias_folders/200 → users/4711' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 shares would be purged' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $edges->edges ) ;
    }

    public function testYesPurgesTheExpiredSharesToo() :void
    {
        $edges  = new MediaSharesModel() ;
        $tester = $this->tester( $this->shares( $edges ) ) ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '1 shares purged' , $tester->getDisplay() ) ;
        $this->assertSame( [ '9002' ] , array_map( strval( ... ) , array_keys( $edges->edges ) ) ) ;
    }

    public function testNoShareToPurge() :void
    {
        $edges  = new MediaSharesModel() ;
        $shares = $this->shares( $edges ) ;

        unset( $edges->edges[ '9001' ] ) ;

        $tester = $this->tester( $shares ) ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'No share to purge.' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'shares purged' , $tester->getDisplay() ) ;
        $this->assertCount( 1 , $edges->edges ) ;
    }

    public function testSharesThatCannotBeReadAreAFailure() :void
    {
        $edges = $this->createStubForIntersectionOfInterfaces( self::EDGES ) ;

        $edges->method( 'list' )->willThrowException( new RuntimeException( 'The database is down.' ) ) ;

        $tester = $this->tester( $this->sharesOf( $edges ) ) ;

        $this->assertSame( 1 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'The expired shares cannot be read : The database is down.' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->records , 'the media are purged all the same' ) ;
    }

    public function testSharesThatCannotBeRemovedAreAFailure() :void
    {
        $edges = $this->createStubForIntersectionOfInterfaces( self::EDGES ) ;

        $edges->method( 'list' )->willReturn( [ (object) [ Schema::_KEY => '9001' ] ] ) ;
        $edges->method( 'delete' )->willThrowException( new RuntimeException( 'The database is down.' ) ) ;

        $tester = $this->tester( $this->sharesOf( $edges ) ) ;

        $this->assertSame( 1 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'The expired shares cannot be removed : The database is down.' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'shares purged' , $tester->getDisplay() ) ;
    }

    public function testWithoutTheSharesNoShareIsRead() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringNotContainsString( 'share' , $tester->getDisplay() ) ;
    }

    public function testTheCommandNeedsTheWayOut() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasTrashPurgeCommand( 'command:medias:trash:purge' , ControllerContainer::create() , [] ) ;
    }

    public function testTheExpiredShareLinksArePurgedToo() :void
    {
        $this->openLinks() ;
        $this->link( fields : [ 'expires' => '2027-01-20T08:00:00Z' ] ) ;
        $this->link( 'media' , '100042' ) ;

        $this->now = '2027-03-01T08:00:00Z' ;

        $tester = $this->tester( links : $this->links ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'share link 9001 · folder → 200 · ended on 2027-01-20T08:00:00Z' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 share links would be purged' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $this->records->links ) ;

        $tester = $this->tester( links : $this->links ) ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '1 share links purged' , $tester->getDisplay() ) ;
        $this->assertSame( [ '9002' ] , array_map( strval( ... ) , array_keys( $this->records->links ) ) , 'kept thirty days after its end' ) ;
    }

    public function testTheFilesReceivedLeaveAfterTheirDaysWithThoseNoRecordHolds() :void
    {
        $this->openRoom() ;

        try
        {
            $deposit = $this->send() ;
            $stray   = str_repeat( 'a' , 64 ) ;

            $this->yard->put( $stray , $this->picture( 'red' ) ) ;

            foreach ( [ (string) $deposit->_key , $stray ] as $key )
            {
                touch( (string) $this->yard->path( $key ) , (int) strtotime( $this->now ) ) ;
            }

            clearstatcache() ;

            $this->now = '2027-02-11T08:00:00Z' ;

            $tester = $this->tester( deposits : $this->room() ) ;

            $this->assertSame( 0 , $tester->execute( [] ) ) ;
            $this->assertStringContainsString( 'received file ' . (string) $deposit->_key , $tester->getDisplay() ) ;
            $this->assertStringContainsString( '1 received files would be purged' , $tester->getDisplay() ) ;
            $this->assertStringContainsString( '1 files without a record would be erased' , $tester->getDisplay() ) ;
            $this->assertCount( 2 , [ ...$this->yard->keys() ] ) ;

            $tester = $this->tester( deposits : $this->room() ) ;

            $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
            $this->assertStringContainsString( '1 received files purged' , $tester->getDisplay() ) ;
            $this->assertStringContainsString( '1 files without a record erased' , $tester->getDisplay() ) ;
            $this->assertSame( [ [] , [] ] , [ $this->waiting->deposits , [ ...$this->yard->keys() ] ] ) ;
        }
        finally
        {
            deleteDirectory( $this->files ) ;
        }
    }

    public function testAWaitingRoomThatCannotBeListedIsAFailure() :void
    {
        $this->openLinks() ;

        $storage = $this->createStubForIntersectionOfInterfaces( [ Storage::class , StorageInventory::class ] ) ;

        $storage->method( 'keys' )->willThrowException( new RuntimeException( 'The disk is not mounted.' ) ) ;

        $tester = $this->tester( deposits : new MediaDeposits( new MediaDepositsModel() , $storage , $this->links , $this->catalogues , clock : fn() :string => $this->now ) ) ;

        $this->assertSame( 1 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'The files without a record cannot be erased : The disk is not mounted.' , $tester->getDisplay() ) ;
    }
}
