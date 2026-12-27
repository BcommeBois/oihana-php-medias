<?php

namespace tests\oihana\medias\commands ;

use InvalidArgumentException ;
use RuntimeException ;

use oihana\commands\heartbeat\HeartbeatState ;
use oihana\medias\commands\MediasDepositsExamineCommand ;
use oihana\medias\MediaDepositExaminer ;
use oihana\medias\MediaDepositNotifier ;
use oihana\medias\MediaDeposits ;
use oihana\medias\MediaFolders ;
use oihana\medias\MediaRecorder ;
use oihana\medias\MediaShareEvents ;
use oihana\medias\Storages ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\medias\controllers\ControllerContainer ;
use tests\oihana\medias\MediaDepositsFixtureTrait ;
use tests\oihana\medias\MediaShareLinkMailsTrait ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasDepositsExamineCommand} : what it examines, and when it alerts.
 *
 * @package tests\oihana\medias\commands
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasDepositsExamineCommand::class )]
final class MediasDepositsExamineCommandTest extends TestCase
{
    use MediaDepositsFixtureTrait ,
        MediaShareLinkMailsTrait ;

    protected function setUp() :void
    {
        $this->openRoom() ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->files ) ;
    }

    /**
     * Runs the command : its end, and what it says on one line.
     *
     * @param array<string, mixed> $options Other options of the command.
     * @param int                  $time    The time of the run, in seconds.
     *
     * @return array{int, string}
     */
    private function examine( array $options = [] , int $time = 0 ) :array
    {
        $command = new class
        (
            'command:medias:deposits:examine' ,
            ControllerContainer::create
            ([
                MediaDepositExaminer::class => $this->examiner() ,
                MediaDepositNotifier::class => $this->depositNotifier( $this->room() , $this->links , $this->shares ) ,
            ]) ,
            [
                MediasDepositsExamineCommand::EXAMINER => MediaDepositExaminer::class ,
                MediasDepositsExamineCommand::NOTIFIER => MediaDepositNotifier::class ,
                ...$options ,
            ]
        )
        extends MediasDepositsExamineCommand
        {
            public int $time = 0 ;

            protected function now() :int
            {
                return $this->time ;
            }
        } ;

        $command->time = $time ;

        $tester = new CommandTester( $command ) ;

        return [ $tester->execute( [] ) , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    public function testTheFilesThatWaitAreExamined() :void
    {
        $this->send() ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 0 , $code ) ;
        $this->assertStringContainsString( 'admitted : 1' , $said ) ;
        $this->assertStringContainsString( '1 files examined' , $said ) ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 0 , $code ) ;
        $this->assertStringContainsString( 'No file to examine' , $said ) ;
    }

    public function testAnExaminerStoppedAlertsAfterHalfAnHour() :void
    {
        $this->scanner->works = false ;

        $this->send() ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 0 , $code , 'a short stop alerts nobody' ) ;
        $this->assertStringContainsString( 'the files wait' , $said ) ;

        $this->now = '2027-01-12T08:31:00Z' ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 1 , $code ) ;
        $this->assertStringContainsString( 'more than 30 minutes' , $said ) ;
    }

    public function testAnExaminationThatBreaksIsSaid() :void
    {
        $this->scanner->error = new RuntimeException( 'Something broke.' ) ;

        $this->send() ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 1 , $code ) ;
        $this->assertStringContainsString( 'Something broke.' , $said ) ;
        $this->assertStringContainsString( '1 examinations failed' , $said ) ;
    }

    /**
     * The waiting room of a base that is down.
     */
    private function roomDown() :MediaDeposits
    {
        $model = $this->createStubForIntersectionOfInterfaces( [ DeleteModel::class , GetModel::class , InsertModel::class , ListModel::class , UpdateModel::class ] ) ;

        $model->method( 'list' )->willThrowException( new RuntimeException( 'The database is down.' ) ) ;

        return new MediaDeposits( $model , $this->yard , $this->links , $this->catalogues , clock : fn() :string => $this->now ) ;
    }

    /**
     * What examines the files of a base that is down.
     */
    private function examinerDown() :MediaDepositExaminer
    {
        return new MediaDepositExaminer
        (
            $this->roomDown() ,
            $this->scanner ,
            new MediaRecorder( $this->catalogues , new Storages( [ 'disk' => $this->yard ] ) , $this->library ) ,
            new MediaFolders( $this->tree , $this->library ) ,
            new MediaShareEvents( $this->lines )
        ) ;
    }

    public function testFilesThatCannotBeReadAlert() :void
    {
        [ $code , $said ] = $this->examine( [ MediasDepositsExamineCommand::EXAMINER => $this->examinerDown() ] ) ;

        $this->assertSame( 1 , $code ) ;
        $this->assertStringContainsString( 'The files that wait cannot be read : The database is down.' , $said ) ;
        $this->assertStringNotContainsString( 'No file to examine' , $said ) ;
    }

    public function testThoseWhoCannotBeToldAreAFailureBesideTheExaminations() :void
    {
        $down = [ MediasDepositsExamineCommand::NOTIFIER => $this->depositNotifier( $this->roomDown() , $this->links , $this->shares ) ] ;

        $this->send() ;

        [ $code , $said ] = $this->examine( $down ) ;

        $this->assertSame( 1 , $code ) ;
        $this->assertStringContainsString( 'admitted : 1' , $said , 'the files are examined all the same' ) ;
        $this->assertStringContainsString( 'Those who made the links cannot be told : The database is down.' , $said ) ;
        $this->assertStringNotContainsString( '1 files examined' , $said ) ;

        $this->scanner->error = new RuntimeException( 'Something broke.' ) ;

        $this->send( $this->picture( 'red' ) ) ;

        [ $code , $said ] = $this->examine( $down ) ;

        $this->assertSame( 1 , $code ) ;
        $this->assertMatchesRegularExpression( '/1 examinations failed\. .*Those who made the links cannot be told : The database is down\./' , $said , 'both failures are said' ) ;
    }

    public function testWhoMadeTheLinkIsToldAfterTheExaminations() :void
    {
        $this->ends[ 'user' ]->documents[ '73005' ][ 'email' ] = 'lea@example.org' ;

        $this->send() ;

        $this->assertStringNotContainsString( 'mails sent' , $this->examine()[ 1 ] , 'other files may come' ) ;

        $this->now = '2027-01-12T08:11:00Z' ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 0 , $code ) ;
        $this->assertStringContainsString( 'mails sent : 1' , $said ) ;
        $this->assertCount( 1 , $this->sent ) ;
    }

    public function testAFailureThatLastsAlertsOnceAnHour() :void
    {
        $state = [ MediasDepositsExamineCommand::STATE_DIR => $this->files ] ;
        $file  = $this->files . '/' . MediasDepositsExamineCommand::STATE_FILE ;

        $this->scanner->works = false ;

        $this->send() ;

        $this->now = '2027-01-12T08:31:00Z' ;

        $this->assertSame( 1 , $this->examine( $state , 10000 )[ 0 ] ) ;

        [ $code , $said ] = $this->examine( $state , 13599 ) ;

        $this->assertSame( 0 , $code , 'they were told' ) ;
        $this->assertStringContainsString( 'more than 30 minutes' , $said , 'the log still says it' ) ;
        $this->assertStringContainsString( 'this run does not alert' , $said ) ;
        $this->assertSame( 1 , $this->examine( $state , 13600 )[ 0 ] , 'an hour later' ) ;
        $this->assertSame( 1 , $this->examine( [ ...$state , MediasDepositsExamineCommand::ALERT_EVERY => 60 ] , 13660 )[ 0 ] ) ;

        $this->scanner->works = true ;

        $this->assertSame( 0 , $this->examine( $state , 13661 )[ 0 ] ) ;
        $this->assertFileDoesNotExist( $file , 'it works again : the next failure alerts at once' ) ;
    }

    public function testAFailureIsRememberedAtTheTimeOfTheRun() :void
    {
        $tester = new CommandTester( new MediasDepositsExamineCommand
        (
            'command:medias:deposits:examine' ,
            ControllerContainer::create() ,
            [
                MediasDepositsExamineCommand::EXAMINER  => $this->examinerDown() ,
                MediasDepositsExamineCommand::STATE_DIR => $this->files ,
            ]
        )) ;

        $before = time() ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;

        $state = HeartbeatState::read( $this->files . '/' . MediasDepositsExamineCommand::STATE_FILE ) ;

        $this->assertGreaterThanOrEqual( $before , $state->alerted ) ;
        $this->assertLessThanOrEqual( time() , $state->alerted ) ;
        $this->assertSame( 0 , $tester->execute( [] ) , 'they were told a moment ago' ) ;
    }

    public function testALibraryWithoutAnExaminerHasNothingToDo() :void
    {
        $tester = new CommandTester( new MediasDepositsExamineCommand
        (
            'command:medias:deposits:examine' ,
            ControllerContainer::create( [ MediaDepositExaminer::class => null ] ) ,
            [ MediasDepositsExamineCommand::EXAMINER => MediaDepositExaminer::class ]
        )) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'takes no file by a link' , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function mistakes() :array
    {
        return
        [
            'no option'                 => [ [] ] ,
            'a service that is not set' => [ [ MediasDepositsExamineCommand::EXAMINER => 'unknown' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider( 'mistakes' )]
    public function testTheCommandNeedsItsExaminer( array $options ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasDepositsExamineCommand( 'command:medias:deposits:examine' , ControllerContainer::create() , $options ) ;
    }
}
