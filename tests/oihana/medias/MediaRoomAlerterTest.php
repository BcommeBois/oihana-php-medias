<?php

namespace tests\oihana\medias ;

use InvalidArgumentException ;
use RuntimeException ;
use Stringable ;

use oihana\files\storage\DiskStorage ;
use oihana\medias\diagnosis\CatalogueRoom ;
use oihana\medias\diagnosis\MediaDiagnosis ;
use oihana\medias\diagnosis\StorageRoom ;
use oihana\medias\enums\MediaAlertConfig ;
use oihana\medias\enums\MediaHistoryType ;
use oihana\medias\enums\MediaRoomCase ;
use oihana\medias\enums\MediaRoomField ;
use oihana\medias\enums\MediaRoomSubject ;
use oihana\medias\MediaHistory ;
use oihana\medias\MediaRoomAlerter ;
use oihana\medias\Storages ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\AbstractLogger ;

use Symfony\Component\Mailer\Envelope ;
use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Email ;
use Symfony\Component\Mime\RawMessage ;

#[CoversClass( MediaRoomAlerter::class )]
final class MediaRoomAlerterTest extends TestCase
{
    private const int GB = 1_073_741_824 ;

    private const int NOW = 1_797_580_800 ; // 2026-12-18T08:00:00Z, 09:00 in Paris

    /**
     * The emails sent.
     *
     * @var list<Email>
     */
    private array $emails = [] ;

    private MediaHistoryModel $model ;

    private int $now = self::NOW ;

    protected function setUp() :void
    {
        $this->model  = new MediaHistoryModel() ;
        $this->emails = [] ;
        $this->now    = self::NOW ;
    }

    private function alerter( array $alerts = [] , array $emails = [] , bool $mailer = true , bool $failing = false ) :MediaRoomAlerter
    {
        $clock = fn() => $this->now ;

        return new MediaRoomAlerter
        (
            history  : new MediaHistory( $this->model , clock : $clock ) ,
            mailer   : $mailer ? $this->mailer( $failing ) : null ,
            alerts   : $alerts + [ MediaAlertConfig::ENABLED => true , MediaAlertConfig::ENVIRONMENT => 'staging' , MediaAlertConfig::MACHINE => 'example-vm' , MediaAlertConfig::EMAILS => [ 'team@example.com' ] ] ,
            emails   : $emails ,
            sender   : [ MediaAlertConfig::FROM => 'api@example.com' , MediaAlertConfig::FROM_NAME => 'API' ] ,
            instance : '/srv/example/api' ,
            timezone : 'Europe/Paris' ,
            clock    : $clock
        ) ;
    }

    private function diagnosis( ?int $free = null , ?int $catalogueBytes = null ) :MediaDiagnosis
    {
        return new MediaDiagnosis
        (
            storages   : $free === null ? [] : [ 'disk' => new StorageRoom( free : $free , total : 250 * self::GB , files : 3 , bytes : 3 * self::GB ) ] ,
            catalogues : $catalogueBytes === null ? [] : [ 'library' => new CatalogueRoom( records : 3 , bytes : $catalogueBytes , maxTotalBytes : 100 * self::GB ) ]
        ) ;
    }

    private function mailer( bool $failing ) :MailerInterface
    {
        return new readonly class( $this , $failing ) implements MailerInterface
        {
            public function __construct( private MediaRoomAlerterTest $test , private bool $failing ) {}

            public function send( RawMessage $message , ?Envelope $envelope = null ) :void
            {
                if ( $this->failing )
                {
                    throw new RuntimeException( 'SMTP is down.' ) ;
                }

                if ( $message instanceof Email )
                {
                    $this->test->received( $message ) ;
                }
            }
        } ;
    }

    public function received( Email $email ) :void
    {
        $this->emails[] = $email ;
    }

