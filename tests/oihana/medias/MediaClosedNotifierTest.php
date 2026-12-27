<?php

namespace tests\oihana\medias ;

use RuntimeException ;
use Stringable ;

use oihana\arango\enums\Arango ;
use oihana\medias\enums\MediaClosedChange ;
use oihana\medias\MediaClosedNotifier ;
use oihana\medias\MediaShares ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\AbstractLogger ;

use Symfony\Component\Mailer\Envelope ;
use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Email ;
use Symfony\Component\Mime\RawMessage ;

use Twig\Environment ;
use Twig\Loader\ArrayLoader ;

/**
 * Tests of {@see MediaClosedNotifier} : the mails that tell those who manage a closed folder what an administrator who
 * does not manage it did.
 *
 * The folder « Contracts » (200) is managed by Paul (4711, with an address), Zoe (4713, without one) and Lea (73005). Max
 * (73006) administers the closed folders, and has no share on it.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaClosedNotifier::class )]
final class MediaClosedNotifierTest extends TestCase
{
    /**
     * The lines logged.
     *
     * @var list<string>
     */
    private array $logged = [] ;

    /**
     * The emails sent.
     *
     * @var list<Email>
     */
    private array $sent = [] ;

    private MediaShares $shares ;

    protected function setUp() :void
    {
        $edges = new MediaSharesModel() ;

        $this->shares = new MediaShares
        (
            $edges ,
            [
                'folder' => new MediaShareEndsModel( [ '200' => [ 'name' => 'Contracts' ] ] ) ,
                'media'  => new MediaShareEndsModel() ,
                'user'   => new MediaShareEndsModel
                ([
                    '73005' => [ 'givenName' => 'Lea'  , 'familyName' => 'Dubois' , 'status' => 'active' , 'email' => 'lea@example.org'  ] ,
                    '73006' => [ 'givenName' => 'Max'  , 'familyName' => 'Petit'  , 'status' => 'active' , 'email' => 'max@example.org'  ] ,
                    '4711'  => [ 'givenName' => 'Paul' , 'familyName' => 'Martin' , 'status' => 'active' , 'email' => 'paul@example.org' ] ,
                    '4713'  => [ 'givenName' => 'Zoe'  , 'familyName' => 'Roux'   , 'status' => 'active' ] ,
                ]) ,
                'role'   => new MediaShareEndsModel() ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => '2027-01-12T08:00:00.000Z'
        ) ;

        foreach ( [ '4711' , '4713' , '73005' ] as $user )
        {
            $edges->insert( [ Arango::DOC => [ Schema::_FROM => 'medias_folders/200' , Schema::_TO => 'users/' . $user , 'role' => 'manage' , 'expires' => null ] ] ) ;
        }
    }

    /**
     * The notifier, with a mailer that keeps what it sends — or fails.
     */
    private function notifier( bool $failing = false , ?LaterTasks $afterResponse = null ) :MediaClosedNotifier
    {
        $sent   = &$this->sent ;
        $logged = &$this->logged ;

        $mailer = new class( $sent , $failing ) implements MailerInterface
        {
            /**
             * @param list<Email> $sent
             */
            public function __construct( private array &$sent , private readonly bool $failing )
            {
            }

            public function send( RawMessage $message , ?Envelope $envelope = null ) :void
            {
                if ( $this->failing )
                {
                    throw new RuntimeException( 'SMTP is down.' ) ;
                }

                if ( $message instanceof Email )
                {
                    $this->sent[] = $message ;
                }
            }
        } ;

        $logger = new class( $logged ) extends AbstractLogger
        {
            /**
             * @param list<string> $logged
             */
            public function __construct( private array &$logged )
            {
            }

            /**
             * @param array<mixed> $context
             */
            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->logged[] = (string) $message ;
            }
        } ;

        $template = '{{ firstName }} {{ lastName }}|{{ actorName }}|{{ objectName }}|{{ change|raw }}|{{ openUrl }}|{{ companyName }}|{{ access|raw }}|{{ reason|raw }}|{{ subject|raw }}' ;

        return new MediaClosedNotifier
        (
            mailer        : new TwigMailer( $mailer , new Environment( new ArrayLoader( [ 'media-closed.html' => $template ] ) ) ) ,
            shares        : $this->shares ,
            openUrl       : 'https://app.example.org/shared/{share}' ,
            variables     : [ 'companyName' => 'Acme' ] ,
            logger        : $logger ,
            afterResponse : $afterResponse
        ) ;
    }

    /**
     * The shares of those who manage the folder.
     *
     * @return list<object>
     */
    private function managers() :array
    {
        return $this->shares->managers( [ '200' ] )[ '200' ] ?? [] ;
    }

    /**
     * The texts of the emails sent, together.
     */
    private function texts() :string
    {
        return implode( PHP_EOL , array_map( static fn( Email $mail ) :string => (string) $mail->getHtmlBody() , $this->sent ) ) ;
    }

    public function testThoseWhoManageTheFolderAreToldButWhoDidIt() :void
    {
        $this->notifier()->notify( MediaClosedChange::ADDED , 'Contracts' , $this->managers() , '73005' , '4713' , 'contribute' ) ;

        $this->assertCount( 1 , $this->sent ) ;
        $this->assertSame( 'paul@example.org' , $this->sent[ 0 ]->getTo()[ 0 ]->getAddress() ) ;
        $this->assertSame( 'Zoe Roux a maintenant accès à « Contracts »' , $this->sent[ 0 ]->getSubject() ) ;

        $parts = explode( '|' , (string) $this->sent[ 0 ]->getHtmlBody() ) ;

        $this->assertSame( [ 'Paul Martin' , 'Lea Dubois' , 'Contracts' ] , array_slice( $parts , 0 , 3 ) ) ;
        $this->assertSame( 'Lea Dubois a donné accès au dossier « Contracts » à Zoe Roux.' , $parts[ 3 ] ) ;
        $this->assertStringStartsWith( 'https://app.example.org/shared/90' , $parts[ 4 ] ) ;
        $this->assertSame( 'Cette personne peut ouvrir et télécharger ses fichiers, en ajouter et modifier les siens.' , $parts[ 6 ] ) ;
        $this->assertSame( 'Vous recevez ce courriel car vous êtes responsable de ce dossier.' , $parts[ 7 ] , 'Lea reads the folder : nothing says the contrary' ) ;
        $this->assertSame( $this->sent[ 0 ]->getSubject() , $parts[ 8 ] ) ;

        $this->assertCount( 1 , $this->logged , 'Zoe has no address' ) ;
        $this->assertStringContainsString( 'has no address' , $this->logged[ 0 ] ) ;
    }

    public function testWhoIsRemovedIsToldWithoutALink() :void
    {
        $managers = $this->managers() ;

        $this->notifier()->notify( MediaClosedChange::REMOVED , 'Contracts' , $managers , '73005' , '4711' , 'manage' ) ;

        $this->assertCount( 1 , $this->sent ) ;

        $parts = explode( '|' , (string) $this->sent[ 0 ]->getHtmlBody() ) ;

        $this->assertSame( 'Vous n’avez plus accès à « Contracts »' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertSame( 'Lea Dubois vous a retiré l’accès au dossier « Contracts ».' , $parts[ 3 ] ) ;
        $this->assertSame( [ '' , '' ] , [ $parts[ 4 ] , $parts[ 6 ] ] ) ;
        $this->assertSame( '' , $parts[ 7 ] , 'he no longer manages it' ) ;
    }

    public function testTheOthersAreToldWhoIsRemoved() :void
    {
        $this->notifier()->notify( MediaClosedChange::REMOVED , 'Contracts' , $this->managers() , '73006' , '4713' , 'manage' ) ;

        $this->assertCount( 2 , $this->sent , 'Paul and Lea' ) ;

        foreach ( $this->sent as $mail )
        {
            $parts = explode( '|' , (string) $mail->getHtmlBody() ) ;

            $this->assertSame( 'Zoe Roux n’a plus accès à « Contracts »' , $mail->getSubject() ) ;
            $this->assertSame( 'Max Petit a retiré à Zoe Roux l’accès au dossier « Contracts ».' , $parts[ 3 ] ) ;
            $this->assertNotSame( '' , $parts[ 4 ] ) ;
            $this->assertSame
            (
                'Vous recevez ce courriel car vous êtes responsable de ce dossier. Max Petit l’administre, mais ne peut pas voir ses fichiers.' ,
                $parts[ 7 ]
            ) ;
        }
    }

    public function testWhoseAccessChangesIsToldWhatHeMayDoNow() :void
    {
        $this->notifier()->notify( MediaClosedChange::CHANGED , 'Contracts' , $this->managers() , '73005' , '4711' , 'contribute' , allFiles : true , canShare : true ) ;

        $parts = explode( '|' , (string) $this->sent[ 0 ]->getHtmlBody() ) ;

        $this->assertSame( 'Votre accès à « Contracts » a changé' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertSame( 'Lea Dubois a changé votre accès au dossier « Contracts ».' , $parts[ 3 ] ) ;
        $this->assertNotSame( '' , $parts[ 4 ] , 'he still opens it' ) ;
        $this->assertStringContainsString( 'même ceux des autres. Vous pouvez aussi partager ce dossier.' , $parts[ 6 ] ) ;
        $this->assertSame( '' , $parts[ 7 ] , 'he no longer manages it' ) ;
    }

    public function testWhoStillManagesTheFolderIsToldWhy() :void
    {
        $this->notifier()->notify( MediaClosedChange::CHANGED , 'Contracts' , $this->managers() , '73005' , '4711' , 'manage' ) ;

        $this->assertStringContainsString( 'vous êtes responsable de ce dossier' , $this->texts() ) ;
    }

    public function testOneFileIsSaidInTheSingular() :void
    {
        $this->notifier()->notify( MediaClosedChange::EMPTIED , 'Contracts' , $this->managers() , '73005' , count : 1 ) ;

        $this->assertSame( 'Le dossier « Contracts » a été vidé' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertStringContainsString( '|Lea Dubois a vidé le dossier « Contracts » : 1 fichier est à la corbeille. Vous pouvez encore le restaurer.|' , $this->texts() ) ;
    }

    public function testALinkGivenIsToldToTheOthersWithItsEnd() :void
    {
        $this->notifier()->notifyLink( MediaClosedChange::LINK_ADDED , 'Contracts' , $this->managers() , '73005' , 'jane.doe@example.org' , '2027-01-20T08:00:00Z' ) ;

        $this->assertCount( 1 , $this->sent , 'neither Lea, who gave it, nor Zoe, who has no address' ) ;
        $this->assertSame( 'paul@example.org' , $this->sent[ 0 ]->getTo()[ 0 ]->getAddress() ) ;
        $this->assertSame( 'jane.doe@example.org a maintenant accès à « Contracts »' , $this->sent[ 0 ]->getSubject() ) ;

        $parts = explode( '|' , (string) $this->sent[ 0 ]->getHtmlBody() ) ;

        $this->assertSame( [ 'Paul Martin' , 'Lea Dubois' , 'Contracts' ] , array_slice( $parts , 0 , 3 ) ) ;
        $this->assertSame( 'Lea Dubois a donné accès au dossier « Contracts » à une personne extérieure : jane.doe@example.org.' , $parts[ 3 ] ) ;
        $this->assertStringStartsWith( 'https://app.example.org/shared/90' , $parts[ 4 ] ) ;
        $this->assertSame( 'Son lien fonctionne jusqu’au 20 janvier 2027.' , $parts[ 6 ] ) ;
        $this->assertSame( 'Vous recevez ce courriel car vous êtes responsable de ce dossier.' , $parts[ 7 ] ) ;
        $this->assertSame( $this->sent[ 0 ]->getSubject() , $parts[ 8 ] ) ;
    }

    public function testALinkTakenBackByWhoDoesNotReadTheFolderIsToldToAll() :void
    {
        $this->notifier()->notifyLink( MediaClosedChange::DEPOSIT_REMOVED , 'Contracts' , $this->managers() , '73006' , 'jane.doe@example.org' ) ;

        $this->assertSame( [ 'paul@example.org' , 'lea@example.org' ] , array_map( static fn( Email $mail ) :string => $mail->getTo()[ 0 ]->getAddress() , $this->sent ) ) ;

        foreach ( $this->sent as $mail )
        {
            $parts = explode( '|' , (string) $mail->getHtmlBody() ) ;

            $this->assertSame( 'jane.doe@example.org ne peut plus déposer de fichiers dans « Contracts »' , $mail->getSubject() ) ;
            $this->assertStringStartsWith( 'Max Petit a retiré le lien ' , $parts[ 3 ] ) ;
            $this->assertSame( '' , $parts[ 6 ] , 'no end is told' ) ;
            $this->assertStringEndsWith( 'Max Petit l’administre, mais ne peut pas voir ses fichiers.' , $parts[ 7 ] ) ;
        }
    }

    public function testALinkOfTheOnlyOneWhoManagesTheFolderIsToldToNobody() :void
    {
        $alone = array_values( array_filter( $this->managers() , static fn( object $share ) :bool => ( $share->{ Schema::_TO } ?? null ) === 'users/4711' ) ) ;

        $this->assertCount( 1 , $alone ) ;

        $this->notifier()->notifyLink( MediaClosedChange::LINK_ADDED , 'Contracts' , $alone , '4711' , 'jane.doe@example.org' ) ;

        $this->assertSame( [] , $this->sent ) ;
        $this->assertSame( [] , $this->logged ) ;
    }

    public function testTheMailsOfALinkWaitForTheResponseWhenTheyCan() :void
    {
        $afterResponse = new LaterTasks() ;

        $this->notifier( afterResponse : $afterResponse )->notifyLink( MediaClosedChange::LINK_RESUMED , 'Contracts' , $this->managers() , '73005' , 'jane.doe@example.org' ) ;

        $this->assertSame( [] , $this->sent ) ;

        $afterResponse->run() ;

        $this->assertCount( 1 , $this->sent ) ;
    }

    public function testAMailThatFailsIsLoggedOnly() :void
    {
        $this->notifier( true )->notify( MediaClosedChange::EMPTIED , 'Contracts' , $this->managers() , '73005' , count : 3 ) ;

        $this->assertSame( [] , $this->sent ) ;
        $this->assertStringContainsString( 'SMTP is down.' , implode( PHP_EOL , $this->logged ) ) ;
    }

    public function testNobodyToTellSendsNothing() :void
    {
        $this->notifier()->notify( MediaClosedChange::EMPTIED , 'Contracts' , [] , '73005' , count : 3 ) ;

        $this->assertSame( [] , $this->sent ) ;
        $this->assertSame( [] , $this->logged ) ;
    }

    public function testTheMailsWaitForTheResponseWhenTheyCan() :void
    {
        $afterResponse = new LaterTasks() ;

        $this->notifier( afterResponse : $afterResponse )->notify( MediaClosedChange::EMPTIED , 'Contracts' , $this->managers() , '73005' , count : 3 ) ;

        $this->assertSame( [] , $this->sent ) ;

        $afterResponse->run() ;

        $this->assertStringContainsString( ': 3 fichiers sont à la corbeille. Vous pouvez encore les restaurer.' , $this->texts() ) ;
    }
}
