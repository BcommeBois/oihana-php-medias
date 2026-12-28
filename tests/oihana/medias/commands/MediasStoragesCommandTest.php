<?php

namespace tests\oihana\medias\commands ;

use InvalidArgumentException ;

use oihana\files\storage\DiskStorage ;
use oihana\files\storage\Storage ;
use oihana\files\storage\StorageInventory ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\commands\MediasStoragesCommand ;
use oihana\medias\enums\MediaNature ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaStorageDriver ;
use oihana\medias\enums\MediaTraceOutcome ;
use oihana\medias\MediaStorageMover ;
use oihana\medias\MediaStorages ;
use oihana\medias\Storages ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Command\LockableTrait ;
use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\medias\controllers\ControllerContainer ;
use tests\oihana\medias\MediaPropertiesModel ;
use tests\oihana\medias\MediaStorageMoverModel ;
use tests\oihana\medias\MediaStorageRecordsModel ;
use tests\oihana\medias\RoomStorage ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\enumerations\AuditActionType ;
use xyz\oihana\schema\medias\MediaStorage ;

use function oihana\files\deleteDirectory ;
use function oihana\files\formatFileSize ;

/**
 * Tests of {@see MediasStoragesCommand} : each action, the directories it makes or removes, the trace it leaves.
 *
 * @package tests\oihana\medias\commands
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasStoragesCommand::class )]
final class MediasStoragesCommandTest extends TestCase
{
    use TraceAssertionTrait ,
        TraceJournalTrait   ;

    private string $directory ;

    private MediaPropertiesModel $model ;

    private MediaStorageRecordsModel $records ;

    /**
     * The rows written in the audit.
     *
     * @var list<array<string, mixed>>
     */
    private array $traces = [] ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-storages-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/files' , 0700 , true ) ;

        $this->model   = new MediaPropertiesModel( MediaStorage::class ) ;
        $this->records = new MediaStorageRecordsModel() ;
        $this->traces  = [] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * The storages, with catalogues that name the storages given.
     */
    private function storages( string ...$named ) :MediaStorages
    {
        $catalogues = array_map
        (
            static fn( string $storage ) :Catalogue => new Catalogue( 'catalogue' . $storage , 'Catalogue' , [ 'text/plain' ] , 100 , storage : $storage ) ,
            $named
        ) ;

        return new MediaStorages( $this->model , $this->records , new Catalogues( $catalogues ) ) ;
    }

    /**
     * The command, its traces kept in {@see self::$traces}.
     *
     * @param array<string, mixed> $init
     */
    private function tester( ?MediaStorages $storages = null , array $init = [] ) :CommandTester
    {
        $audit = $this->journal( $this->traces ) ;

        return new CommandTester
        (
            new MediasStoragesCommand
            (
                'command:medias:storages' ,
                ControllerContainer::create() ,
                [
                    MediasStoragesCommand::STORAGES         => $storages ?? $this->storages() ,
                    MediasStoragesCommand::AUDIT_LOGS_MODEL => $audit ,
                    MediasStoragesCommand::PROJECT_PATH     => $this->directory ,
                    ...$init ,
                ]
            )
        ) ;
    }

    /**
     * Makes the storage `disk` on the directory `files`.
     */
    private function disk( ?MediaStorages $storages = null ) :MediaStorages
    {
        $storages ??= $this->storages() ;

        $storages->create( 'disk' , [ MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => $this->directory . '/files' ] ) ;

        return $storages ;
    }

    public function testListsTheStoragesWhatTheyKeepAndWhereTheirFilesAre() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'list' ] ) ) ;
        $this->assertStringContainsString( 'No storage.' , $tester->getDisplay() ) ;

        $storages = $this->disk() ;

        $this->records->counts     = [ 'disk' => 42 ] ;
        $this->records->trash      = [ 'disk' => 5 ] ;
        $this->records->trashBytes = [ 'disk' => 2048 ] ;

        $tester = $this->tester( $storages ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'list' ] ) ) ;

        $display = $tester->getDisplay() ;

        $this->assertStringContainsString( 'disk' , $display ) ;
        $this->assertStringContainsString( '42' , $display ) ;
        $this->assertStringContainsString( 'Trash' , $display ) ;
        $this->assertStringContainsString( '5 (' . formatFileSize( 2048 ) . ')' , $display ) ;
        $this->assertStringContainsString( 'active' , $display ) ;
        $this->assertStringContainsString( $this->directory . '/files' , $display ) ;
    }

    public function testListTellsWhyAStorageCannotBeReadAndShowsTheOthers() :void
    {
        $storages = $this->disk() ;

        $this->model->documents[ 'archive' ] = [ Schema::_KEY => 'archive' , Schema::NAME => 'Archive' , MediaStorage::DRIVER => 'cloud' ] ;

        $tester = $this->tester( $storages ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'list' ] ) ) ;
        $this->assertStringContainsString( 'archive : The storage "archive" names a driver it does not know : "cloud".' , self::display( $tester ) ) ;
        $this->assertMatchesRegularExpression( '/ archive +Archive +unreadable /' , $tester->getDisplay() ) ;
        $this->assertMatchesRegularExpression( '/ disk .* active /' , $tester->getDisplay() ) ;
    }

    public function testCreatesAStorageAndItsDirectoriesAndLeavesItsTrace() :void
    {
        $storages = $this->storages() ;
        $root     = $this->directory . '/archive/files' ;
        $tester   = $this->tester( $storages , [ MediasStoragesCommand::CHMOD => '0750' ] ) ;

        $code = $tester->execute
        ([
            'action'       => 'create' ,
            'key'          => 'archive' ,
            '--driver'     => MediaStorageDriver::DISK ,
            '--root'       => [ $root ] ,
            '--name'       => 'Archive' ,
            '--min-free'   => '1000' ,
            '--alert-free' => '2000' ,
        ]) ;

        $this->assertSame( 0 , $code , $tester->getDisplay() ) ;
        $this->assertDirectoryExists( $root ) ;
        $this->assertSame( 0750 , fileperms( $root ) & 07777 ) ;

        $document = $this->model->documents[ 'archive' ] ;

        $this->assertSame( 'Archive' , $document[ Schema::NAME ] ) ;
        $this->assertSame( 1000 , $document[ MediaStorage::MIN_FREE_BYTES ] ) ;
        $this->assertSame( 2000 , $document[ MediaStorage::ALERT_FREE_BYTES ] ) ;
        $this->assertNull( $document[ Schema::AUTHOR ] ?? null , 'the console names no account : its trace keeps who ran it' ) ;

        $this->assertCount( 1 , $this->traces ) ;
        $this->assertSame( AuditActionType::CREATE , $this->traces[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( 'medias' , $this->traces[ 0 ][ Oihana::RESOURCE ] ) ;
        $this->assertSame( 'archive' , $this->traces[ 0 ][ Oihana::RESOURCE_ID ] ) ;
        $this->assertSame( 'medias.storages.create' , $this->traces[ 0 ][ 'event' ] ) ;
        $this->assertNull( $this->traces[ 0 ][ Schema::OBJECT ] ) ;
        $this->assertIsObject( $this->traces[ 0 ][ Schema::RESULT ] ) ;
    }

    public function testATraceCarriesTheDateItIsRemoved() :void
    {
        $since = time() ;

        $this->tester( $this->disk() , [ MediasStoragesCommand::PURGE_AFTER => 10 ] )->execute( [ 'action' => 'change' , 'key' => 'disk' , '--name' => 'Main disk' ] ) ;

        $this->assertTracesEndInTenDays( $this->traces , $since ) ;
    }

    public function testAnOwnerTheServerDoesNotKnowLeavesTheDirectoryAsItIs() :void
    {
        $root   = $this->directory . '/elsewhere' ;
        $tester = $this->tester( null , [ MediasStoragesCommand::CHOWN => 'oihana-nobody-' . bin2hex( random_bytes( 3 ) ) . ':oihana-nogroup' ] ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'create' , 'key' => 'disk' , '--driver' => MediaStorageDriver::DISK , '--root' => [ $root ] ] ) ) ;
        $this->assertDirectoryExists( $root ) ;
        $this->assertStringContainsString( 'its owner left' , $tester->getDisplay() ) ;
        $this->assertArrayHasKey( 'disk' , $this->model->documents ) ;
    }

    /**
     * A directory mounted from elsewhere, whose mode cannot change : PHP reads it by a wrapper that has no `chmod()`.
     */
    public function testAModeThatCannotBeGivenLeavesTheDirectoryAsItIs() :void
    {
        $mount = new class
        {
            /**
             * The context PHP gives to a wrapper.
             *
             * @var resource|null
             */
            public mixed $context = null ;

            /**
             * The directories made.
             *
             * @var array<string, true>
             */
            public static array $made = [] ;

            public function mkdir( string $path , int $mode , int $options ) :bool
            {
                return self::$made[ $path ] = true ;
            }

            /**
             * @return array<string, int>|false
             */
            public function url_stat( string $path , int $flags ) :array|false
            {
                return isset( self::$made[ $path ] ) ? [ 'mode' => 0040777 ] : false ;
            }
        } ;

        $scheme = 'mount-' . bin2hex( random_bytes( 6 ) ) ;
        $root   = $scheme . '://files' ;

        stream_wrapper_register( $scheme , $mount::class ) ;

        try
        {
            $tester = $this->tester( null , [ MediasStoragesCommand::CHMOD => '2750' ] ) ;

            $this->assertSame( 0 , $tester->execute( [ 'action' => 'create' , 'key' => 'disk' , '--driver' => MediaStorageDriver::DISK , '--root' => [ $root ] ] ) , $tester->getDisplay() ) ;
        }
        finally
        {
            stream_wrapper_unregister( $scheme ) ;
        }

        $this->assertStringContainsString( sprintf( 'The directory %s is made, its mode left : 2750 cannot be given.' , $root ) , self::display( $tester ) ) ;
        $this->assertSame( $root , $this->model->documents[ 'disk' ][ MediaStorage::ROOT ] ) ;
    }

    public function testTheModeIsANumberToo() :void
    {
        $root   = $this->directory . '/archive' ;
        $tester = $this->tester( null , [ MediasStoragesCommand::CHMOD => 0710 ] ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'create' , 'key' => 'archive' , '--driver' => MediaStorageDriver::DISK , '--root' => [ $root ] ] ) , $tester->getDisplay() ) ;
        $this->assertSame( 0710 , fileperms( $root ) & 07777 ) ;
    }

    /**
     * What a command displays, on one line.
     */
    private static function display( CommandTester $tester ) :string
    {
        return (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ;
    }

    public function testAStorageThatCannotBeMadeEndsOnAFailure() :void
    {
        $storages = $this->disk() ;

        $tester = $this->tester( $storages ) ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'create' , 'key' => 'disk' , '--driver' => MediaStorageDriver::DISK , '--root' => [ $this->directory . '/files' ] ] ) ) ;
        $this->assertStringContainsString( 'already has the key' , $tester->getDisplay() ) ;

        $this->assertSame( 1 , $this->tester( $storages )->execute( [ 'action' => 'create' , 'key' => 'archive' , '--driver' => MediaStorageDriver::DISK , '--root' => [ $this->directory . '/files' ] , '--min-free' => '10 GiB' ] ) ) ;
        $this->assertSame( 1 , $this->tester( $storages )->execute( [ 'action' => 'create' , 'key' => 'archive' , '--driver' => 'cloud' , '--root' => [ $this->directory . '/files' ] ] ) ) ;
        $this->assertSame( 1 , $this->tester( $storages )->execute( [ 'action' => 'create' , 'key' => 'archive' , '--driver' => MediaStorageDriver::DISK , '--root' => [ $this->directory . '/a' , $this->directory . '/b' ] ] ) ) ;
        $this->assertSame( 1 , $this->tester( $storages )->execute( [ 'action' => 'create' ] ) ) ;
        $this->assertSame( [ 'disk' ] , array_keys( $this->model->documents ) ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testChangesTheDirectoriesOfAStorage() :void
    {
        $storages = $this->disk() ;
        $copies   = $this->directory . '/copies' ;
        $tester   = $this->tester( $storages ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'change' , 'key' => 'disk' , '--cache' => $copies , '--min-free' => '500' ] ) , $tester->getDisplay() ) ;
        $this->assertDirectoryExists( $copies ) ;
        $this->assertSame( $copies , $this->model->documents[ 'disk' ][ MediaStorage::CACHE ] ) ;
        $this->assertSame( 500 , $this->model->documents[ 'disk' ][ MediaStorage::MIN_FREE_BYTES ] ) ;
        $this->assertSame( AuditActionType::UPDATE , $this->traces[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertIsObject( $this->traces[ 0 ][ Schema::OBJECT ] ) ;

        $this->assertSame( 0 , $this->tester( $storages )->execute( [ 'action' => 'change' , 'key' => 'disk' , '--cache' => '' , '--min-free' => '' ] ) ) ;
        $this->assertNull( $this->model->documents[ 'disk' ][ MediaStorage::CACHE ] ) ;
        $this->assertNull( $this->model->documents[ 'disk' ][ MediaStorage::MIN_FREE_BYTES ] ) ;

        $this->assertSame( 1 , $this->tester( $storages )->execute( [ 'action' => 'change' , 'key' => 'archive' , '--name' => 'Archive' ] ) ) ;

        $this->assertSame( 0 , $this->tester( $storages )->execute( [ 'action' => 'change' , 'key' => 'disk' , '--color' => '#10B981' ] ) ) ;
        $this->assertSame( '#10B981' , $this->model->documents[ 'disk' ][ MediaStorage::COLOR ] ) ;
        $this->assertSame( 1 , $this->tester( $storages )->execute( [ 'action' => 'change' , 'key' => 'disk' , '--color' => 'green' ] ) ) ;
        $this->assertSame( 0 , $this->tester( $storages )->execute( [ 'action' => 'change' , 'key' => 'disk' , '--color' => '' ] ) ) ;
        $this->assertNull( $this->model->documents[ 'disk' ][ MediaStorage::COLOR ] ) ;
    }

    public function testSetsAndClearsTheFlags() :void
    {
        $storages = $this->disk() ;

        $this->assertSame( 0 , $this->tester( $storages )->execute( [ 'action' => 'protect' , 'key' => 'disk' , 'value' => 'true' ] ) ) ;
        $this->assertTrue( $this->model->documents[ 'disk' ][ MediaStorage::PROTECTED ] ) ;

        $this->assertSame( 0 , $this->tester( $storages )->execute( [ 'action' => 'system' , 'key' => 'disk' , 'value' => 'true' ] ) ) ;
        $this->assertTrue( $this->model->documents[ 'disk' ][ MediaStorage::SYSTEM ] ) ;

        $this->assertSame( 0 , $this->tester( $storages )->execute( [ 'action' => 'system' , 'key' => 'disk' , 'value' => 'false' ] ) ) ;
        $this->assertFalse( $this->model->documents[ 'disk' ][ MediaStorage::SYSTEM ] ) ;

        $this->assertSame( 1 , $this->tester( $storages )->execute( [ 'action' => 'protect' , 'key' => 'disk' , 'value' => 'yes' ] ) ) ;
        $this->assertSame( 1 , $this->tester( $storages )->execute( [ 'action' => 'protect' , 'key' => 'archive' , 'value' => 'true' ] ) ) ;
        $this->assertCount( 3 , $this->traces ) ;
    }

    public function testArchivesAndRestoresAStorageNoCatalogueNames() :void
    {
        $storages = $this->disk( $this->storages( 'disk' ) ) ;
        $tester   = $this->tester( $storages ) ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'archive' , 'key' => 'disk' ] ) ) ;
        $this->assertStringContainsString( 'catalogues catalogue' , $tester->getDisplay() ) ;

        $storages = $this->disk() ;

        $this->assertSame( 0 , $this->tester( $storages )->execute( [ 'action' => 'archive' , 'key' => 'disk' ] ) ) ;
        $this->assertFalse( $this->model->documents[ 'disk' ][ Schema::ACTIVE ] ) ;

        $this->assertSame( 0 , $this->tester( $storages )->execute( [ 'action' => 'restore' , 'key' => 'disk' ] ) ) ;
        $this->assertTrue( $this->model->documents[ 'disk' ][ Schema::ACTIVE ] ) ;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function actions() :array
    {
        return
        [
            'archive' => [ 'archive' ] ,
            'destroy' => [ 'destroy' ] ,
            'restore' => [ 'restore' ] ,
        ] ;
    }

    #[DataProvider( 'actions' )]
    public function testAnActionOnAStorageThatIsNotThereFails( string $action ) :void
    {
        $tester = $this->tester( $this->disk() ) ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => $action , 'key' => 'archive' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'No storage has the key "archive".' , self::display( $tester ) ) ;
        $this->assertSame( [ 'disk' ] , array_keys( $this->model->documents ) ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testDestroyingAStorageAsksForItsKeyAgain() :void
    {
        $storages = $this->disk() ;

        $this->assertSame( 1 , $this->tester( $storages )->execute( [ 'action' => 'destroy' , 'key' => 'disk' ] , [ 'interactive' => false ] ) ) ;

        $tester = $this->tester( $storages ) ;

        $tester->setInputs( [ 'disc' ] ) ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'destroy' , 'key' => 'disk' ] ) ) ;
        $this->assertArrayHasKey( 'disk' , $this->model->documents ) ;

        $tester = $this->tester( $storages ) ;

        $tester->setInputs( [ 'disk' ] ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'destroy' , 'key' => 'disk' ] ) ) ;
        $this->assertArrayNotHasKey( 'disk' , $this->model->documents ) ;
        $this->assertDirectoryExists( $this->directory . '/files' , 'its directories stay' ) ;
        $this->assertSame( AuditActionType::DELETE , $this->traces[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertNull( $this->traces[ 0 ][ Schema::RESULT ] ) ;
    }

    public function testAStorageThatKeepsFilesIsNotDestroyed() :void
    {
        $storages = $this->disk() ;

        $this->records->counts = [ 'disk' => 2 ] ;

        $tester = $this->tester( $storages ) ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'destroy' , 'key' => 'disk' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'keeps the files of 2 media' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testRemovesTheDirectoriesNoOtherStorageUses() :void
    {
        $storages = $this->disk() ;

        mkdir( $this->directory . '/archive' ) ;
        mkdir( $this->directory . '/files/copies' ) ;

        $storages->create( 'archive' , [ MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => $this->directory . '/archive' ] ) ;
        $storages->create( 'copies'  , [ MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => $this->directory . '/files/copies' ] ) ;

        $this->assertSame( 0 , $this->tester( $storages )->execute( [ 'action' => 'destroy' , 'key' => 'archive' , '--yes' => true , '--remove-dirs' => true ] ) ) ;
        $this->assertDirectoryDoesNotExist( $this->directory . '/archive' ) ;

        $tester = $this->tester( $storages ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'destroy' , 'key' => 'disk' , '--yes' => true , '--remove-dirs' => true ] ) ) ;
        $this->assertDirectoryExists( $this->directory . '/files' , 'the storage copies lives in it' ) ;
        $this->assertStringContainsString( 'another storage uses' , $tester->getDisplay() ) ;
    }

    public function testADirectoryThatCannotBeRemovedIsKept() :void
    {
        $storages = $this->disk() ;
        $root     = $this->directory . '/files' ;
        $tester   = $this->tester( $storages ) ;

        file_put_contents( $root . '/poster.txt' , 'poster' ) ;
        chmod( $root , 0500 ) ;

        try
        {
            $this->assertSame( 0 , $tester->execute( [ 'action' => 'destroy' , 'key' => 'disk' , '--yes' => true , '--remove-dirs' => true ] ) ) ;
        }
        finally
        {
            chmod( $root , 0700 ) ;
        }

        $this->assertStringContainsString( $root . 'iskept:' , (string) preg_replace( '/\s+/' , '' , $tester->getDisplay() ) , 'whatever the lines a long path is cut in' ) ;
        $this->assertStringNotContainsString( 'is removed' , $tester->getDisplay() ) ;
        $this->assertFileExists( $root . '/poster.txt' ) ;
        $this->assertArrayNotHasKey( 'disk' , $this->model->documents , 'the storage is destroyed all the same' ) ;
    }

    public function testTheExportIsPrintedOrWrittenThenImportedBack() :void
    {
        $storages = $this->disk() ;
        $tester   = $this->tester( $storages ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'export' ] ) ) ;

        $printed = json_decode( $tester->getDisplay() , true ) ;

        $this->assertIsArray( $printed ) ;
        $this->assertSame( MediaStorages::PROJECT_PATH . '/files' , $printed[ 0 ][ MediaStorage::ROOT ] ) ;

        $file = $this->directory . '/storages.json' ;

        $this->assertSame( 0 , $this->tester( $storages )->execute( [ 'action' => 'export' , 'key' => $file ] ) ) ;

        $this->model->documents = [] ;

        $tester = $this->tester( $storages ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'import' , 'key' => $file ] ) ) ;
        $this->assertStringContainsString( 'DRY-RUN' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 would be created, 0 updated, 0 unchanged.' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->documents ) ;

        $tester = $this->tester( $storages ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '1 created, 0 updated, 0 unchanged.' , $tester->getDisplay() ) ;
        $this->assertSame( $this->directory . '/files' , $this->model->documents[ 'disk' ][ MediaStorage::ROOT ] ) ;
        $this->assertSame( AuditActionType::CREATE , $this->traces[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
    }

    public function testTheImportGivesAStorageAnotherRoot() :void
    {
        $file = $this->directory . '/storages.json' ;

        mkdir( $this->directory . '/other' ) ;
        file_put_contents( $file , json_encode( [ [ Schema::_KEY => 'disk' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => '/srv/oihana-missing' ] ] ) ) ;

        $this->assertSame( 1 , $this->tester()->execute( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] ) ) ;
        $this->assertSame( 1 , $this->tester()->execute( [ 'action' => 'import' , 'key' => $file , '--root' => [ 'disk' ] ] ) ) ;
        $this->assertSame( [] , $this->model->documents ) ;

        $this->assertSame( 0 , $this->tester()->execute( [ 'action' => 'import' , 'key' => $file , '--yes' => true , '--root' => [ 'disk=' . $this->directory . '/other' ] ] ) ) ;
        $this->assertSame( $this->directory . '/other' , $this->model->documents[ 'disk' ][ MediaStorage::ROOT ] ) ;
    }

    public function testTheImportReadsTheSeedOfTheConfiguration() :void
    {
        $file = $this->directory . '/config.toml' ;

        file_put_contents( $file , <<<TOML
        [medias]
        minFreeBytes   = 1000
        alertFreeBytes = 2000

        [[medias.storages]]
        key    = "disk"
        driver = "disk"
        root   = "{$this->directory}/files"

        [[medias.storages]]
        key          = "archive"
        driver       = "disk"
        root         = "{$this->directory}/files"
        minFreeBytes = 10
        TOML ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] ) , $tester->getDisplay() ) ;
        $this->assertSame( 1000 , $this->model->documents[ 'disk' ][ MediaStorage::MIN_FREE_BYTES ] ) ;
        $this->assertSame( 2000 , $this->model->documents[ 'disk' ][ MediaStorage::ALERT_FREE_BYTES ] ) ;
        $this->assertSame( 10   , $this->model->documents[ 'archive' ][ MediaStorage::MIN_FREE_BYTES ] ) ;
    }

    public function testASeedThatCannotBeReadEndsOnAFailure() :void
    {
        $file = $this->directory . '/config.toml' ;

        file_put_contents( $file , "[medias\nminFreeBytes = " ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'import' , 'key' => $file ] ) ) ;
        $this->assertStringContainsString( '[ERROR]' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->documents ) ;
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function files() :array
    {
        return
        [
            'a seed without the storages'          => [ 'seed.toml'     , "[medias]\nminFreeBytes = 1000\n"     , 'holds no [[medias.storages]] blocks.' ] ,
            'a seed whose blocks are a table'      => [ 'seed.toml'     , "[medias.storages]\nkey = \"disk\"\n" , 'holds no [[medias.storages]] blocks.' ] ,
            'a seed with a storage that is a text' => [ 'seed.toml'     , "[medias]\nstorages = [ \"disk\" ]\n" , 'The storage n° 1 must be a table.' ] ,
            'a JSON that is one storage'           => [ 'storages.json' , '{ "_key" : "disk" }'                 , 'must hold a list of storages.' ] ,
            'a JSON that is a text'                => [ 'storages.json' , '"disk"'                              , 'must hold a list of storages.' ] ,
        ] ;
    }

    #[DataProvider( 'files' )]
    public function testTheImportRefusesAFileThatHoldsNoListOfStorages( string $name , string $content , string $why ) :void
    {
        $file = $this->directory . '/' . $name ;

        file_put_contents( $file , $content ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( $why , self::display( $tester ) ) ;
        $this->assertSame( [] , $this->model->documents ) ;
    }

    /**
     * A move of the files of `disk` to `archive`, two disks of the test directory, and a record of `posters` in `disk`.
     *
     * @return array{ 0: MediaStorageMover , 1: MediaStorageMoverModel , 2: RoomStorage , 3: string }
     */
    private function mover( string $posters = 'archive' ) :array
    {
        mkdir( $this->directory . '/archive' , 0700 , true ) ;

        $source = new DiskStorage( $this->directory . '/files' ) ;
        $target = new RoomStorage( new DiskStorage( $this->directory . '/archive' ) ) ;
        $file   = $this->directory . '/poster.tmp' ;

        file_put_contents( $file , 'poster' ) ;

        $sha256 = (string) hash_file( 'sha256' , $file ) ;

        $source->put( $sha256 , $file ) ;

        $model = new MediaStorageMoverModel() ;

        $model->records[ 'p1' ] =
        [
            Schema::SHA256       => $sha256 ,
            MediaProp::CATALOGUE => 'posters' ,
            MediaProp::NATURE    => MediaNature::HOSTED ,
            MediaProp::STORAGE   => 'disk' ,
        ] ;

        $mover = new MediaStorageMover
        (
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 100 , storage : $posters ) ] ) ,
            new Storages( storages : [ 'disk' => $source , 'archive' => $target ] , minFreeBytes : [ 'archive' => 100 ] ) ,
            $model
        ) ;

        return [ $mover , $model , $target , $sha256 ] ;
    }

    public function testMoveWithoutYesTellsWhatWouldMoveAndWritesNothing() :void
    {
        [ $mover , $model ] = $this->mover() ;

        $tester = $this->tester( init : [ MediasStoragesCommand::MOVER => $mover ] ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' , '--catalogue' => [ 'posters' ] ] ) ) ;

        $display = $tester->getDisplay() ;

        $this->assertStringContainsString( '1 records of posters keep their files in "disk" : 1 files' , $display ) ;
        $this->assertStringContainsString( 'it fits' , $display ) ;
        $this->assertStringContainsString( 'Nothing is moved' , $display ) ;
        $this->assertSame( 'disk' , $model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testMoveWithYesMovesTheFilesAndLeavesOneTrace() :void
    {
        [ $mover , $model , $target , $sha256 ] = $this->mover() ;

        $tester = $this->tester( init : [ MediasStoragesCommand::MOVER => $mover ] ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' , '--yes' => true ] ) ) ;

        $display = $tester->getDisplay() ;

        $this->assertStringContainsString( '1 files moved, 1 records now name "archive", 1 files erased from "disk"' , $display ) ;
        $this->assertStringContainsString( 'command:medias:copies --catalogue <key>' , $display ) ;
        $this->assertSame( 'archive' , $model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
        $this->assertTrue( $target->has( $sha256 ) ) ;
        $this->assertFileDoesNotExist( $this->directory . '/files/' . substr( $sha256 , 0 , 2 ) . '/' . substr( $sha256 , 2 , 2 ) . '/' . $sha256 ) ;

        $this->assertCount( 1 , $this->traces ) ;
        $this->assertSame( 'medias.storages.move' , $this->traces[ 0 ][ 'event' ] ) ;
        $this->assertSame( AuditActionType::UPDATE , $this->traces[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( 'disk' , $this->traces[ 0 ][ Oihana::RESOURCE_ID ] ) ;
        $this->assertSame( 1 , $this->traces[ 0 ][ Schema::RESULT ]->changed ) ;
        $this->assertSame( MediaTraceOutcome::SUCCESS , $this->traces[ 0 ][ Oihana::OUTCOME ] ) ;
    }

    public function testMoveOpensItsTraceBeforeTheFirstFile() :void
    {
        [ $mover , $model ] = $this->mover() ;

        $seen  = [] ;
        $state = static fn() :mixed => $model->records[ 'p1' ][ MediaProp::STORAGE ] ;
        $init  = [ MediasStoragesCommand::MOVER => $mover , MediasStoragesCommand::AUDIT_LOGS_MODEL => $this->witness( $state , $seen ) ] ;

        $this->tester( init : $init )->execute( [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' , '--yes' => true ] ) ;

        $this->assertSame( [ [ 'disk' ] , 'archive' ] , [ $seen , $state() ] ) ;
    }

    public function testMoveTellsTheFilesThatAreMissingAndMovesTheOthers() :void
    {
        [ $mover , $model , $target , $sha256 ] = $this->mover() ;

        $lost = hash( 'sha256' , 'lost' ) ;

        $model->records[ 'p2' ] = [ ...$model->records[ 'p1' ] , Schema::SHA256 => $lost ] ;

        $init   = [ MediasStoragesCommand::MOVER => $mover , MediasStoragesCommand::LOCK_SCOPE => $this->directory ] ;
        $tester = $this->tester( init : $init ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' ] ) ) ;
        $this->assertStringContainsString( '1 files are missing from "disk" : their records do not move.' , self::display( $tester ) ) ;
        $this->assertStringContainsString( ' * ' . $lost , $tester->getDisplay() ) ;

        $tester = $this->tester( init : $init ) ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( ' * ' . $lost . ' : the source does not hold it.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 files moved, 1 records now name "archive"' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 files did not move : their records still name "disk".' , self::display( $tester ) ) ;
        $this->assertStringNotContainsString( '[OK]' , $tester->getDisplay() ) ;
        $this->assertTrue( $target->has( $sha256 ) ) ;
        $this->assertSame( [ 'archive' , 'disk' ] , array_column( $model->records , MediaProp::STORAGE ) ) ;
        $this->assertCount( 1 , $this->traces ) ;
    }

    public function testMoveTellsTheFilesTheTargetHoldsAndThoseOtherRecordsKeep() :void
    {
        [ $mover , $model , $target , $sha256 ] = $this->mover() ;

        $target->put( $sha256 , $this->directory . '/poster.tmp' ) ;

        $model->records[ 'n1' ] = [ ...$model->records[ 'p1' ] , MediaProp::CATALOGUE => 'notes' ] ;

        $tester = $this->tester( init : [ MediasStoragesCommand::MOVER => $mover ] ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' , '--catalogue' => [ 'posters' ] ] ) ) ;
        $this->assertStringContainsString( '1 files are in "archive" already : they are not copied again.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 files are held by records that do not move too : copied, they stay in "disk".' , $tester->getDisplay() ) ;
    }

    /**
     * The target fills up between the count and the copy : other files enter it.
     */
    public function testMoveStopsWhenTheTargetHasNoMoreRoom() :void
    {
        [ , $model , , $sha256 ] = $this->mover() ;

        $target = $this->createStubForIntersectionOfInterfaces( [ Storage::class , StorageInventory::class ] ) ;

        $target->method( 'has' )->willReturn( false ) ;
        $target->method( 'freeBytes' )->willReturn( 1000 , 1000 , 101 ) ;

        $source = new DiskStorage( $this->directory . '/files' ) ;
        $mover  = new MediaStorageMover
        (
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 100 , storage : 'archive' ) ] ) ,
            new Storages( storages : [ 'disk' => $source , 'archive' => $target ] , minFreeBytes : [ 'archive' => 100 ] ) ,
            $model
        ) ;

        $tester = $this->tester( init : [ MediasStoragesCommand::MOVER => $mover , MediasStoragesCommand::LOCK_SCOPE => $this->directory ] ) ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'The move stopped : "archive" has no more room, its guard kept.' , self::display( $tester ) ) ;
        $this->assertStringNotContainsString( 'command:medias:copies' , $tester->getDisplay() ) ;
        $this->assertSame( 'disk' , $model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
        $this->assertTrue( $source->has( $sha256 ) ) ;
        $this->assertCount( 1 , $this->traces ) ;
        $this->assertSame( MediaTraceOutcome::FAILURE , $this->traces[ 0 ][ Oihana::OUTCOME ] , 'it did not go to its end' ) ;
        $this->assertTrue( $this->traces[ 0 ][ Schema::RESULT ]->stopped ) ;
    }

    public function testMoveWaitsForTheOneThatRuns() :void
    {
        [ $mover , $model ] = $this->mover() ;

        $other = new class
        {
            use LockableTrait ;

            public function begin( string $name ) :bool
            {
                return $this->lock( $name ) ;
            }

            public function end() :void
            {
                $this->release() ;
            }
        } ;

        $init   = [ MediasStoragesCommand::MOVER => $mover , MediasStoragesCommand::LOCK_SCOPE => $this->directory ] ;
        $input  = [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' , '--yes' => true ] ;
        $tester = $this->tester( init : $init ) ;

        $this->assertTrue( $other->begin( $this->directory . ':' . MediasStoragesCommand::LOCK ) ) ;

        try
        {
            $this->assertSame( 1 , $tester->execute( $input ) ) ;
        }
        finally
        {
            $other->end() ;
        }

        $this->assertStringContainsString( 'Another move of files runs on this instance : run it again once it is done.' , self::display( $tester ) ) ;
        $this->assertSame( 'disk' , $model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
        $this->assertSame( [] , $this->traces ) ;

        $this->assertSame( 0 , $this->tester( init : $init )->execute( $input ) , 'the other one is done' ) ;
        $this->assertSame( 'archive' , $model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
    }

    public function testMoveWarnsOfACatalogueThatStillSendsToTheSource() :void
    {
        [ $mover , $model ] = $this->mover( 'disk' ) ;

        $tester = $this->tester( init : [ MediasStoragesCommand::MOVER => $mover ] ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' , '--yes' => true ] ) ) ;

        $this->assertStringContainsString( 'posters sends its new files to "disk"' , $tester->getDisplay() ) ;
        $this->assertSame( 'archive' , $model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
    }

    public function testMoveThatDoesNotFitEndsOnAFailureAndMovesNothing() :void
    {
        [ $mover , $model , $target ] = $this->mover() ;

        $target->free = 101 ;

        $tester = $this->tester( init : [ MediasStoragesCommand::MOVER => $mover ] ) ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' , '--yes' => true ] ) ) ;

        $this->assertStringContainsString( 'it does not fit' , $tester->getDisplay() ) ;
        $this->assertSame( 'disk' , $model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testMoveNeedsItsTargetAndItsMover() :void
    {
        [ $mover ] = $this->mover() ;

        $tester = $this->tester( init : [ MediasStoragesCommand::MOVER => $mover ] ) ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'move' , 'key' => 'disk' ] ) ) ;
        $this->assertStringContainsString( '--to <key>' , $tester->getDisplay() ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'move' , 'key' => 'disk' , '--to' => 'archive' ] ) ) ;
        $this->assertStringContainsString( 'it is not given the move' , $tester->getDisplay() ) ;
    }

    public function testAnUnknownActionEndsOnAFailure() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'teleport' ] ) ) ;
        $this->assertStringContainsString( 'is unknown' , $tester->getDisplay() ) ;
    }

    public function testTheCommandNeedsItsStorages() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasStoragesCommand( 'command:medias:storages' , ControllerContainer::create() , [] ) ;
    }

    public function testTheModeMustBeOctal() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->tester( null , [ MediasStoragesCommand::CHMOD => 'rwx' ] ) ;
    }

    public function testTheOwnerIsAText() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'The chown of the media library is a text : user:group.' ) ;

        $this->tester( null , [ MediasStoragesCommand::CHOWN => [ 'oihana' , 'www-data' ] ] ) ;
    }

    /**
     * The storage of the instance the tests give to `init`.
     *
     * @return array<string, mixed>
     */
    private function instance() :array
    {
        return
        [
            Schema::_KEY         => 'disk' ,
            MediaStorage::DRIVER => MediaStorageDriver::DISK ,
            MediaStorage::ROOT   => $this->directory . '/instance/files' ,
            MediaStorage::CACHE  => $this->directory . '/instance/copies' ,
        ] ;
    }

    public function testInitMakesTheStorageOfTheInstanceWithTheRoomOfTheInstance() :void
    {
        $tester = $this->tester( null ,
        [
            MediasStoragesCommand::DEFAULT_STORAGE  => $this->instance() ,
            MediasStoragesCommand::MIN_FREE_BYTES   => 1000 ,
            MediasStoragesCommand::ALERT_FREE_BYTES => '2000' ,
        ]) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'init' ] ) , $tester->getDisplay() ) ;
        $this->assertDirectoryExists( $this->directory . '/instance/files' ) ;
        $this->assertDirectoryExists( $this->directory . '/instance/copies' ) ;

        $disk = $this->model->documents[ 'disk' ] ?? [] ;

        $this->assertSame( $this->directory . '/instance/files' , $disk[ MediaStorage::ROOT ] ?? null ) ;
        $this->assertSame( 1000 , $disk[ MediaStorage::MIN_FREE_BYTES ] ?? null ) ;
        $this->assertSame( 2000 , $disk[ MediaStorage::ALERT_FREE_BYTES ] ?? null ) ;
        $this->assertSame( 'medias.storages.init' , $this->traces[ 0 ][ 'event' ] ?? null ) ;
    }

    public function testInitTakesTheRoomOfItsOptions() :void
    {
        $tester = $this->tester( null ,
        [
            MediasStoragesCommand::DEFAULT_STORAGE => $this->instance() ,
            MediasStoragesCommand::MIN_FREE_BYTES  => 1000 ,
        ]) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'init' , '--min-free' => '5000' , '--alert-free' => '9000' ] ) , $tester->getDisplay() ) ;
        $this->assertSame( 5000 , $this->model->documents[ 'disk' ][ MediaStorage::MIN_FREE_BYTES ] ?? null ) ;
        $this->assertSame( 9000 , $this->model->documents[ 'disk' ][ MediaStorage::ALERT_FREE_BYTES ] ?? null ) ;
    }

    public function testInitChangesNothingWhenTheStorageIsThere() :void
    {
        $storages = $this->disk() ;

        $storages->update( 'disk' , [ Schema::NAME => 'Main disk' ] ) ;

        $tester = $this->tester( $storages , [ MediasStoragesCommand::DEFAULT_STORAGE => $this->instance() , MediasStoragesCommand::MIN_FREE_BYTES => 1000 ] ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'init' ] ) ) ;
        $this->assertStringContainsString( 'already there' , $tester->getDisplay() ) ;
        $this->assertSame( 'Main disk' , $this->model->documents[ 'disk' ][ Schema::NAME ] ) ;
        $this->assertSame( $this->directory . '/files' , $this->model->documents[ 'disk' ][ MediaStorage::ROOT ] ) ;
        $this->assertArrayNotHasKey( MediaStorage::MIN_FREE_BYTES , $this->model->documents[ 'disk' ] ) ;
        $this->assertSame( [] , $this->traces ) ;
        $this->assertDirectoryDoesNotExist( $this->directory . '/instance' ) ;
    }

    public function testInitWithoutAStorageOfTheInstanceEndsOnAFailure() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'init' ] ) ) ;
        $this->assertStringContainsString( 'no storage of its own' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->documents ) ;
    }

    public function testCreateTakesTheRoomOfTheInstanceUnlessItsOptionsSayOtherwise() :void
    {
        $tester = $this->tester( null , [ MediasStoragesCommand::MIN_FREE_BYTES => 1000 , MediasStoragesCommand::ALERT_FREE_BYTES => 2000 ] ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'create' , 'key' => 'disk' , '--driver' => MediaStorageDriver::DISK , '--root' => [ $this->directory . '/files' ] ] ) , $tester->getDisplay() ) ;
        $this->assertSame( 1000 , $this->model->documents[ 'disk' ][ MediaStorage::MIN_FREE_BYTES ] ?? null ) ;
        $this->assertSame( 2000 , $this->model->documents[ 'disk' ][ MediaStorage::ALERT_FREE_BYTES ] ?? null ) ;

        $tester = $this->tester( null , [ MediasStoragesCommand::MIN_FREE_BYTES => 1000 ] ) ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'create' , 'key' => 'archive' , '--driver' => MediaStorageDriver::DISK , '--root' => [ $this->directory . '/files' ] , '--min-free' => '' ] ) , $tester->getDisplay() ) ;
        $this->assertNull( $this->model->documents[ 'archive' ][ MediaStorage::MIN_FREE_BYTES ] ?? null , 'an empty option : no guard' ) ;
    }

    public function testTheRoomOfTheInstanceIsANumberOfBytes() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->tester( null , [ MediasStoragesCommand::MIN_FREE_BYTES => '10 GiB' ] ) ;
    }

    public function testTheStorageOfTheInstanceHasAKey() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->tester( null , [ MediasStoragesCommand::DEFAULT_STORAGE => [ MediaStorage::DRIVER => MediaStorageDriver::DISK ] ] ) ;
    }
}
