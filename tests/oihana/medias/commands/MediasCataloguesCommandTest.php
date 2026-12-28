<?php

namespace tests\oihana\medias\commands ;

use InvalidArgumentException ;

use oihana\arango\models\Edges ;
use oihana\exceptions\http\Error409 ;
use oihana\files\storage\DiskStorage ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\commands\MediasCataloguesCommand ;
use oihana\medias\embeds\MediaEmbeds ;
use oihana\medias\embeds\Vimeo ;
use oihana\medias\embeds\YouTube ;
use oihana\medias\enums\MediaConfig ;
use oihana\medias\enums\MediaCopies ;
use oihana\medias\enums\MediaPhotoData ;
use oihana\medias\enums\MediaPhotoRule ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaPropertyField ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaTraceOutcome ;
use oihana\medias\MediaAttacher ;
use oihana\medias\MediaCatalogueDestroyer ;
use oihana\medias\MediaCatalogueProperties ;
use oihana\medias\MediaCatalogueRights ;
use oihana\medias\MediaCatalogues ;
use oihana\medias\MediaMover ;
use oihana\medias\MediaProperties ;
use oihana\medias\MediaPurger ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;
use oihana\medias\MediaTypes ;
use oihana\medias\Storages ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateManyModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\MockObject\Stub ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\medias\controllers\ControllerContainer ;
use tests\oihana\medias\MediaCatalogueRecordsModel ;
use tests\oihana\medias\MediaLinksModel ;
use tests\oihana\medias\MediaMoverModel ;
use tests\oihana\medias\MediaPropertiesModel ;
use tests\oihana\medias\MediaRecordsModel ;
use tests\oihana\medias\MediaRightsModel ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\enumerations\AuditActionType ;
use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\files\deleteDirectory ;
use function oihana\files\formatFileSize ;

