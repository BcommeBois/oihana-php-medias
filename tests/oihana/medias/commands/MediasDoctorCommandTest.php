<?php

namespace tests\oihana\medias\commands ;

use InvalidArgumentException ;

use oihana\arango\enums\Arango ;
use oihana\files\storage\DiskStorage ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\commands\MediasDoctorCommand ;
use oihana\medias\enums\MediaAlertConfig ;
use oihana\medias\enums\MediaCompanionRole ;
use oihana\medias\enums\MediaNature ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\MediaAttacher ;
use oihana\medias\MediaClosedFolders ;
use oihana\medias\MediaCompanion ;
use oihana\medias\MediaCopier ;
use oihana\medias\MediaDoctor ;
use oihana\medias\MediaFolders ;
use oihana\medias\MediaHistory ;
use oihana\medias\MediaProperties ;
use oihana\medias\MediaPropertyDoctor ;
use oihana\medias\MediaPropertyReview ;
use oihana\medias\MediaPurger ;
use oihana\medias\MediaReleaser ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;
use oihana\medias\MediaRoomAlerter ;
use oihana\medias\MediaShareLinks ;
use oihana\medias\Storages ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\medias\controllers\ControllerContainer ;
use tests\oihana\medias\MediaCopiesModel ;
use tests\oihana\medias\MediaDoctorModel ;
use tests\oihana\medias\MediaFoldersModel ;
use tests\oihana\medias\MediaHistoryModel ;
use tests\oihana\medias\MediaLinksModel ;
use tests\oihana\medias\MediaPropertiesModel ;
use tests\oihana\medias\MediaRecordsModel ;
use tests\oihana\medias\MediaRoomMailer ;
use tests\oihana\medias\MediaShareLinksFixtureTrait ;
use tests\oihana\medias\RoomStorage ;

use function oihana\files\deleteDirectory ;
use function oihana\files\formatFileSize ;
use function oihana\files\storage\hashPath ;

