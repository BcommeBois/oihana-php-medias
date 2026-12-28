<?php

namespace tests\oihana\medias\commands ;

use InvalidArgumentException ;
use RuntimeException ;
use Throwable ;

use oihana\files\exceptions\DirectoryException ;
use oihana\files\storage\DiskStorage ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\commands\MediasImportCommand ;
use oihana\medias\enums\MediaTraceOutcome ;
use oihana\medias\MediaFolders ;
use oihana\medias\MediaImporter ;
use oihana\medias\MediaRecorder ;
use oihana\medias\MediaSubtitler ;
use oihana\medias\Storages ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\medias\controllers\ControllerContainer ;
use tests\oihana\medias\MediaArchiveFixtureTrait ;
use tests\oihana\medias\MediaFoldersModel ;
use tests\oihana\medias\MediaRecordsModel ;

use xyz\oihana\schema\enumerations\AuditActionType ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasImportCommand} : a run that tells, a run that writes, its trace, the refusals named.
 *
 * @package tests\oihana\medias\commands
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasImportCommand::class )]
final class MediasImportCommandTest extends TestCase
{
    use MediaArchiveFixtureTrait ,
        TraceAssertionTrait      ,
        TraceJournalTrait        ;

    private string $directory ;

    private MediaRecordsModel $medias ;

    /**
     * What the audit was given.
     *
     * @var list<mixed>
     */
    private array $traces = [] ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-import-command-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/files' , 0700 , true ) ;