    private function storages() :Storages
    {
        return new Storages( [ 'disk' => new RoomStorage( new DiskStorage( sys_get_temp_dir() ) , free : 0 , total : 0 ) ] , minFreeBytes : [ 'disk' => 10 * self::GB ] , alertFreeBytes : [ 'disk' => 25 * self::GB ] ) ;
    }

    public function testARefusedFileEmailsAtOnceThenOnceAnHourAtMost() :void
    {
        $alerter = $this->alerter() ;

        $alerter->refusedStorage( 'disk' , 9 * self::GB , 10 * self::GB ) ;

        $this->assertCount( 1 , $this->emails ) ;
        $this->assertSame( '[STAGING] Médiathèque : le stockage « disk » refuse les fichiers : 9 GB libres' , $this->emails[ 0 ]->getSubject() ) ;
        $this->assertSame( 'team@example.com' , $this->emails[ 0 ]->getTo()[ 0 ]->getAddress() ) ;
        $this->assertSame( 'api@example.com' , $this->emails[ 0 ]->getFrom()[ 0 ]->getAddress() ) ;
        $this->assertSame( 'API' , $this->emails[ 0 ]->getFrom()[ 0 ]->getName() ) ;
        $this->assertStringStartsWith( 'STAGING — example-vm' , (string) $this->emails[ 0 ]->getTextBody() ) ;
        $this->assertStringContainsString( '/srv/example/api' , (string) $this->emails[ 0 ]->getTextBody() ) ;
        $this->assertStringContainsString( 'Envois refusés sous     : 10 GB' , (string) $this->emails[ 0 ]->getTextBody() ) ;

        $this->now += 59 * 60 ;
        $alerter->refusedStorage( 'disk' , 9 * self::GB , 10 * self::GB ) ;

        $this->assertCount( 1 , $this->emails ) ;

        $this->now += 2 * 60 ;
        $alerter->refusedStorage( 'disk' , 9 * self::GB , 10 * self::GB ) ;

        $this->assertCount( 2 , $this->emails ) ;
        $this->assertSame( MediaHistoryType::ROOM_ALERT , $this->model->lines[ 1 ][ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( MediaRoomCase::REFUSED , $this->model->lines[ 1 ][ Schema::RESULT ][ MediaRoomField::CASE ] ) ;
    }

    public function testTheCopiesAndTheCataloguesAreToldApart() :void
    {
        $alerter = $this->alerter() ;

        $alerter->refusedStorage( 'disk' , 9 * self::GB , 10 * self::GB , copies : true ) ;
        $alerter->refusedStorage( 'disk' , 9 * self::GB , 10 * self::GB ) ;
        $alerter->refusedCatalogue( 'library' , 99 * self::GB , 100 * self::GB ) ;

        $this->assertSame
        (
            [
                '[STAGING] Médiathèque : les copies du stockage « disk » refusent les copies : 9 GB libres' ,
                '[STAGING] Médiathèque : le stockage « disk » refuse les fichiers : 9 GB libres' ,
                '[STAGING] Médiathèque : le catalogue « library » est plein : envoi refusé' ,
            ] ,
            array_map( fn( Email $email ) => $email->getSubject() , $this->emails )
        ) ;
        $this->assertStringContainsString( '99 GB sur 100 GB (99 %)' , (string) $this->emails[ 2 ]->getTextBody() ) ;
    }

    public function testTheRecipientsOfTheMediaLibraryComeFirst() :void
    {
        $this->alerter( emails : [ ' disk@example.com ' , '' ] )->refusedStorage( 'disk' , 9 , 10 ) ;

        $this->assertSame( [ 'disk@example.com' ] , array_map( fn( $address ) => $address->getAddress() , $this->emails[ 0 ]->getTo() ) ) ;
    }

    public function testNothingLeavesWhenTheAlertsAreDisabledOrHaveNoRecipient() :void
    {
        $this->alerter( alerts : [ MediaAlertConfig::ENABLED => false ] )->refusedStorage( 'disk' , 9 , 10 ) ;
        $this->alerter( alerts : [ MediaAlertConfig::EMAILS  => []    ] )->refusedStorage( 'disk' , 9 , 10 ) ;

        $this->assertSame( [] , $this->emails ) ;
        $this->assertTrue( $this->alerter( alerts : [ MediaAlertConfig::ENABLED => false ] )->diagnosed( $this->diagnosis( free : 20 * self::GB ) , $this->storages() ) ) ;
    }

    public function testAnEmailThatCannotLeaveNeverThrowsAndIsNotWritten() :void
    {
        $alerter = $this->alerter( failing : true ) ;

        $alerter->refusedStorage( 'disk' , 9 , 10 ) ;

        $this->assertSame( [] , array_filter( $this->model->lines , fn( $line ) => $line[ Schema::ADDITIONAL_TYPE ] === MediaHistoryType::ROOM_ALERT ) ) ;
        $this->assertFalse( $alerter->diagnosed( $this->diagnosis( free : 20 * self::GB ) , $this->storages() ) ) ;
        $this->assertFalse( $this->alerter( mailer : false )->diagnosed( $this->diagnosis( free : 20 * self::GB ) , $this->storages() ) ) ;
    }

    public function testAJournalThatCannotBeReadNeverStopsTheEmail() :void
    {
        $this->model->broken = true ;

        $this->alerter()->refusedStorage( 'disk' , 9 , 10 ) ;

        $this->assertCount( 1 , $this->emails ) ;
    }

    public function testTheDiagnosisAlertsEachRunWithItsTrendThenTellsTheReturnToNormal() :void
    {
        $alerter = $this->alerter() ;

        $this->assertTrue( $alerter->diagnosed( $this->diagnosis( free : 40 * self::GB ) , $this->storages() ) ) ;
        $this->assertSame( [] , $this->emails ) ;
        $this->assertSame( MediaHistoryType::ROOM , $this->model->lines[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;

        $this->now += 86400 ;
        $alerter->diagnosed( $this->diagnosis( free : 22 * self::GB ) , $this->storages() ) ;

        $this->assertSame( '[STAGING] Médiathèque : le stockage « disk » n\'a plus que 22 GB libres' , $this->emails[ 0 ]->getSubject() ) ;
        $body = (string) $this->emails[ 0 ]->getTextBody() ;
        $this->assertStringContainsString( 'Le stockage « disk » manque de place.' , $body ) ;
        $this->assertStringContainsString( 'Place libre             : 22 GB sur 250 GB' , $body ) ;
        $this->assertStringContainsString( 'Alerte sous             : 25 GB' , $body ) ;
        $this->assertStringContainsString( 'Tendance                : −18 GB depuis le 18/12/2026 09:00' , $body ) ;
        $this->assertStringContainsString( 'En alerte depuis le     : 19/12/2026 09:00' , $body ) ;

        $this->now += 86400 ;
        $alerter->diagnosed( $this->diagnosis( free : 22 * self::GB ) , $this->storages() ) ;

        $this->assertCount( 2 , $this->emails ) ;
        $body = (string) $this->emails[ 1 ]->getTextBody() ;
        $this->assertStringContainsString( 'Tendance                : sans changement depuis le 19/12/2026 09:00' , $body ) ;
        $this->assertStringContainsString( 'En alerte depuis le     : 19/12/2026 09:00' , $body ) ;

        $this->now += 86400 ;
        $alerter->diagnosed( $this->diagnosis( free : 69 * self::GB ) , $this->storages() ) ;

        $this->assertSame( '[STAGING] Médiathèque : le stockage « disk » a de nouveau 69 GB libres' , $this->emails[ 2 ]->getSubject() ) ;
        $this->assertStringContainsString( 'En alerte depuis le     : 19/12/2026 09:00' , (string) $this->emails[ 2 ]->getTextBody() ) ;
        $this->assertStringNotContainsString( 'Que faire' , (string) $this->emails[ 2 ]->getTextBody() ) ;

        $this->now += 86400 ;
        $alerter->diagnosed( $this->diagnosis( free : 69 * self::GB ) , $this->storages() ) ;

        $this->assertCount( 3 , $this->emails ) ;
    }

    public function testARefusalBeforeTheDiagnosisEndsInAReturnToNormal() :void
    {
        $alerter = $this->alerter() ;

        $alerter->refusedStorage( 'disk' , 9 * self::GB , 10 * self::GB ) ;

        $this->now += 3600 * 6 ;
        $alerter->diagnosed( $this->diagnosis( free : 60 * self::GB ) , $this->storages() ) ;

        $this->assertCount( 2 , $this->emails ) ;
        $this->assertStringContainsString( 'a de nouveau 60 GB libres' , $this->emails[ 1 ]->getSubject() ) ;
        $this->assertStringContainsString( 'En alerte depuis le     : 18/12/2026 09:00' , (string) $this->emails[ 1 ]->getTextBody() ) ;
    }

    public function testACatalogueNearItsRoomAlerts() :void
    {
        $this->alerter()->diagnosed( $this->diagnosis( catalogueBytes : 92 * self::GB ) , $this->storages() ) ;

        $this->assertSame( '[STAGING] Médiathèque : le catalogue « library » est plein (92 %)' , $this->emails[ 0 ]->getSubject() ) ;
        $this->assertSame( MediaRoomSubject::CATALOGUE , $this->model->lines[ 0 ][ Schema::OBJECT ][ Schema::AT_TYPE ] ) ;
    }

    public function testEveryCatalogueIsMeasuredWithItsMedia() :void
    {
        $diagnosis = new MediaDiagnosis( catalogues : [ 'library' => new CatalogueRoom( records : 12 , bytes : 700 , trashedRecords : 2 , trashedBytes : 50 ) ] ) ;

        $this->assertTrue( $this->alerter()->diagnosed( $diagnosis , $this->storages() ) ) ;

        $this->assertSame( [] , $this->emails , 'no limit, no email' ) ;
        $this->assertSame
        (
            [ MediaRoomField::USED_BYTES => 700 , MediaRoomField::MEDIA_COUNT => 10 , MediaRoomField::TRASH_COUNT => 2 , MediaRoomField::TRASH_BYTES => 50 ] ,
            $this->model->lines[ 0 ][ Schema::RESULT ]
        ) ;
    }

    public function testACatalogueThatLosesItsLimitIsMeasuredAndTellsNobody() :void
    {
        $alerter = $this->alerter() ;
        $alerter->diagnosed( $this->diagnosis( catalogueBytes : 92 * self::GB ) , $this->storages() ) ;

        $this->assertCount( 1 , $this->emails ) ;
        $this->assertSame
        (
            [ MediaRoomField::CASE , MediaRoomField::USED_BYTES , MediaRoomField::LIMIT_BYTES , MediaRoomField::SINCE ] ,
            array_keys( (array) $this->model->lines[ 1 ][ Schema::RESULT ] ) ,
            'the line of an email keeps what the email says'
        ) ;

        $this->now += 86400 ;
        $alerter->diagnosed( new MediaDiagnosis( catalogues : [ 'library' => new CatalogueRoom( records : 3 , bytes : 92 * self::GB ) ] ) , $this->storages() ) ;

        $this->assertCount( 1 , $this->emails ) ;
        $this->assertCount( 3 , $this->model->lines ) ;
        $this->assertSame( MediaHistoryType::ROOM , $this->model->lines[ 2 ][ Schema::ADDITIONAL_TYPE ] ) ;
    }

    public function testTheMediaThatEnteredAreCountedFromTheMeasureBeforeToTheTimeOfTheCount() :void
    {
        $asked   = [] ;
        $alerter = $this->alerter() ;
        $added   = function( string $catalogue , int $from , int $to ) use ( &$asked ) :int
        {
            $asked[] = [ $catalogue , $from , $to ] ;
            return 7 ;
        } ;

        $measure = fn( int $countedAt ) :bool => $alerter->diagnosed
        (
            new MediaDiagnosis( catalogues : [ 'library' => new CatalogueRoom( records : 3 , bytes : 9 ) ] , countedAt : $countedAt ) ,
            $this->storages() ,
            $added
        ) ;

        $measure( self::NOW - 600 ) ;

        $this->assertSame( [] , $asked , 'nothing before the first measure' ) ;
        $this->assertSame( '2026-12-18T07:50:00Z' , $this->model->lines[ 0 ][ Schema::START_TIME ] , 'the time of the count, not of the writing' ) ;

        $measure( self::NOW - 60 ) ;
        $measure( self::NOW - 60 ) ;
        $measure( self::NOW - 90 ) ;

        $this->assertSame( [ [ 'library' , self::NOW - 600 , self::NOW - 60 ] ] , $asked , 'neither twice at the same time, nor back in time' ) ;
        $this->assertSame
        (
            [ null , 7 , 0 , 0 ] ,
            array_map( static fn( array $line ) :mixed => ( (array) $line[ Schema::RESULT ] )[ MediaRoomField::ADDED_COUNT ] ?? null , $this->model->lines )
        ) ;
    }

    public function testAMediaCountThatFailsNeverStopsTheMeasure() :void
    {
        $logger = new class extends AbstractLogger
        {
            /**
             * @var list<string>
             */
            public array $logged = [] ;

            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->logged[] = (string) $message ;
            }
        } ;

        $history   = new MediaHistory( $this->model , clock : fn() => $this->now ) ;
        $alerter   = new MediaRoomAlerter( $history , logger : $logger , clock : fn() => $this->now ) ;
        $diagnosis = new MediaDiagnosis( catalogues : [ 'library' => new CatalogueRoom( records : 3 , bytes : 9 ) ] ) ;
        $failing   = static fn( string $catalogue , int $from , int $to ) :int => throw new RuntimeException( 'The base is down.' ) ;

        $alerter->diagnosed( $diagnosis , $this->storages() , $failing ) ;
        $this->now += 60 ;

        $this->assertTrue( $alerter->diagnosed( $diagnosis , $this->storages() , $failing ) ) ;
        $this->assertSame( [ 'The media that entered the catalogue "library" cannot be counted : The base is down.' ] , $logger->logged ) ;
        $this->assertSame( 3 , $this->model->lines[ 1 ][ Schema::RESULT ][ MediaRoomField::MEDIA_COUNT ] ) ;
        $this->assertArrayNotHasKey( MediaRoomField::ADDED_COUNT , $this->model->lines[ 1 ][ Schema::RESULT ] , 'not known is not zero' ) ;
    }

    public function testAStorageThatTellsNoRoomIsNotMeasured() :void
    {
        $diagnosis = new MediaDiagnosis
        (
            storages :
            [
                'cloud' => new StorageRoom( files : 3 , bytes : 3 * self::GB ) ,
                'disk'  => new StorageRoom( free : 20 * self::GB , total : 250 * self::GB , files : 3 , bytes : 3 * self::GB ) ,
            ] ,
            catalogues :
            [
                'former'  => new CatalogueRoom( records : 3 , bytes : 99 * self::GB ) ,
                'library' => new CatalogueRoom( records : 3 , bytes : 92 * self::GB , maxTotalBytes : 100 * self::GB ) ,
            ]
        ) ;

        $this->assertTrue( $this->alerter()->diagnosed( $diagnosis , $this->storages() ) ) ;

        $measured = array_map( static fn( array $line ) :mixed => $line[ Schema::OBJECT ][ Schema::ID ] ?? null , $this->model->lines ) ;

        $this->assertCount( 2 , $this->emails ) ;
        $this->assertSame( [ 'disk' , 'former' , 'library' ] , array_values( array_unique( $measured ) ) ) ;
    }

    public function testAnUnknownTimezoneIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaRoomAlerter( new MediaHistory( $this->model ) , timezone : 'Mars/Olympus' ) ;
    }
}