/**
 * Tests of {@see MediasDoctorCommand} : the report, the failure that sends the alert, the prune and what it touches.
 *
 * @package tests\oihana\medias\commands
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasDoctorCommand::class )]
final class MediasDoctorCommandTest extends TestCase
{
    use MediaShareLinksFixtureTrait ;

    private string $directory ;

    private MediaDoctorModel $model ;

    private RoomStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-doctor-' . bin2hex( random_bytes( 6 ) ) ;
        $this->model     = new MediaDoctorModel() ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;

        $this->storage = new RoomStorage( new DiskStorage( $this->directory . '/storage' ) , free : 200 * 1024 ** 3 , total : 250 * 1024 ** 3 ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Builds the links of a library where the shop 13 and the media 1 are gone : the shop 12 holds the media 1 and 2,
     * the shop 13 the media 3, the poster 20 the media 4.
     */
    private function links() :MediaLinksModel
    {
        $links = new MediaLinksModel() ;

        foreach ( [ [ 'places/12' , 'shops' , 'medias/1' , 0 ] , [ 'places/12' , 'shops' , 'medias/2' , 1 ] , [ 'places/13' , 'shops' , 'medias/3' , 0 ] , [ 'places/20' , 'posters' , 'medias/1' , 0 ] ] as [ $from , $type , $to , $position ] )
        {
            $links->insert( [ Arango::DOC => [ Schema::_FROM => $from , Schema::ADDITIONAL_TYPE => $type , Schema::_TO => $to , 'property' => 'photos' , 'position' => $position ] ] ) ;
        }

        $links->gone = [ 'places/13' , 'medias/1' ] ;

        return $links ;
    }

    private function alerter( MediaRoomMailer $mailer ) :MediaRoomAlerter
    {
        return new MediaRoomAlerter
        (
            new MediaHistory( new MediaHistoryModel() ) ,
            $mailer ,
            alerts : [ MediaAlertConfig::ENABLED => true , MediaAlertConfig::ENVIRONMENT => 'test' , MediaAlertConfig::EMAILS => [ 'team@example.com' ] ] ,
            sender : [ MediaAlertConfig::FROM => 'api@example.com' ]
        ) ;
    }

    private function attacher( MediaLinksModel $links ) :MediaAttacher
    {
        $resources = new MediaResources
        ([
            new MediaResource( 'posters' , 'places' , 'models:posters' , '/posters' ) ,
            new MediaResource( 'shops'   , 'places' , 'models:shops'   , '/shops'   ) ,
        ]) ;

        return new MediaAttacher
        (
            $links ,
            $this->createStub( GetModel::class ) ,
            new MediaProperties( new MediaPropertiesModel() , $resources , new Catalogues( [] ) ) ,
            'medias'
        ) ;
    }

    private function store( string $content ) :string
    {
        $file = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) . '.txt' ;
        file_put_contents( $file , $content ) ;

        $sha256 = hash( 'sha256' , $content ) ;
        $this->storage->put( $sha256 , $file ) ;

        return $sha256 ;
    }

    private function record( string $key , string $sha256 , int $size ) :void
    {
        $this->model->records[] =
        [
            Schema::_KEY         => $key ,
            Schema::CONTENT_SIZE => $size ,
            Schema::SHA256       => $sha256 ,
            MediaProp::CATALOGUE => 'posters' ,
            MediaProp::NATURE    => MediaNature::HOSTED ,
            MediaProp::STORAGE   => 'disk' ,
        ] ;
    }

    private function tester( ?int $alertFreeBytes = 25 * 1024 ** 3 , ?MediaAttacher $attacher = null , ?MediaRoomAlerter $alerter = null , ?MediaShareLinks $shareLinks = null , ?MediaReleaser $releaser = null , ?MediaPropertyDoctor $propertyDoctor = null , ?Catalogues $catalogues = null , ?DiskStorage $copies = null , ?MediaFolders $folders = null , ?MediaClosedFolders $closed = null ) :CommandTester
    {
        $catalogues ??= new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 1048576 , maxTotalBytes : 5 * 1024 ** 3 ) ] ) ;

        $storages = new Storages( [ 'disk' => $this->storage ] , $copies === null ? [] : [ 'disk' => $copies ] , alertFreeBytes : $alertFreeBytes === null ? [] : [ 'disk' => $alertFreeBytes ] ) ;

        $doctor = new MediaDoctor
        (
            $catalogues ,
            $storages ,
            $this->model ,
            clock          : fn() :int => 1_800_000_000 ,
            attacher       : $attacher ,
            copier         : $copies === null ? null : new MediaCopier( $catalogues , $storages , new MediaCopiesModel() ) ,
            alerter        : $alerter ,
            folders        : $folders ,
            closed         : $closed ,
            shareLinks     : $shareLinks ,
            releaser       : $releaser ,
            propertyDoctor : $propertyDoctor
        ) ;

        return new CommandTester
        (
            new MediasDoctorCommand
            (
                'command:medias:doctor' ,
                ControllerContainer::create( [ MediaDoctor::class => $doctor ] ) ,
                [ MediasDoctorCommand::DOCTOR => MediaDoctor::class ]
            )
        ) ;
    }

    public function testASoundLibraryEndsOnASuccessWithReadableSizes() :void
    {
        $this->record( '1' , $this->store( 'spring fair' ) , 11 ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;

        $display = $tester->getDisplay() ;

        $this->assertStringContainsString( '200 GB' , $display , 'the room left, readable' ) ;
        $this->assertStringContainsString( '250 GB' , $display ) ;
        $this->assertStringContainsString( '5 GB'   , $display , 'the room of the catalogue' ) ;
        $this->assertStringContainsString( 'The media library is sound.' , $display ) ;
    }

    public function testALibraryWithoutACatalogueSaysIt() :void
    {
        $tester = $this->tester( catalogues : new Catalogues( [] ) ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'No catalogue is declared.' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'In the trash' , $tester->getDisplay() , 'no table without a row' ) ;
    }

    public function testAStorageShortOfRoomEndsOnAFailure() :void
    {
        $this->storage->free = 20 * 1024 ** 3 ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'The storage "disk" has 20 GB left, under the 25 GB of the alert.' , preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ?? '' ) ;
    }

    public function testWithAnAlerterTheRoomGoesByItsEmailAndIsNoFailure() :void
    {
        $this->storage->free = 20 * 1024 ** 3 ;

        $mailer = new MediaRoomMailer() ;
        $tester = $this->tester( alerter : $this->alerter( $mailer ) ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Told by the email of the media library.' , $tester->getDisplay() ) ;
        $this->assertSame( [ '[TEST] Médiathèque : le stockage « disk » n\'a plus que 20 GB libres' ] , $mailer->subjects ) ;
    }

    public function testTheRoomIsAFailureAgainWhenItsEmailCannotLeave() :void
    {
        $this->storage->free = 20 * 1024 ** 3 ;

        $tester = $this->tester( alerter : $this->alerter( new MediaRoomMailer( failing : true ) ) ) ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'The storage "disk" has 20 GB left' , preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ?? '' ) ;
    }

    public function testARecordWithoutItsFileEndsOnAFailure() :void
    {
        $this->record( '9' , hash( 'sha256' , 'gone' ) , 4 ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Records without their file : 1' , $tester->getDisplay() ) ;
    }

    public function testAFileThatDoesNotWeighWhatItsRecordSaysIsToldWithBothSizes() :void
    {
        $this->record( '9' , $this->store( 'spring fair' ) , 2048 ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Files that do not weigh what their record says : 1' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( sprintf( ' — %s (2048 bytes) said, %s (11 bytes) found' , formatFileSize( 2048 ) , formatFileSize( 11 ) ) , $tester->getDisplay() ) ;
    }

    public function testOnlyTheFirstRecordsOfAListArePrinted() :void
    {
        for ( $key = 1 ; $key <= 23 ; $key++ )
        {
            $this->record( (string) ( 100 + $key ) , hash( 'sha256' , 'gone' ) , 4 ) ;
        }

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Records without their file : 23' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '  120 · posters' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( '  121 · posters' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '… and 3 more.' , $tester->getDisplay() ) ;
    }

    public function testTheRecordsOfTheTrashWithoutTheirDayOfPurgeAreNamedWithoutAFailure() :void
    {
        $sha256 = $this->store( 'spring fair' ) ;

        $this->record( '41' , $sha256 , 11 ) ;
        $this->record( '42' , $sha256 , 11 ) ;
        $this->record( '43' , $sha256 , 11 ) ;

        $this->model->records[ 0 ][ MediaProp::TRASHED    ] = '2027-01-01T00:00:00Z' ;
        $this->model->records[ 1 ][ MediaProp::TRASHED    ] = '2027-01-01T00:00:00Z' ;
        $this->model->records[ 2 ][ MediaProp::TRASHED    ] = '2027-01-01T00:00:00Z' ;
        $this->model->records[ 2 ][ MediaProp::PURGE_DATE ] = '2027-01-31T00:00:00Z' ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertMatchesRegularExpression( '/Records of the trash without their day of purge .* : 2\n.*\n\n?  41 · 42\n/' , $tester->getDisplay() ) ;

        $this->model->records = [] ;

        $without = $this->tester() ;

        $this->assertSame( 0 , $without->execute( [] ) ) ;
        $this->assertStringNotContainsString( 'day of purge' , $without->getDisplay() ) ;
    }

    public function testASvgThatIsNotSafeEndsOnAFailureAndTellsWhy() :void
    {
        $content = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script/></svg>' ;
        $sha256  = $this->store( $content ) ;

        $this->record( '9' , $sha256 , strlen( $content ) ) ;
        $this->model->records[ array_key_last( $this->model->records ) ][ Schema::ENCODING_FORMAT ] = 'image/svg+xml' ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'SVGs that are not safe : 1' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '9 · posters · disk · ' . $sha256 . ' — event, script' , $tester->getDisplay() ) ;
    }

    public function testAFileKeptWithAMediaIsNamedByItsRole() :void
    {
        $lost = hash( 'sha256' , 'first page' ) ;

        $this->record( '9' , $this->store( 'sheet' ) , 5 ) ;
        $this->model->records[ array_key_last( $this->model->records ) ][ MediaProp::COMPANIONS ] = [ [ MediaCompanion::ROLE => MediaCompanionRole::THUMBNAIL , Schema::SHA256 => $lost ] ] ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( '9 · posters · disk · ' . $lost . ' · thumbnail' , $tester->getDisplay() ) ;
    }

    public function testAFileNoRecordHoldsIsReportedWithoutAFailure() :void
    {
        $this->store( 'lost' ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Files no record holds : 1 (4 B)' , $tester->getDisplay() ) ;
    }

    public function testThePruneIsADryRunWithoutYes() :void
    {
        $sha256 = $this->store( 'lost' ) ;

        touch( $this->directory . '/storage/' . hashPath( $sha256 ) , 1_700_000_000 ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true ] ) ) ;
        $this->assertStringContainsString( 'DRY-RUN' , $tester->getDisplay() ) ;
        $this->assertTrue( $this->storage->has( $sha256 ) ) ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--yes' => true ] ) ) ;
        $this->assertFalse( $this->storage->has( $sha256 ) ) ;
    }

    public function testTheCopiesHaveTheirRoomAndThePruneRemovesThoseNoOriginalAsksFor() :void
    {
        mkdir( $this->directory . '/copies' , 0700 , true ) ;

        $copies = new DiskStorage( $this->directory . '/copies' ) ;
        $file   = $this->directory . '/old.webp' ;
        $stale  = hash( 'sha256' , 'stale' ) ;

        file_put_contents( $file , 'old copy' ) ;

        $copies->put( $stale , $file ) ;

        $tester = $this->tester( copies : $copies ) ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--only' => 'copies' ] ) ) ;
        $this->assertMatchesRegularExpression( '/ ' . sprintf( MediasDoctorCommand::COPIES_LABEL , 'disk' ) . ' .* 1 +8 B /' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'Would be removed — copies no original asks for (DRY-RUN : --yes removes) : 1 (8 B)' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'disk · ' . $stale , $tester->getDisplay() ) ;
        $this->assertTrue( $copies->has( $stale ) ) ;

        $tester = $this->tester( copies : $copies ) ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--only' => 'copies' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'Removed — copies no original asks for : 1 (8 B)' , $tester->getDisplay() ) ;
        $this->assertFalse( $copies->has( $stale ) ) ;
    }

    public function testYesAloneRemovesNothing() :void
    {
        $sha256 = $this->store( 'lost' ) ;

        touch( $this->directory . '/storage/' . hashPath( $sha256 ) , 1_700_000_000 ) ;

        $this->tester()->execute( [ '--yes' => true ] ) ;

        $this->assertTrue( $this->storage->has( $sha256 ) ) ;
    }

    public function testVerifyReadsEveryFileAgain() :void
    {
        $this->record( '1' , $this->store( 'spring fair' ) , 11 ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--verify' => true ] ) ) ;
        $this->assertStringContainsString( 'Files that no longer give their hash : 0' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'every file was read again' , $tester->getDisplay() ) ;
    }

    public function testTheDoctorIsRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasDoctorCommand( 'command:medias:doctor' , ControllerContainer::create() , [] ) ;
    }

    public function testTheBrokenLinksAreCountedWithoutAFailure() :void
    {
        $tester = $this->tester( attacher : $this->attacher( $this->links() ) ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Broken links — their resource or their media is gone : 3' , $tester->getDisplay() ) ;
    }

    public function testWithoutTheLinksNothingIsSaidOfThem() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--only' => 'links' ] ) ) ;
        $this->assertStringNotContainsString( 'Broken links' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'the diagnosis has no links' , $tester->getDisplay() ) ;
    }

    public function testThePruneOfTheLinksOfATypeRemovesOnlyThem() :void
    {
        $links  = $this->links() ;
        $tester = $this->tester( attacher : $this->attacher( $links ) ) ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--only' => 'links' , '--type' => 'shops' ] ) ) ;
        $this->assertStringContainsString( 'DRY-RUN' , $tester->getDisplay() ) ;
        $this->assertCount( 4 , $links->edges ) ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--only' => 'links' , '--type' => 'shops' , '--yes' => true ] ) ) ;
        $this->assertSame( [ '0:medias/2' ] , $links->order( 'places/12' , 'photos' ) ) ;
        $this->assertSame( [ '0:medias/1' ] , $links->order( 'places/20' , 'photos' ) , 'a poster : another type' ) ;
    }

    public function testThePruneTouchesOnlyWhatItIsGiven() :void
    {
        $sha256 = $this->store( 'lost' ) ;

        touch( $this->directory . '/storage/' . hashPath( $sha256 ) , 1_700_000_000 ) ;

        $links  = $this->links() ;
        $tester = $this->tester( attacher : $this->attacher( $links ) ) ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--except' => 'files, copies' , '--yes' => true ] ) ) ;
        $this->assertTrue( $this->storage->has( $sha256 ) , 'the files are left out' ) ;
        $this->assertCount( 1 , $links->edges , 'the three broken links go' ) ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--only' => 'files' , '--yes' => true ] ) ) ;
        $this->assertFalse( $this->storage->has( $sha256 ) ) ;
    }

    public function testThePruneRefusesWhatItCannotRead() :void
    {
        $tester = $this->tester( attacher : $this->attacher( $this->links() ) ) ;

        $this->assertSame( 2 , $tester->execute( [ '--prune' => true , '--only' => 'links' , '--except' => 'files' ] ) ) ;
        $this->assertSame( 2 , $tester->execute( [ '--prune' => true , '--only' => 'files' , '--type' => 'shops' ] ) ) ;

        $tester = $this->tester( attacher : $this->attacher( $this->links() ) ) ;

        $this->assertSame( 2 , $tester->execute( [ '--prune' => true , '--only' => 'thumbnails' ] ) ) ;
        $this->assertStringContainsString( 'not thumbnails' , $tester->getDisplay() ) ;
    }

    public function testTheShareLinksThatOpenNothingAreCountedAndNoAlert() :void
    {
        $this->openLinks() ;
        $this->link() ;
        $this->link( 'media' , '100042' ) ;

        unset( $this->ends[ 'media' ]->documents[ '100042' ] ) ;

        $tester = $this->tester( shareLinks : $this->links ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Share links whose object or author is gone : 1' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '9002' , $tester->getDisplay() ) ;

        $without = $this->tester() ;

        $this->assertSame( 0 , $without->execute( [] ) ) ;
        $this->assertStringNotContainsString( 'Share links' , $without->getDisplay() ) ;
    }

    /**
     * The folders of the library, « Contracts » (100) closed.
     */
    private function closedFolder() :MediaFoldersModel
    {
        $folders = new MediaFoldersModel() ;
        $key     = $folders->add( 'Contracts' , 'posters' ) ;

        $folders->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::CLOSED => true , MediaProp::CLOSED_IN => $key ] ] ) ;

        return $folders ;
    }

    public function testAWrongMarkOfAClosedFolderIsNamedAndEndsOnAFailure() :void
    {
        $records = new MediaRecordsModel() ;
        $folders = new MediaFolders( $this->closedFolder() , $records ) ;

        $records->records[] = [ Schema::_KEY => '7042' , Schema::IS_PART_OF => '100' , MediaProp::ANCESTORS => [ '100' ] ] ;

        $tester = $this->tester( folders : $folders ) ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Media and folders whose path, or mark of a closed folder, is wrong : 1' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( "\n  7042\n" , $tester->getDisplay() ) ;

        $records->records[ 0 ][ MediaProp::CLOSED_IN ] = '100' ;

        $tester = $this->tester( folders : $folders ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Media and folders whose path, or mark of a closed folder, is wrong : 0' , $tester->getDisplay() ) ;
    }

    public function testAClosedFolderNobodyManagesIsNamedAndEndsOnAFailure() :void
    {
        $this->openLinks() ;

        $closed = new MediaClosedFolders( new MediaFolders( $this->closedFolder() , new MediaRecordsModel() ) , $this->shares , $this->catalogues ) ;
        $tester = $this->tester( closed : $closed ) ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Closed folders nobody manages any longer : 1' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '100 « Contracts »' , $tester->getDisplay() ) ;

        $this->enter( '73005' , folder : '100' ) ;

        $tester = $this->tester( closed : $closed ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Closed folders nobody manages any longer : 0' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'Contracts' , $tester->getDisplay() ) ;
    }

    /**
     * 22 media badly marked, 23 closed folders without a manager, 24 records of the trash without their day of purge.
     */
    public function testOnlyTheFirstKeysOfAListArePrinted() :void
    {
        $this->openLinks() ;

        $folders = new MediaFoldersModel() ;
        $records = new MediaRecordsModel() ;
        $sha256  = $this->store( 'spring fair' ) ;

        for ( $index = 1 ; $index <= 23 ; $index++ )
        {
            $key = $folders->add( sprintf( 'Contracts %02d' , $index ) , 'posters' ) ;

            $folders->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::CLOSED => true , MediaProp::CLOSED_IN => $key ] ] ) ;
        }

        for ( $index = 1 ; $index <= 22 ; $index++ )
        {
            $records->records[] = [ Schema::_KEY => (string) ( 7000 + $index ) , Schema::IS_PART_OF => '100' , MediaProp::ANCESTORS => [ '100' ] ] ;
        }

        for ( $index = 1 ; $index <= 24 ; $index++ )
        {
            $this->record( (string) ( 4000 + $index ) , $sha256 , 11 ) ;
            $this->model->records[ $index - 1 ][ MediaProp::TRASHED ] = '2027-01-01T00:00:00Z' ;
        }

        $tree   = new MediaFolders( $folders , $records ) ;
        $tester = $this->tester( folders : $tree , closed : new MediaClosedFolders( $tree , $this->shares , $this->catalogues ) ) ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertMatchesRegularExpression( '/ · 7020\n  … and 2 more\./' , $tester->getDisplay() ) ;
        $this->assertMatchesRegularExpression( '/ · 119 « Contracts 20 »\n  … and 3 more\./' , $tester->getDisplay() ) ;
        $this->assertMatchesRegularExpression( '/ · 4020\n  … and 4 more\./' , $tester->getDisplay() ) ;
    }

    /**
     * The shop 13 is gone, with a photo sent for it : the dry run tells what would become of the photo.
     */
    public function testThePruneOfTheLinksTellsWhatBecomesOfTheMediaSentForAResourceThatIsGone() :void
    {
        $links      = new MediaLinksModel() ;
        $records    = new MediaRecordsModel() ;
        $shops      = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;
        $catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 1048576 ) ] ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $shops ] ) , $catalogues ) ;
        $attacher   = new MediaAttacher( $links , $records , $properties , 'medias' ) ;
        $purger     = new MediaPurger( $catalogues , new Storages( [ 'disk' => $this->storage ] ) , $records , attacher : $attacher ) ;
        $releaser   = new MediaReleaser( $attacher , $properties , $records , $purger , $catalogues ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] , 'max' => 5 , 'onRemove' => 'trash' ] ) ;

        $records->records[] = [ Schema::_KEY => '1' , MediaProp::CATALOGUE => 'posters' , Schema::ENCODING_FORMAT => 'text/plain' , Schema::CONTENT_SIZE => 5 , MediaProp::TRASHED => null ] ;

        $attacher->attach( $shops , '13' , 'photos' , '1' , own : true ) ;

        $links->gone = [ 'places/13' ] ;
        $tester      = $this->tester( attacher : $attacher , releaser : $releaser ) ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--only' => 'links' ] ) ) ;
        $this->assertStringContainsString( '1 media would go to the trash, 0 would be erased' , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ) ;
        $this->assertNull( $records->find( '1' )[ MediaProp::TRASHED ] ?? null ) ;

        $tester = $this->tester( attacher : $attacher , releaser : $releaser ) ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--only' => 'links' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '1 media went to the trash, 0 were erased' , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ) ;
        $this->assertIsString( $records->find( '1' )[ MediaProp::TRASHED ] ?? null ) ;
    }

    /**
     * A rule changed on purpose : the media it no longer takes are told, and the diagnosis ends well. A property that is
     * missing is a failure : the task sends its alert.
     */
    public function testTheMediaTheirPropertyNoLongerTakesAreCountedAndAreNoFailure() :void
    {
        $links      = new MediaLinksModel() ;
        $model      = new MediaPropertiesModel() ;
        $catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 1048576 ) ] ) ;
        $resources  = new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' , fields : [ 'notices' => true ] ) ] ) ;
        $properties = new MediaProperties( $model , $resources , $catalogues ) ;
        $doctor     = new MediaPropertyDoctor( $properties , $resources , new MediaAttacher( $links , new MediaRecordsModel() , $properties , 'medias' ) , new MediaPropertyReview( $links , 'models:medias' , $catalogues ) ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'notices' , 'catalogues' => [ 'posters' ] , 'max' => 5 , 'maxBytes' => 10 ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'plan' , 'catalogues' => [ 'posters' ] ] ) ;

        foreach ( [ '1' => 5 , '2' => 50 ] as $key => $bytes )
        {
            $links->medias[ $key ] = [ '_key' => (string) $key , 'catalogue' => 'posters' , 'nature' => 'hosted' , 'encodingFormat' => 'text/plain' , 'contentSize' => $bytes ] ;
            $links->insert( [ Arango::DOC => [ '_from' => 'places/12' , '_to' => 'medias/' . $key , 'additionalType' => 'shops' , 'property' => 'notices' , 'position' => $key - 1 ] ] ) ;
        }

        $tester = $this->tester( propertyDoctor : $doctor ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Media their property no longer takes — they stay : 1' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'shops.notices · 1 of 2 — maxBytes 1' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'shops.plan' , $tester->getDisplay() , 'it refuses none' ) ;

        $model->documents = [] ;
        $links->edges     = [] ;

        $tester = $this->tester( propertyDoctor : $doctor ) ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'The property of media "shops.notices" is missing' , $tester->getDisplay() ) ;

        $without = $this->tester() ;

        $this->assertSame( 0 , $without->execute( [] ) ) ;
        $this->assertStringNotContainsString( 'Media their property' , $without->getDisplay() ) ;
    }
}