        $this->medias = new MediaRecordsModel() ;
        $this->traces = [] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * The command, its traces kept in {@see self::$traces}.
     *
     * @param array<string, mixed>         $init    More options of the command.
     * @param MediaFoldersModel            $folders The folders.
     * @param (InsertModel&ListModel)|null $records The records the way in writes ; those of the media by default.
     */
    private function tester( array $init = [] , MediaFoldersModel $folders = new MediaFoldersModel() , ( InsertModel&ListModel )|null $records = null ) :CommandTester
    {
        $catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 100 , public : true ) ,
            new Catalogue( 'notes'   , 'Notes'   , [ 'text/plain' ] , 100 ) ,
        ]) ;

        $storages = new Storages( [ 'disk' => new DiskStorage( $this->directory . '/files' ) ] ) ;
        $audit    = $this->journal( $this->traces ) ;

        return new CommandTester
        (
            new MediasImportCommand
            (
                'command:medias:import' ,
                ControllerContainer::create() ,
                [
                    MediasImportCommand::AUDIT_LOGS_MODEL => $audit ,
                    MediasImportCommand::IMPORTER         => new MediaImporter
                    (
                        $catalogues ,
                        $this->medias ,
                        new MediaFolders( $folders , $this->medias ) ,
                        $storages ,
                        new MediaRecorder( $catalogues , $storages , $records ?? $this->medias ) ,
                        new MediaSubtitler( $storages )
                    ) ,
                    ...$init ,
                ]
            )
        ) ;
    }

    /**
     * An archive of two notes : one published, in a folder, one used by a show.
     */
    private function file() :string
    {
        return self::archive
        (
            $this->directory . '/posters.zip' ,
            [
                'medias' =>
                [
                    self::told( 'one' , 'One' , [ 'folder' => [ 'Shows' ] , 'published' => true ] ) ,
                    self::told( 'two' , 'Two <info>' , [ 'usages' => [ [ 'resource' => 'shows' , 'property' => 'image' , 'identifier' => 505 ] ] ] ) ,
                ] ,
            ] ,
            [ 'one' , 'two' ]
        ) ;
    }

    public function testARunThatTellsWritesNothing() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'file' => $this->file() ] ) ) ;
        $this->assertStringContainsString( 'Catalogue "posters" : 2 media would enter, 1 of them public.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 folders and 0 links to a resource would be made.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'Nothing is written.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'Two <info> — The type of resource "shows" holds no media here.' , $tester->getDisplay() ) ;
        $this->assertSame( [ [] , [] ] , [ $this->medias->records , $this->traces ] ) ;
    }

    public function testATraceCarriesTheDateItIsRemoved() :void
    {
        $since = time() ;

        $this->tester( [ MediasImportCommand::PURGE_AFTER => 10 ] )->execute( [ 'file' => $this->file() , '--yes' => true ] ) ;

        $this->assertTracesEndInTenDays( $this->traces , $since ) ;
    }

    public function testARunThatWritesLeavesOneTrace() :void
    {
        $tester = $this->tester() ;
        $file   = $this->file() ;

        $this->assertSame( 0 , $tester->execute( [ 'file' => $file , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '2 media entered, 1 of them public.' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'Nothing is written.' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $this->medias->records ) ;
        $this->assertCount( 1 , $this->traces ) ;

        $trace = (array) $this->traces[ 0 ] ;

        $this->assertSame( [ 'medias.import' , AuditActionType::CREATE , 'posters' ] , [ $trace[ 'event' ] , $trace[ 'additionalType' ] , $trace[ 'resourceId' ] ] ) ;
        $this->assertSame
        (
            [ 'file' => 'posters.zip' , 'medias' => 2 , 'present' => 0 , 'published' => 1 , 'folders' => 1 , 'links' => 0 , 'refused' => 0 , 'kept' => 0 , 'lost' => 0 , 'unlinked' => 1 ] ,
            (array) $trace[ 'result' ]
        ) ;
        $this->assertSame( MediaTraceOutcome::SUCCESS , $trace[ 'outcome' ] ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'file' => $file , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '2 media are already there' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $this->traces , 'it ran, and brought nothing' ) ;
        $this->assertSame( [ 'success' , 0 , 2 ] , self::end( $this->traces[ 1 ] ) ) ;
    }

    /**
     * How a trace ends : its outcome, the media that entered, those that were there.
     *
     * @return array{mixed, mixed, mixed}
     */
    private static function end( mixed $trace ) :array
    {
        $trace  = (array) $trace ;
        $result = (array) ( $trace[ 'result' ] ?? [] ) ;

        return [ $trace[ 'outcome' ] ?? null , $result[ 'medias' ] ?? null , $result[ 'present' ] ?? null ] ;
    }

    /**
     * The trace is there before the first folder and the first media : an import cut on the way leaves it.
     */
    public function testTheTraceIsOpenedBeforeAnythingIsWritten() :void
    {
        $folders = new MediaFoldersModel() ;
        $seen    = [] ;
        $state   = fn() :array => [ count( $folders->folders ) , count( $this->medias->records ) ] ;

        $this->tester( [ MediasImportCommand::AUDIT_LOGS_MODEL => $this->witness( $state , $seen ) ] , $folders )->execute( [ 'file' => $this->file() , '--yes' => true ] ) ;

        $this->assertSame( [ [ 0 , 0 ] ] , $seen ) ;
        $this->assertSame( [ 1 , 2 ] , $state() ) ;
    }

    /**
     * What stops an import : an error the command tells, and one it does not know.
     *
     * @return array<string, array{Throwable}>
     */
    public static function cuts() :array
    {
        return
        [
            'told'    => [ new DirectoryException( 'The disk is gone.' ) ] ,
            'unknown' => [ new RuntimeException( 'The base is gone.' ) ] ,
        ] ;
    }

    #[DataProvider( 'cuts' )]
    public function testAnImportCutOnTheWayLeavesItsTrace( Throwable $cut ) :void
    {
        $records = $this->createStubForIntersectionOfInterfaces( [ InsertModel::class , ListModel::class ] ) ;

        $records->method( 'list'   )->willReturnCallback( $this->medias->list( ... ) ) ;
        $records->method( 'insert' )->willReturnCallback( fn( array $init = [] ) :mixed => $this->medias->records === [] ? $this->medias->insert( $init ) : throw $cut ) ;

        $tester = $this->tester( records : $records ) ;
        $thrown = null ;

        try
        {
            $this->assertSame( 1 , $tester->execute( [ 'file' => $this->file() , '--yes' => true ] ) ) ;
            $this->assertStringContainsString( $cut->getMessage() , $tester->getDisplay() ) ;
        }
        catch ( RuntimeException $thrown )
        {
        }

        $this->assertSame( $cut instanceof DirectoryException ? null : $cut , $thrown , 'an unknown error goes on' ) ;
        $this->assertCount( 1 , $this->medias->records , 'the media that entered stays' ) ;
        $this->assertCount( 1 , $this->traces ) ;

        $trace = (array) $this->traces[ 0 ] ;

        $this->assertSame( [ 'medias.import' , 'posters' , 'failure' , $cut->getMessage() ] , [ $trace[ 'event' ] , $trace[ 'resourceId' ] , $trace[ 'outcome' ] , $trace[ 'errorMessage' ] ?? null ] ) ;
        $this->assertSame( [ 'file' => 'posters.zip' ] , (array) $trace[ 'result' ] ) ;
    }

    public function testAnotherCatalogueIsNamed() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'file' => $this->file() , '--to' => 'notes' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'Catalogue "notes" : 2 media entered, 0 of them public.' , $tester->getDisplay() ) ;
        $this->assertSame( [ 'notes' , 'notes' ] , array_column( $this->medias->records , 'catalogue' ) ) ;
    }

    public function testTheMediaRefusedAreNamedAndTheRunFails() :void
    {
        $contents = [ 'one' ] ;
        $medias   = [ self::told( 'one' , 'One' ) ] ;

        for ( $i = 0 ; $i <= MediasImportCommand::LINES ; $i++ )
        {
            $contents[] = $content = sprintf( '%03d' , $i ) . str_repeat( 'a' , 100 ) ;
            $medias[]   = self::told( $content , sprintf( 'Heavy %03d' , $i ) ) ;
        }

        $file   = self::archive( $this->directory . '/posters.zip' , [ 'medias' => $medias ] , $contents ) ;
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'file' => $file ] ) , 'a run that tells did what it was asked' ) ;
        $this->assertStringContainsString( '21 media would be refused.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'Heavy 019 — ' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'Heavy 020' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '… and 1 more' , $tester->getDisplay() ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'file' => $file , '--yes' => true ] , [ 'verbosity' => OutputInterface::VERBOSITY_VERBOSE ] ) ) ;
        $this->assertStringContainsString( 'Heavy 020 — ' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '21 media were refused.' , $tester->getDisplay() ) ;
        $this->assertCount( 1 , $this->medias->records , 'the others entered' ) ;
    }

    public function testAnArchiveOrACatalogueThatCannotBeUsedIsShown() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'file' => $this->directory . '/gone.zip' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'gone.zip' , $tester->getDisplay() ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'file' => $this->file() , '--to' => 'gone' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'No catalogue is declared under the key "gone"' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testTheImporterIsRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasImportCommand( 'command:medias:import' , ControllerContainer::create() ) ;
    }
}