/**
 * Tests of {@see MediasCataloguesCommand} : each action, the rights `create` gives, the trace it leaves ; a catalogue
 * emptied, destroyed, destroyed now ; the properties of media narrowed by a change.
 *
 * @package tests\oihana\medias\commands
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasCataloguesCommand::class )]
final class MediasCataloguesCommandTest extends TestCase
{
    use TraceAssertionTrait ,
        TraceJournalTrait   ;

    private MediaCatalogues $catalogues ;

    private string $directory ;

    private MediaPropertiesModel $model ;

    private MediaRightsModel $permissions ;

    private MediaPropertiesModel $properties ;

    private MediaCatalogueRecordsModel $records ;

    private MediaRecordsModel $media ;

    private MediaRecordsModel $folders ;

    /**
     * The edges written from a policy.
     *
     * @var list<string>
     */
    private array $policyEdges = [] ;

    /**
     * The edges written from a role.
     *
     * @var list<string>
     */
    private array $roleEdges = [] ;

    /**
     * The rows written in the audit.
     *
     * @var list<array<string, mixed>>
     */
    private array $traces = [] ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-catalogues-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory , 0700 , true ) ;

        $this->model       = new MediaPropertiesModel( MediaCatalogue::class ) ;
        $this->permissions = new MediaRightsModel() ;
        $this->properties  = new MediaPropertiesModel() ;
        $this->records     = new MediaCatalogueRecordsModel() ;
        $this->media       = new MediaRecordsModel() ;
        $this->folders     = new MediaRecordsModel() ;
        $this->catalogues  = new MediaCatalogues
        (
            $this->model ,
            $this->records ,
            new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ,
            new MediaCatalogueProperties( $this->properties , new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) )
        ) ;
        $this->traces      = [] ;
        $this->roleEdges   = [] ;
        $this->policyEdges = [] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Edges that keep what they write, refuse an edge already written, and lead back to the vertices they were written
     * from.
     *
     * @param list<string> $written
     */
    private function edges( array &$written ) :Edges&Stub
    {
        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' , 'deleteEdgeTo' , 'getInboundVertices' ] )->getStub() ;

        $edges->method( 'getInboundVertices' )->willReturnCallback( function( string $to ) use ( &$written ) :array
        {
            $vertices = [] ;

            foreach ( $written as $edge )
            {
                [ $from , $vertex ] = explode( ' → ' , $edge ) ;

                if ( $vertex === $to )
                {
                    $vertices[] = (object) [ Schema::_KEY => $from ] ;
                }
            }

            return $vertices ;
        }) ;

        $edges->method( 'insertEdge' )->willReturnCallback( function( string $from , string $to ) use ( &$written ) :?object
        {
            $edge = $from . ' → ' . $to ;

            if ( in_array( $edge , $written , true ) )
            {
                throw new Error409( 'An edge already exists.' ) ;
            }

            $written[] = $edge ;

            return (object) [] ;
        }) ;

        return $edges ;
    }

    /**
     * Runs the command, its traces kept in {@see self::$traces}.
     *
     * @param array<string, mixed> $input       The arguments and the options.
     * @param list<string>         $answers     What is typed in the terminal.
     * @param bool                 $interactive Whether the command runs in a terminal.
     * @param array<string, mixed> $init        More options of the command.
     */
    private function command( array $input , array $answers = [] , bool $interactive = true , array $init = [] ) :CommandTester
    {
        $audit = $this->journal( $this->traces ) ;

        $rights = new MediaCatalogueRights
        (
            $this->permissions ,
            new MediaRightsModel( [ [ Schema::_KEY => 'r1' , Schema::NAME => 'superadmin' ] ] ) ,
            new MediaRightsModel( [ [ Schema::_KEY => 'library_readers' , Schema::NAME => 'Library readers' ] ] ) ,
            $this->edges( $this->roleEdges ) ,
            $this->edges( $this->policyEdges ) ,
            '/medias' ,
            'medias'
        ) ;

        $tester = new CommandTester
        (
            new MediasCataloguesCommand
            (
                'command:medias:catalogues' ,
                ControllerContainer::create() ,
                [
                    MediasCataloguesCommand::CATALOGUES       => $this->catalogues ,
                    MediasCataloguesCommand::RIGHTS           => $rights ,
                    MediasCataloguesCommand::AUDIT_LOGS_MODEL => $audit ,
                    ...$init ,
                ]
            )
        ) ;

        $tester->setInputs( $answers ) ;
        $tester->execute( $input , [ 'interactive' => $interactive ] ) ;

        return $tester ;
    }

    /**
     * Makes the catalogue `posters`, of images.
     */
    private function posters() :void
    {
        $this->catalogues->create( 'posters' , [ MediaCatalogue::MIME_TYPES => [ 'image/*' ] , MediaCatalogue::MAX_BYTES => 1024 , MediaCatalogue::MAX_PIXELS => 1000000 , MediaCatalogue::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 320 ] ] ] ) ;
    }

    public function testATraceCarriesTheDateItIsRemoved() :void
    {
        $this->posters() ;

        $since = time() ;

        $this->command( [ 'action' => 'archive' , 'key' => 'posters' ] , init : [ MediasCataloguesCommand::PURGE_AFTER => 10 ] ) ;

        $this->assertTracesEndInTenDays( $this->traces , $since ) ;
    }

    public function testCreateMakesTheCatalogueAndGivesItsRights() :void
    {
        $tester = $this->command
        ([
            'action'           => 'create' ,
            'key'              => 'posters' ,
            '--types'          => [ 'image/webp,image/png' ] ,
            '--max-bytes'      => '1024' ,
            '--max-pixels'     => '1000000' ,
            '--public'         => 'true' ,
            '--alternate-name' => [ 'fr=Affiches' , 'en=Posters' ] ,
            '--size'           => [ 'thumb:160x160:cover' , 'medium:640' ] ,
            '--policy'         => [ 'library_readers' ] ,
        ]) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;

        $posters = $this->model->documents[ 'posters' ] ;

        $this->assertSame( [ 'image/webp' , 'image/png' ] , $posters[ MediaCatalogue::MIME_TYPES ] ) ;
        $this->assertSame( [ 'fr' => 'Affiches' , 'en' => 'Posters' ] , $posters[ Schema::ALTERNATE_NAME ] ) ;
        $this->assertTrue( $posters[ MediaCatalogue::PUBLIC ] ) ;
        $this->assertSame( [ 'thumb' , 'medium' ] , array_column( $posters[ MediaCatalogue::SIZES ] , 'name' ) ) ;
        $this->assertSame( 160 , $posters[ MediaCatalogue::SIZES ][ 0 ][ 'height' ] ) ;
        $this->assertNull( $posters[ Schema::AUTHOR ] ?? null , 'the console names no account : its trace keeps who ran it' ) ;

        $this->assertSame( [ 'medias:catalogue.posters' , 'medias:upload.posters' , 'medias:manage.posters' , 'medias:publish.posters' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;
        $this->assertCount( 4 , $this->roleEdges ) ;
        $this->assertCount( 4 , $this->policyEdges ) ;

        $this->assertSame( [ 'medias.catalogues.create' , 'medias.catalogues.grant' ] , array_column( $this->traces , 'event' ) ) ;
        $this->assertSame( AuditActionType::CREATE , $this->traces[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( 'medias' , $this->traces[ 0 ][ Oihana::RESOURCE ] ) ;
        $this->assertSame( 'posters' , $this->traces[ 0 ][ Oihana::RESOURCE_ID ] ) ;
    }

    public function testCreateRefusesAKeyAlreadyTakenOrAnUnknownPolicy() :void
    {
        $this->posters() ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'create' , 'key' => 'posters' , '--types' => [ 'text/plain' ] , '--max-bytes' => '100' ] )->getStatusCode() ) ;

        $tester = $this->command( [ 'action' => 'create' , 'key' => 'notes' , '--types' => [ 'text/plain' ] , '--max-bytes' => '100' , '--policy' => [ 'nobody' ] ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertArrayHasKey( 'notes' , $this->model->documents , 'the catalogue is made : grant gives its rights once the policy is there' ) ;
        $this->assertSame( [] , $this->permissions->documents ) ;
    }

    public function testGrantWritesTheMissingRightsOnly() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] )->getStatusCode() ) ;

        $again = $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] ) ;

        $this->assertSame( 0 , $again->getStatusCode() ) ;
        $this->assertStringNotContainsString( 'medias:publish.posters' , $again->getDisplay() , 'the rights it holds, not those it could' ) ;
        $this->assertCount( 3 , $this->permissions->documents , 'not public : no capability to publish' ) ;
        $this->assertCount( 3 , $this->roleEdges ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'grant' , 'key' => 'notes' ] )->getStatusCode() ) ;
    }

    public function testGrantGivesNoRightOfACatalogueThatCannotBeRead() :void
    {
        $this->model->documents[ 'broken' ] = self::broken() ;

        $tester = $this->command( [ 'action' => 'grant' , 'key' => 'broken' ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'The catalogue "broken" cannot be read : its rights are not given.' , self::display( $tester ) ) ;
        $this->assertSame( [] , $this->permissions->documents ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testACatalogueMadePublicReceivesTheCapabilityToPublishOnly() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] )->getStatusCode() ) ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'The capability that publishes is given to : superadmin.' , $tester->getDisplay() ) ;
        $this->assertContains( 'medias:publish.posters' , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;
        $this->assertCount( 4 , $this->roleEdges ) ;
        $this->assertContains( 'medias.catalogues.rights.publish' , array_column( $this->traces , 'event' ) ) ;

        $this->roleEdges = array_slice( $this->roleEdges , 0 , 3 ) ;

        $again = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] ) ;

        $this->assertSame( 0 , $again->getStatusCode() ) ;
        $this->assertStringContainsString( 'was public : no right changes' , $again->getDisplay() ) ;
        $this->assertCount( 3 , $this->roleEdges , 'the capability taken from the role by hand is not given back' ) ;
    }

    public function testACatalogueMadePublicGivesNothingToARoleThatDoesNotReadIt() :void
    {
        $this->posters() ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'the capability that publishes is given to none' , $tester->getDisplay() ) ;
        $this->assertSame( [ 'medias:publish.posters' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) , 'neither read, nor sent, nor managed : given back by none' ) ;
        $this->assertSame( [] , $this->roleEdges ) ;
    }

    /**
     * Another administrator destroys the catalogue while it is made public : the base has nothing left to write.
     */
    public function testACatalogueThatGoesWhileItIsMadePublicReceivesNoCapability() :void
    {
        $this->posters() ;

        $model = $this->createStubForIntersectionOfInterfaces( [ GetModel::class , InsertModel::class , ListModel::class , UpdateManyModel::class , UpdateModel::class ] ) ;

        $model->method( 'get' )->willReturnCallback( $this->model->get( ... ) ) ;
        $model->method( 'update' )->willReturn( null ) ;

        $this->catalogues = new MediaCatalogues( $model , $this->records , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ) ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'The catalogue "posters" cannot be read : the capability that publishes is not given.' , self::display( $tester ) ) ;
        $this->assertSame( [] , $this->permissions->documents ) ;
        $this->assertNotContains( 'medias.catalogues.rights.publish' , array_column( $this->traces , 'event' ) ) ;
    }

    public function testACatalogueMadeNotPublicLosesTheCapabilityToPublish() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] )->getStatusCode() ) ;
        $this->assertCount( 4 , $this->permissions->documents ) ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'false' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'medias:publish.posters' , $tester->getDisplay() ) ;
        $this->assertNotContains( 'medias:publish.posters' , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;
        $this->assertContains( 'medias.catalogues.rights.withdraw' , array_column( $this->traces , 'event' ) ) ;

        $again = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'false' ] ) ;

        $this->assertSame( 0 , $again->getStatusCode() ) ;
        $this->assertStringNotContainsString( 'withdrawn' , $again->getDisplay() , 'nothing left to take away : nothing said' ) ;
    }

    public function testAnImportThatMakesACatalogueNotPublicTakesAwayTheCapabilityToPublish() :void
    {
        $this->posters() ;

        $file = $this->directory . '/catalogues.json' ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'export' , 'key' => $file ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] )->getStatusCode() ) ;
        $this->assertCount( 4 , $this->permissions->documents ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'import' , 'key' => $file ] )->getStatusCode() ) ;
        $this->assertCount( 4 , $this->permissions->documents , 'without --yes : nothing' ) ;

        $tester = $this->command( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'posters · updated' , $tester->getDisplay() ) ;
        $this->assertNotContains( 'medias:publish.posters' , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;
        $this->assertCount( 3 , $this->permissions->documents , 'the other capabilities stay' ) ;
    }

    public function testChangeEmptiesAFieldWithAnEmptyValue() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--order' => '3' , '--max-total-bytes' => '4096' ] )->getStatusCode() ) ;
        $this->assertSame( 3 , $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--order' => '' ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ?? null ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--color' => '#F59E0B' ] )->getStatusCode() ) ;
        $this->assertSame( '#F59E0B' , $this->model->documents[ 'posters' ][ MediaCatalogue::COLOR ] ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--color' => 'orange' ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--color' => '' ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::COLOR ] ?? null ) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--max-bytes' => 'big' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--size' => [ 'thumb' ] ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'notes' , '--order' => '1' ] )->getStatusCode() ) ;
    }

    public function testChangeReadsWhatIsMadeOnTheSpot() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--capture' => [ 'voice:120' , 'video' , 'photo' ] ] )->getStatusCode() ) ;
        $this->assertSame
        (
            [ [ 'additionalType' => 'voice' , 'maxDuration' => 120 ] , [ 'additionalType' => 'video' , 'maxDuration' => 60 ] , [ 'additionalType' => 'photo' ] ] ,
            $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ]
        ) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--capture' => [ 'voice:long' ] ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--capture' => [ 'screen' ] ] )->getStatusCode() ) ;
        $this->assertCount( 3 , $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ] , 'a value refused changes nothing' ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--capture' => [ '' ] ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ] ) ;
    }

    public function testChangeReadsTheImagesKeptInAnotherType() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--types' => [ 'image/webp' ] , '--convert' => [ 'image/png=image/webp:lossless' , 'image/jpeg=image/webp:90' , 'image/bmp=image/webp' ] ] )->getStatusCode() ) ;

        $expected =
        [
            [ 'from' => 'image/png'  , 'to' => 'image/webp' , 'lossless' => true ] ,
            [ 'from' => 'image/jpeg' , 'to' => 'image/webp' , 'lossless' => false , 'quality' => 90 ] ,
            [ 'from' => 'image/bmp'  , 'to' => 'image/webp' , 'lossless' => false , 'quality' => 80 ] ,
        ] ;

        $this->assertSame( $expected , $this->model->documents[ 'posters' ][ MediaCatalogue::CONVERSIONS ] ) ;
        $this->assertStringContainsString( 'image/webp, image/png → image/webp' , $this->command( [ 'action' => 'list' ] )->getDisplay() ) ;

        foreach ( [ 'image/png' , 'image/png=image/webp:best' , 'image/png=image/webp:0' , 'image/png=image/gif' ] as $value )
        {
            $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--convert' => [ $value ] ] )->getStatusCode() , $value ) ;
        }

        $this->assertSame( $expected , $this->model->documents[ 'posters' ][ MediaCatalogue::CONVERSIONS ] , 'a value refused changes nothing' ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--convert' => [ '' ] ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::CONVERSIONS ] ) ;
    }

    public function testChangeReadsALabelInOneTextAndEmptiesIt() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--alternate-name' => [ 'Affiches' ] ] )->getStatusCode() ) ;
        $this->assertSame( 'Affiches' , $this->model->documents[ 'posters' ][ Schema::ALTERNATE_NAME ] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--alternate-name' => [ '' ] ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ Schema::ALTERNATE_NAME ] ) ;
    }

    public function testChangeReadsWhatIsKeptOfThePhotos() :void
    {
        $this->posters() ;

        $rules = [ MediaPhotoData::AUTHOR => MediaPhotoRule::DROP , MediaPhotoData::LOCATION => MediaPhotoRule::KEEP ] ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--photo-data' => [ 'author=drop' , 'location=keep' ] ] )->getStatusCode() ) ;
        $this->assertSame( $rules , $this->model->documents[ 'posters' ][ MediaCatalogue::PHOTO_DATA ] ) ;

        foreach ( [ 'author' , '=drop' ] as $value )
        {
            $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--photo-data' => [ $value ] ] ) ;

            $this->assertSame( 1 , $tester->getStatusCode() ) ;
            $this->assertStringContainsString( sprintf( 'The option --photo-data is <name>=<value> here, "%s" given.' , $value ) , self::display( $tester ) ) ;
        }

        $this->assertSame( $rules , $this->model->documents[ 'posters' ][ MediaCatalogue::PHOTO_DATA ] , 'a value refused changes nothing' ) ;
    }

    public function testChangeEmptiesTheSizesOfTheCopies() :void
    {
        $this->posters() ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--size' => [ '' ] , '--copies' => MediaCopies::NONE ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->documents[ 'posters' ][ MediaCatalogue::SIZES ] ?? [] ) ;
        $this->assertSame( MediaCopies::NONE , $this->model->documents[ 'posters' ][ MediaCatalogue::COPIES ] ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function actions() :array
    {
        return
        [
            'archive' => [ [ 'action' => 'archive' ] ] ,
            'destroy' => [ [ 'action' => 'destroy' ] ] ,
            'protect' => [ [ 'action' => 'protect' , 'value' => 'true' ] ] ,
            'restore' => [ [ 'action' => 'restore' ] ] ,
            'system'  => [ [ 'action' => 'system' , 'value' => 'true' ] ] ,
            'trash'   => [ [ 'action' => 'trash' , '--yes' => true ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider( 'actions' )]
    public function testAnActionOnACatalogueThatIsNotThereFails( array $input ) :void
    {
        $this->notes() ;

        $tester = $this->command( [ ...$input , 'key' => 'flyers' ] , [ 'flyers' ] , init : $this->destroying() ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'No catalogue has the key "flyers".' , self::display( $tester ) ) ;
        $this->assertSame( [ 'notes' ] , array_keys( $this->model->documents ) ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testWithoutTheJournalTheChangeIsDoneAllTheSame() :void
    {
        $this->posters() ;

        $tester = $this->command( [ 'action' => 'archive' , 'key' => 'posters' ] , init : [ MediasCataloguesCommand::AUDIT_LOGS_MODEL => null ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertFalse( $this->model->documents[ 'posters' ][ Schema::ACTIVE ] ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testTheFlagsAndTheState() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'protect' , 'key' => 'posters' , 'value' => 'true' ] )->getStatusCode() ) ;
        $this->assertTrue( $this->model->documents[ 'posters' ][ MediaCatalogue::PROTECTED ] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'archive' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertFalse( $this->model->documents[ 'posters' ][ Schema::ACTIVE ] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'restore' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertTrue( $this->model->documents[ 'posters' ][ Schema::ACTIVE ] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'system' , 'key' => 'posters' , 'value' => 'true' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'archive' , 'key' => 'posters' ] )->getStatusCode() , 'a system catalogue is never archived' ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'protect' , 'key' => 'posters' , 'value' => 'yes' ] )->getStatusCode() ) ;

        $this->assertSame( [ 'medias.catalogues.protect' , 'medias.catalogues.archive' , 'medias.catalogues.restore' , 'medias.catalogues.system' ] , array_column( $this->traces , 'event' ) ) ;
    }

    public function testTypesShowsTheTypesOfFileAndWhatTheInstanceKeeps() :void
    {
        $tester = $this->command( [ 'action' => 'types' ] , init :
        [
            MediasCataloguesCommand::TYPES => MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'image/*' , 'text/html' ] ] , [ 'JPEG' ] ) ,
        ]) ;

        $display = preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertMatchesRegularExpression( '# image/jpeg image jpeg, jpg yes yes yes #' , $display ) ;
        $this->assertMatchesRegularExpression( '# image/heic image heic yes NO yes #' , $display ) ;
        $this->assertMatchesRegularExpression( '# application/pdf document pdf no yes no #' , $display ) ;
        $this->assertStringContainsString( 'image/* covers' , $display ) ;
        $this->assertStringContainsString( 'text/html' , $display , 'what the configuration could not give' ) ;
    }

    public function testCreateRefusesATypeTheMediaLibraryDoesNotTake() :void
    {
        $tester = $this->command( [ 'action' => 'create' , 'key' => 'notes' , '--types' => [ 'text/html' ] , '--max-bytes' => '100' ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'text/html' , $tester->getDisplay() ) ;
        $this->assertNull( $this->catalogues->find( 'notes' ) ) ;
    }

    public function testListShowsEachCatalogue() :void
    {
        $this->posters() ;
        $this->catalogues->archive( 'posters' ) ;

        $tester = $this->command( [ 'action' => 'list' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'posters' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'archived' , $tester->getDisplay() ) ;
    }

    public function testListSaysThereIsNoCatalogue() :void
    {
        $tester = $this->command( [ 'action' => 'list' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'No catalogue.' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'Unadmitted' , $tester->getDisplay() , 'no table without a row' ) ;
    }

    public function testListTellsWhyACatalogueCannotBeReadAndShowsTheOthers() :void
    {
        $this->posters() ;

        $this->model->documents[ 'broken' ] = self::broken() ;

        $tester = $this->command( [ 'action' => 'list' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'broken : The largest file of the catalogue "broken" must be a number of bytes.' , self::display( $tester ) ) ;
        $this->assertMatchesRegularExpression( '/ posters .* active /' , $tester->getDisplay() ) ;
    }

    public function testListCountsTheMediaApartFromTheTrash() :void
    {
        $this->posters() ;

        $this->records->counts     = [ 'posters' => 7 ] ;
        $this->records->trash      = [ 'posters' => 3 ] ;
        $this->records->bytes      = [ 'posters' => 31457280 ] ;
        $this->records->trashBytes = [ 'posters' => 9437184 ] ;

        $display = $this->command( [ 'action' => 'list' ] )->getDisplay() ;

        $this->assertStringContainsString( 'Media' , $display ) ;
        $this->assertStringContainsString( 'Trash' , $display ) ;
        $this->assertStringNotContainsString( 'Records' , $display ) ;
        $this->assertMatchesRegularExpression( '/posters .*\s7\s+.*\s3 \(' . preg_quote( formatFileSize( 9437184 ) , '/' ) . '\)/' , $display ) ;
    }

    public function testListCountsTheMediaItsTypesNoLongerTake() :void
    {
        $this->posters() ;

        $this->records->formats =
        [
            [ 'posters' , 'image/webp' , false , 2 ] ,
            [ 'posters' , 'video/mp4'  , false , 7 ] ,
        ] ;

        $display = $this->command( [ 'action' => 'list' ] )->getDisplay() ;

        $this->assertStringContainsString( 'Unadmitted' , $display ) ;
        $this->assertMatchesRegularExpression( '/posters .*\s7\s/' , $display ) ;
    }

    public function testListNamesACatalogueOfImagesWithoutTheSizesOfItsCopies() :void
    {
        $this->posters() ;

        $display = $this->command( [ 'action' => 'list' ] )->getDisplay() ;

        $this->assertStringNotContainsString( MediasCataloguesCommand::NO_COPIES , $display , 'posters names its sizes' ) ;

        $this->model->documents[ 'posters' ][ MediaCatalogue::SIZES ] = [] ;

        $display = preg_replace( '/\s+/' , ' ' , $this->command( [ 'action' => 'list' ] )->getDisplay() ) ;

        $this->assertStringContainsString( MediasCataloguesCommand::NO_COPIES , $display ) ;
        $this->assertStringContainsString( 'posters takes images without the sizes of their copies' , $display ) ;
        $this->assertStringContainsString( '--copies none' , $display ) ;
    }

    public function testCreateRefusesACatalogueOfImagesWithoutTheSizesOfItsCopies() :void
    {
        $tester = $this->command
        ([
            'action'       => 'create' ,
            'key'          => 'logos' ,
            '--types'      => [ 'image/png' ] ,
            '--max-bytes'  => '1024' ,
            '--max-pixels' => '1000000' ,
        ]) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'sizes of their copies' , preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ) ;
        $this->assertArrayNotHasKey( 'logos' , $this->model->documents ) ;
    }

    public function testExportThenImport() :void
    {
        $this->posters() ;

        $file = $this->directory . '/catalogues.json' ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'export' , 'key' => $file ] )->getStatusCode() ) ;

        $this->model->documents = [] ;

        $tester = $this->command( [ 'action' => 'import' , 'key' => $file ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'DRY-RUN' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->documents ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] )->getStatusCode() ) ;
        $this->assertArrayHasKey( 'posters' , $this->model->documents ) ;
        $this->assertSame( [ 'medias.catalogues.import' ] , array_column( $this->traces , 'event' ) ) ;
    }

    public function testTheExportIsPrintedWithoutAFile() :void
    {
        $this->posters() ;

        $tester  = $this->command( [ 'action' => 'export' ] ) ;
        $printed = json_decode( $tester->getDisplay() , true ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertIsArray( $printed , 'the JSON alone, without a title' ) ;
        $this->assertSame( [ 'posters' ] , array_column( $printed , Schema::_KEY ) ) ;
        $this->assertSame( 1024 , $printed[ 0 ][ MediaCatalogue::MAX_BYTES ] ) ;
    }

    public function testImportReadsTheBlocksOfASeed() :void
    {
        $file = $this->directory . '/seed.toml' ;

        file_put_contents( $file , "[medias]\n\n[[medias.catalogues]]\nkey = \"notes\"\nname = \"Notes\"\nmimeTypes = [ \"text/plain\" ]\nmaxBytes = 100\n" ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] )->getStatusCode() ) ;
        $this->assertSame( 100 , $this->model->documents[ 'notes' ][ MediaCatalogue::MAX_BYTES ] ) ;
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function files() :array
    {
        return
        [
            'a seed without the catalogues'   => [ 'seed.toml'       , "[medias]\nminFreeBytes = 1000\n"       , 'holds no [[medias.catalogues]] blocks.' ] ,
            'a seed whose blocks are a table' => [ 'seed.toml'       , "[medias.catalogues]\nkey = \"notes\"\n" , 'holds no [[medias.catalogues]] blocks.' ] ,
            'a JSON that is one catalogue'    => [ 'catalogues.json' , '{ "_key" : "notes" }'                  , 'must hold a list of catalogues.' ] ,
            'a JSON that is a text'           => [ 'catalogues.json' , '"notes"'                               , 'must hold a list of catalogues.' ] ,
        ] ;
    }

    #[DataProvider( 'files' )]
    public function testImportRefusesAFileThatHoldsNoListOfCatalogues( string $name , string $content , string $why ) :void
    {
        $file = $this->directory . '/' . $name ;

        file_put_contents( $file , $content ) ;

        $tester = $this->command( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( $why , self::display( $tester ) ) ;
        $this->assertSame( [] , $this->model->documents ) ;
    }

    public function testAnUnknownActionFails() :void
    {
        $this->assertSame( 1 , $this->command( [ 'action' => 'explode' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' ] )->getStatusCode() ) ;
    }

    public function testTheCommandNeedsItsCatalogues() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasCataloguesCommand( 'command:medias:catalogues' , ControllerContainer::create() , [] ) ;
    }

    public function testTheCommandNeedsTheRightsOfTheCatalogues() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'needs the rights of a catalogue' ) ;

        new MediasCataloguesCommand( 'command:medias:catalogues' , ControllerContainer::create() , [ MediasCataloguesCommand::CATALOGUES => $this->catalogues ] ) ;
    }

    /**
     * A catalogue of the base that cannot be read : it does not say the largest file it takes.
     *
     * @return array<string, mixed>
     */
    private static function broken() :array
    {
        return [ Schema::_KEY => 'broken' , Schema::NAME => 'Broken' , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] ] ;
    }

    /**
     * The options that empty and destroy a catalogue : the destroyer, the directory of the backups.
     *
     * @return array<string, mixed>
     */
    private function destroying( ?MediaAttacher $attacher = null ) :array
    {
        $rights = new MediaCatalogueRights
        (
            $this->permissions ,
            new MediaRightsModel( [ [ Schema::_KEY => 'r1' , Schema::NAME => 'superadmin' ] ] ) ,
            new MediaRightsModel() ,
            $this->edges( $this->roleEdges ) ,
            $this->edges( $this->policyEdges ) ,
            '/medias' ,
            'medias'
        ) ;

        return
        [
            MediasCataloguesCommand::BACKUPS   => $this->directory . '/backups' ,
            MediasCataloguesCommand::DESTROYER => new MediaCatalogueDestroyer
            (
                $this->catalogues ,
                $this->model ,
                $this->media ,
                $this->folders ,
                $rights ,
                null ,
                new MediaPurger( new Catalogues( [] ) , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) , $this->media ) ,
                $attacher
            ) ,
        ] ;
    }

    /**
     * Makes the catalogue `notes`, holding two media, one of them in the trash.
     */
    private function notes() :void
    {
        $this->catalogues->create( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;

        $this->media->records =
        [
            [ Schema::_KEY => 'm1' , MediaProp::CATALOGUE => 'notes' , Schema::NAME => 'a.txt' ] ,
            [ Schema::_KEY => 'm2' , MediaProp::CATALOGUE => 'notes' , Schema::NAME => 'b.txt' , MediaProp::TRASHED => '2026-12-01T10:00:00+01:00' ] ,
        ] ;

        $this->records->counts = [ 'notes' => 1 ] ;
        $this->records->trash  = [ 'notes' => 1 ] ;
    }

    public function testTrashTellsThenSendsTheMediaOnceTheKeyIsTypedAgain() :void
    {
        $this->notes() ;

        $tester = $this->command( [ 'action' => 'trash' , 'key' => 'notes' ] , init : $this->destroying() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 media of the catalogue "notes" would go to the trash' , $tester->getDisplay() ) ;
        $this->assertArrayNotHasKey( MediaProp::TRASHED , $this->media->find( 'm1' ) ?? [] ) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'trash' , 'key' => 'notes' , '--yes' => true ] , [ 'posters' ] , init : $this->destroying() )->getStatusCode() , 'another key typed' ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'trash' , 'key' => 'notes' , '--yes' => true ] , interactive : false , init : $this->destroying() )->getStatusCode() , 'no terminal' ) ;
        $this->assertArrayNotHasKey( MediaProp::TRASHED , $this->media->find( 'm1' ) ?? [] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'trash' , 'key' => 'notes' , '--yes' => true ] , [ 'notes' ] , init : $this->destroying() )->getStatusCode() ) ;
        $this->assertNotNull( $this->media->find( 'm1' )[ MediaProp::TRASHED ] ?? null ) ;
        $this->assertNull( $this->media->find( 'm1' )[ MediaProp::TRASHED_BY ] ?? null , 'the console names no account' ) ;
        $this->assertFalse( $this->model->documents[ 'notes' ][ Schema::ACTIVE ] ) ;
        $this->assertSame( [ 'medias.catalogues.trash' ] , array_column( $this->traces , 'event' ) ) ;
        $this->assertSame( 1 , $this->traces[ 0 ][ Schema::RESULT ]->media ) ;
        $this->assertSame( MediaTraceOutcome::SUCCESS , $this->traces[ 0 ][ Oihana::OUTCOME ] ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, array{int, bool, bool}}>
     */
    public static function long() :array
    {
        return
        [
            'trash'         => [ [ 'action' => 'trash'   ]                   , [ 2 , true  , true  ] ] ,
            'destroy --now' => [ [ 'action' => 'destroy' , '--now' => true ] , [ 0 , false , false ] ] ,
        ] ;
    }

    /**
     * The trace is there before the first media leaves : a change cut on the way leaves it.
     *
     * @param array<string, mixed>   $input The action.
     * @param array{int, bool, bool} $after The media there, whether the first is in the trash, whether the catalogue is there.
     */
    #[DataProvider( 'long' )]
    public function testALongChangeOpensItsTraceBeforeTheFirstMedia( array $input , array $after ) :void
    {
        $this->notes() ;

        $seen  = [] ;
        $state = fn() :array => [ count( $this->media->records ) , isset( $this->media->find( 'm1' )[ MediaProp::TRASHED ] ) , isset( $this->model->documents[ 'notes' ] ) ] ;
        $init  = [ ...$this->destroying() , MediasCataloguesCommand::AUDIT_LOGS_MODEL => $this->witness( $state , $seen ) ] ;

        $this->assertSame( 0 , $this->command( [ ...$input , 'key' => 'notes' , '--yes' => true ] , [ 'notes' ] , init : $init )->getStatusCode() ) ;
        $this->assertSame( [ [ 2 , false , true ] ] , $seen ) ;
        $this->assertSame( $after , $state() ) ;
    }

    public function testMoveTellsThenMovesTheMediaTheTargetTakes() :void
    {
        $this->notes() ;

        $this->media->records[] = [ Schema::_KEY => 'm3' , MediaProp::CATALOGUE => 'notes' , Schema::NAME => 'c.png' , Schema::ENCODING_FORMAT => 'image/png' , Schema::CONTENT_SIZE => 10 , Schema::SHA256 => 'c3' ] ;
        $this->media->records[ 0 ] += [ Schema::ENCODING_FORMAT => 'text/plain' , Schema::CONTENT_SIZE => 10 , Schema::SHA256 => 'a1' ] ;

        $init =
        [
            MediasCataloguesCommand::MOVER => new MediaMover
            (
                new Catalogues
                ([
                    new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 100 ) ,
                    new Catalogue( 'memos' , 'Memos' , [ 'text/plain' ] , 100 ) ,
                ]) ,
                new MediaMoverModel( $this->media )
            ) ,
        ] ;

        $tester = $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' ] , init : $init ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 media of the catalogue "notes" would move to "memos" ; 1 would be refused.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( MediaRejection::TYPE_NOT_ALLOWED , $tester->getDisplay() ) ;
        $this->assertSame( 'notes' , $this->media->find( 'm1' )[ MediaProp::CATALOGUE ] ?? null ) ;

        $tester = $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' , '--types' => [ 'text/plain' ] , '--yes' => true ] , init : $init ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertSame( 'memos' , $this->media->find( 'm1' )[ MediaProp::CATALOGUE ] ?? null ) ;
        $this->assertSame( 'notes' , $this->media->find( 'm2' )[ MediaProp::CATALOGUE ] ?? null , 'the trash stays' ) ;
        $this->assertSame( 'notes' , $this->media->find( 'm3' )[ MediaProp::CATALOGUE ] ?? null , 'another type' ) ;
        $this->assertSame( [ 'medias.catalogues.move' ] , array_column( $this->traces , 'event' ) ) ;
        $this->assertSame( 'm1' , $this->traces[ 0 ][ Oihana::RESOURCE_ID ] ) ;
    }

    public function testMoveNeedsTheMoverAndTheTarget() :void
    {
        $this->notes() ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' ] )->getStatusCode() , 'no mover' ) ;

        $init = [ MediasCataloguesCommand::MOVER => new MediaMover( new Catalogues( [] ) , new MediaMoverModel( $this->media ) ) ] ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'move' , 'key' => 'notes' ] , init : $init )->getStatusCode() , 'no target' ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'move' , 'key' => 'drafts' , '--to' => 'memos' ] , init : $init )->getStatusCode() , 'no source' ) ;
    }

    public function testDestroyRemovesAnEmptyCatalogueOnly() :void
    {
        $this->notes() ;

        $tester = $this->command( [ 'action' => 'destroy' , 'key' => 'notes' ] , init : $this->destroying() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'holds 2 media' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'is not destroyed' , $tester->getDisplay() ) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--yes' => true ] , [ 'notes' ] , init : $this->destroying() )->getStatusCode() , 'it holds media' ) ;
        $this->assertArrayHasKey( 'notes' , $this->model->documents ) ;

        $this->media->records = [] ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--yes' => true ] , [ 'notes' ] , init : $this->destroying() )->getStatusCode() ) ;
        $this->assertArrayNotHasKey( 'notes' , $this->model->documents ) ;
        $this->assertSame( [ 'medias.catalogues.destroy' , 'medias.catalogues.destroy' ] , array_column( $this->traces , 'event' ) ) ;
        $this->assertSame( [ MediaTraceOutcome::FAILURE , MediaTraceOutcome::SUCCESS ] , array_column( $this->traces , Oihana::OUTCOME ) , 'the one refused, then the other' ) ;
        $this->assertStringContainsString( 'notes' , $this->traces[ 0 ][ 'errorMessage' ] ?? '' ) ;
        $this->assertNull( $this->traces[ 0 ][ Schema::RESULT ] ) ;
        $this->assertSame( AuditActionType::DELETE , $this->traces[ 1 ][ Schema::ADDITIONAL_TYPE ] ) ;
    }

    public function testDestroyAsksForTheKeyAgain() :void
    {
        $this->notes() ;

        $this->media->records = [] ;

        $tester = $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--yes' => true ] , [ 'posters' ] , init : $this->destroying() ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'The key typed is not the one of the catalogue : nothing is done.' , self::display( $tester ) ) ;
        $this->assertArrayHasKey( 'notes' , $this->model->documents ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function moments() :array
    {
        return
        [
            'once it is empty' => [ false ] ,
            'now'              => [ true ] ,
        ] ;
    }

    /**
     * Another administrator destroys the catalogue between the moment it is read and the moment it goes.
     */
    #[DataProvider( 'moments' )]
    public function testDestroyTellsThatTheCatalogueWentMeanwhile( bool $now ) :void
    {
        $this->notes() ;

        $medias = $this->createStub( ListModel::class ) ;

        $medias->method( 'list' )->willReturnCallback( function() :array
        {
            $this->model->documents = [] ;
            return [] ;
        }) ;

        $this->catalogues = new MediaCatalogues( $this->model , $medias , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ) ;

        $tester = $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--now' => $now , '--yes' => true ] , [ 'notes' ] , init : $this->destroying() ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'No catalogue has the key "notes".' , self::display( $tester ) ) ;
        $this->assertCount( 2 , $this->media->records , 'nothing is purged' ) ;
        $this->assertDirectoryDoesNotExist( $this->directory . '/backups' ) ;
        $this->assertSame( [ [ MediaTraceOutcome::FAILURE , null ] ] , array_map( static fn( array $trace ) :array => [ $trace[ Oihana::OUTCOME ] , $trace[ Schema::RESULT ] ] , $this->traces ) ) ;
    }

    public function testDestroyNowTellsWhereTheMediaWouldBeWritten() :void
    {
        $this->notes() ;

        $file   = $this->directory . '/notes.json' ;
        $tester = $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--now' => true , '--backup' => $file ] , init : $this->destroying() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'holds 2 media' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( sprintf( 'They would be written in %s, then purged' , $file ) , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'is not destroyed' , $tester->getDisplay() ) ;
        $this->assertFileDoesNotExist( $file ) ;
        $this->assertArrayHasKey( 'notes' , $this->model->documents ) ;
        $this->assertCount( 2 , $this->media->records ) ;
    }

    public function testDestroyNowExportsInTheBackupsThenPurges() :void
    {
        $this->notes() ;

        $tester = $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--now' => true , '--yes' => true ] , [ 'notes' ] , init : $this->destroying() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertArrayNotHasKey( 'notes' , $this->model->documents ) ;
        $this->assertSame( [] , $this->media->records ) ;

        $files = glob( $this->directory . '/backups/medias-catalogue-notes-*.json' ) ;

        $this->assertCount( 1 , (array) $files ) ;
        $this->assertSame( 2 , $this->traces[ 0 ][ Schema::RESULT ]->media ) ;
    }

    public function testDestroyNowNeedsAFileToWriteIn() :void
    {
        $this->notes() ;

        $init = [ ...$this->destroying() , MediasCataloguesCommand::BACKUPS => null ] ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--now' => true , '--yes' => true ] , [ 'notes' ] , init : $init )->getStatusCode() ) ;
        $this->assertArrayHasKey( 'notes' , $this->model->documents ) ;

        $file = $this->directory . '/notes.json' ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--now' => true , '--backup' => $file , '--yes' => true ] , [ 'notes' ] , init : $init )->getStatusCode() ) ;
        $this->assertFileExists( $file ) ;
    }

    public function testTrashAndDestroyNeedTheDestroyer() :void
    {
        $this->notes() ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'trash' , 'key' => 'notes' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'destroy' , 'key' => 'notes' ] )->getStatusCode() ) ;
    }

    public function testChangeNarrowsThePropertiesWhenAsked() :void
    {
        $this->notes() ;

        $this->properties->insert
        ([
            'doc' =>
            [
                Schema::_KEY                   => 'shops.note' ,
                MediaPropertyField::RESOURCE   => 'shops' ,
                MediaPropertyField::NAME       => 'note' ,
                MediaPropertyField::CATALOGUES => [ 'notes' ] ,
                MediaPropertyField::MAX_BYTES  => 100 ,
            ] ,
        ]) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'notes' , '--max-bytes' => '50' ] )->getStatusCode() , 'refused' ) ;
        $this->assertSame( 100 , $this->model->documents[ 'notes' ][ MediaCatalogue::MAX_BYTES ] ) ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'notes' , '--max-bytes' => '50' , '--narrow-properties' => true ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '"shops.note" is narrowed' , $tester->getDisplay() ) ;
        $this->assertSame( 50 , $this->properties->documents[ 'shops.note' ][ MediaPropertyField::MAX_BYTES ] ) ;
        $this->assertSame( [ 'medias.catalogues.change' , 'medias.catalogues.properties.narrow' ] , array_column( $this->traces , 'event' ) ) ;
        $this->assertSame( 'shops.note' , $this->traces[ 1 ][ Oihana::RESOURCE_ID ] ) ;
    }

    /**
     * The catalogues of an instance, as its definition gives them : `notes`, a system catalogue, and `posters`.
     *
     * @return array<string, mixed>
     */
    private static function defaults() :array
    {
        return
        [
            MediasCataloguesCommand::DEFAULT_CATALOGUES =>
            [
                [ Schema::_KEY => 'notes'   , Schema::ALTERNATE_NAME => [ 'fr' => 'Notes' , 'en' => 'Notes' ] , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , MediaCatalogue::SYSTEM => true ] ,
                [ Schema::_KEY => 'posters' , MediaCatalogue::MIME_TYPES => [ 'image/*' ] , MediaCatalogue::MAX_BYTES => 1024 , MediaCatalogue::MAX_PIXELS => 1000000 , MediaCatalogue::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 320 ] ] ] ,
            ] ,
        ] ;
    }

    public function testInitMakesTheCataloguesOfTheInstanceWithTheirFlagsAndTheirRights() :void
    {
        $tester = $this->command( [ 'action' => 'init' ] , init : self::defaults() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;

        $notes = $this->model->documents[ 'notes' ] ;

        $this->assertSame( 'notes' , $notes[ Schema::NAME ] , 'its name : its key' ) ;
        $this->assertSame( [ 'fr' => 'Notes' , 'en' => 'Notes' ] , $notes[ Schema::ALTERNATE_NAME ] ) ;
        $this->assertTrue( $notes[ MediaCatalogue::SYSTEM ] ) ;
        $this->assertFalse( $this->model->documents[ 'posters' ][ MediaCatalogue::SYSTEM ] ) ;
        $this->assertCount( 6 , $this->permissions->documents , 'three capabilities each : neither is public' ) ;
        $this->assertSame( [ 'medias.catalogues.init' , 'medias.catalogues.grant' , 'medias.catalogues.init' , 'medias.catalogues.grant' ] , array_column( $this->traces , 'event' ) ) ;
    }

    public function testInitNeverTouchesACatalogueAlreadyThere() :void
    {
        $this->catalogues->create( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 50 ] ) ;

        $tester = $this->command( [ 'action' => 'init' ] , init : self::defaults() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( '"notes" is already there' , $tester->getDisplay() ) ;
        $this->assertSame( 50 , $this->model->documents[ 'notes' ][ MediaCatalogue::MAX_BYTES ] ) ;
        $this->assertFalse( $this->model->documents[ 'notes' ][ MediaCatalogue::SYSTEM ] ) ;
        $this->assertArrayHasKey( 'posters' , $this->model->documents ) ;

        $this->traces = [] ;

        $tester = $this->command( [ 'action' => 'init' ] , init : self::defaults() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'nothing changes' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->traces , 'a second pass writes nothing' ) ;
    }

    public function testInitLeavesOutWhatIsNotACatalogueWithItsKey() :void
    {
        $defaults = self::defaults() ;
        $broken   = [ 'notes' , [ Schema::NAME => 'Without a key' ] , [ Schema::_KEY => 7 ] ] ;

        $tester = $this->command( [ 'action' => 'init' ] , init : [ MediasCataloguesCommand::DEFAULT_CATALOGUES => $broken ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'declares no catalogue of its own' , self::display( $tester ) ) ;

        $defaults[ MediasCataloguesCommand::DEFAULT_CATALOGUES ] = [ ...$broken , ...$defaults[ MediasCataloguesCommand::DEFAULT_CATALOGUES ] ] ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'init' ] , init : $defaults )->getStatusCode() ) ;
        $this->assertSame( [ 'notes' , 'posters' ] , array_keys( $this->model->documents ) ) ;
    }

    public function testInitWritesNothingWhenACatalogueCannotBeUsed() :void
    {
        $defaults = self::defaults() ;

        $defaults[ MediasCataloguesCommand::DEFAULT_CATALOGUES ][ 1 ][ MediaCatalogue::MAX_PIXELS ] = null ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'init' ] , init : $defaults )->getStatusCode() ) ;
        $this->assertSame( [] , $this->model->documents , 'posters takes images without maxPixels : neither is written' ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'init' ] )->getStatusCode() , 'no catalogue declared' ) ;
    }

    public function testChangeReadsTheSitesAndListShowsThem() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--embeds' => [ 'youtube,vimeo' ] ] )->getStatusCode() ) ;
        $this->assertSame( [ YouTube::NAME , Vimeo::NAME ] , $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] ) ;
        $this->assertStringContainsString( 'youtube, vimeo' , $this->command( [ 'action' => 'list' ] )->getDisplay() ) ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--embeds' => [ 'elsewhere' ] ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'elsewhere' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] , 'a value refused changes nothing' ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--embeds' => [ '' ] ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] ) ;
    }

    public function testTypesShowsTheSitesAndWhatTheInstanceKeeps() :void
    {
        $tester = $this->command( [ 'action' => 'types' ] , init :
        [
            MediasCataloguesCommand::EMBEDS => new MediaEmbeds( [ YouTube::NAME , 'elsewhere' ] ) ,
        ]) ;

        $display = preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( ' YouTube youtube yes ' , $display ) ;
        $this->assertStringContainsString( ' Vimeo vimeo no ' , $display ) ;
        $this->assertStringContainsString( '"elsewhere"' , $display , 'what the configuration could not give' ) ;
    }

    public function testChangePublishesTheFilesAtOnceInAPublicCatalogueOnly() :void
    {
        $this->posters() ;

        $change = fn( array $options ) :CommandTester => $this->command( [ 'action' => 'change' , 'key' => 'posters' , ...$options ] ) ;

        $refused = $change( [ '--auto-publish' => 'true' ] ) ;

        $this->assertSame( 1 , $refused->getStatusCode() ) ;
        $this->assertStringContainsString( 'must be public' , $refused->getDisplay() ) ;

        $this->assertSame( 0 , $change( [ '--auto-publish' => 'true' , '--public' => 'true' ] )->getStatusCode() ) ;
        $this->assertTrue( $this->model->documents[ 'posters' ][ MediaCatalogue::AUTO_PUBLISH ] ) ;
        $this->assertStringContainsString( MediaCatalogue::AUTO_PUBLISH , $this->command( [ 'action' => 'list' ] )->getDisplay() ) ;

        $this->assertSame( 1 , $change( [ '--auto-publish' => 'yes' ] )->getStatusCode() , 'true or false' ) ;
        $this->assertSame( 0 , $change( [ '--auto-publish' => 'false' ] )->getStatusCode() ) ;
        $this->assertFalse( $this->model->documents[ 'posters' ][ MediaCatalogue::AUTO_PUBLISH ] ) ;
    }

    /**
     * Nobody checks a right in the console : it says so before it writes.
     */
    public function testMoveWarnsThatTheTargetPublishesAtOnce() :void
    {
        $this->notes() ;
        $this->catalogues->create( 'memos' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , MediaCatalogue::PUBLIC => true , MediaCatalogue::AUTO_PUBLISH => true ] ) ;

        $init = [ MediasCataloguesCommand::MOVER => new MediaMover( new Catalogues( [ new Catalogue( 'memos' , 'Memos' , [ 'text/plain' ] , 100 , public : true , autoPublish : true ) ] ) , new MediaMoverModel( $this->media ) ) ] ;

        $tester = $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' ] , init : $init ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'would be read without a token' , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ) ;
    }

    /**
     * The links between the media and the shops : the first media is a logo.
     */
    private function attacher( bool $required = false ) :MediaAttacher
    {
        $links      = new MediaLinksModel() ;
        $catalogues = new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 100 ) , new Catalogue( 'memos' , 'Memos' , [ 'text/plain' ] , 100 ) ] ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) , $catalogues ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'notes' , 'memos' ] , 'required' => $required ] ) ;

        $links->edges[ 'e1' ] = [ Schema::_KEY => 'e1' , Schema::_FROM => 'places/7' , Schema::_TO => 'medias/m1' , Schema::ADDITIONAL_TYPE => 'shops' , 'property' => 'logo' ] ;

        return new MediaAttacher( $links , $this->createStub( GetModel::class ) , $properties , 'medias' ) ;
    }

    /**
     * What a command displays, on one line.
     */
    private static function display( CommandTester $tester ) :string
    {
        return (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ;
    }

    public function testTrashTellsHowManyMediaAreUsed() :void
    {
        $this->notes() ;

        $tester = $this->command( [ 'action' => 'trash' , 'key' => 'notes' ] , init : $this->destroying( $this->attacher() ) ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 of them are used' , self::display( $tester ) ) ;

        $tester = $this->command( [ 'action' => 'trash' , 'key' => 'notes' ] , init : $this->destroying( $this->attacher( required : true ) ) ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'shops.logo' , self::display( $tester ) , 'the property that needs it' ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'trash' , 'key' => 'notes' , '--yes' => true ] , [ 'notes' ] , init : $this->destroying( $this->attacher() ) )->getStatusCode() , '--yes confirms' ) ;
        $this->assertNotNull( $this->media->find( 'm1' )[ MediaProp::TRASHED ] ?? null ) ;
    }

    public function testMoveTellsHowManyMediaWouldNoLongerBeShown() :void
    {
        $this->notes() ;

        $this->media->records[ 0 ] += [ Schema::ENCODING_FORMAT => 'text/plain' , Schema::CONTENT_SIZE => 10 , Schema::SHA256 => 'a1' , Schema::DATE_PUBLISHED => '2027-03-04T10:00:00Z' ] ;

        $catalogues = new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 100 , public : true ) , new Catalogue( 'memos' , 'Memos' , [ 'text/plain' ] , 100 ) ] ) ;

        $init   = [ MediasCataloguesCommand::MOVER => new MediaMover( $catalogues , new MediaMoverModel( $this->media ) , attacher : $this->attacher() ) ] ;
        $tester = $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' ] , init : $init ) ;

        $this->assertStringContainsString( '1 media of the catalogue "notes" would move to "memos" ; 0 would be refused.' , self::display( $tester ) ) ;
        $this->assertStringContainsString( '1 of them are used' , self::display( $tester ) ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' , '--yes' => true ] , init : $init )->getStatusCode() , '--yes confirms' ) ;
        $this->assertSame( 'memos' , $this->media->find( 'm1' )[ MediaProp::CATALOGUE ] ?? null ) ;
    }
}
