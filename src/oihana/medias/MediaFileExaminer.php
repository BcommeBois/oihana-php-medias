<?php

namespace oihana\medias ;

use Psr\Log\LoggerInterface ;

use oihana\files\exceptions\FileException ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaScanVerdict ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\exceptions\MediaScannerUnavailableException ;

use function oihana\medias\helpers\mediaUnreadThreat ;

/**
 * Has the antivirus examine a file sent by someone who has an account, before it enters a catalogue. The sender waits
 * for the answer, and knows at once.
 *
 * | What the antivirus says      | What becomes of the file                                                              |
 * |:-----------------------------|:--------------------------------------------------------------------------------------|
 * | clean                        | it enters                                                                             |
 * | infected                     | refused : {@see MediaRejection::INFECTED} ; the journal names what was found          |
 * | not examined, or not whole   | it enters, and the journal says so : a document with a password is an ordinary file   |
 * | nothing : it does not answer | refused : {@see MediaRejection::SCANNER_UNAVAILABLE}, to be sent again later          |
 *
 * A catalogue may have its files left alone (`scan`, {@see MediaSecurity::$scan}). A file received by a share link comes from
 * someone without an account : {@see MediaDepositExaminer} examines it, with stricter rules, whatever its catalogue says.
 *
 * ```php
 * $examiner = new MediaFileExaminer( $catalogues , new ClamavScanner( timeout : 30 ) , $logger ) ;
 *
 * $examiner->examine( 'files' , '/tmp/upload-7f3a' , 'prices.xlsx' , '9001' ) ; // throws : infected
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias
 */
final readonly class MediaFileExaminer
{
    /**
     * Creates the examiner of the files sent.
     *
     * @param Catalogues           $catalogues The catalogues.
     * @param MediaScanner         $scanner    The antivirus. The sender waits for it : keep the time it is given short.
     * @param LoggerInterface|null $logger     The logger of what is found, and of what could not be examined.
     */
    public function __construct
    (
        private Catalogues       $catalogues ,
        private MediaScanner     $scanner ,
        private ?LoggerInterface $logger = null
    )
    {
    }

    /**
     * Has a file examined, when its catalogue wants it. The file is neither moved nor changed.
     *
     * @param string      $catalogue The key of the catalogue the file enters.
     * @param string      $file      The path of the file.
     * @param string|null $name      What the journal names it ; null, its path.
     * @param string|null $sender    The key of who sends it, for the journal ; null when nobody is known.
     *
     * @return void
     *
     * @throws FileException          When the file cannot be read whole.
     * @throws MediaRejectedException When something is found in it, or the antivirus gives no verdict.
     */
    public function examine( string $catalogue , string $file , ?string $name = null , ?string $sender = null ) :void
    {
        if ( !$this->examines( $catalogue ) )
        {
            return ;
        }

        $context = [ 'catalogue' => $catalogue , 'file' => $name ?? $file , 'sender' => $sender ] ;

        try
        {
            $scan = $this->scanner->scan( $file ) ;
        }
        catch ( MediaScannerUnavailableException $error )
        {
            $this->logger?->error( sprintf( 'The antivirus gives no verdict on a file sent, which is refused : %s' , $error->getMessage() ) , $context ) ;

            throw new MediaRejectedException( MediaRejection::SCANNER_UNAVAILABLE , $catalogue , 'The file cannot be examined by the antivirus for now : send it again later.' , $error ) ;
        }

        if ( $scan->verdict === MediaScanVerdict::INFECTED )
        {
            $this->logger?->warning( sprintf( 'The antivirus found "%s" in a file sent, which is refused.' , $scan->threat ) , $context ) ;

            throw new MediaRejectedException( MediaRejection::INFECTED , $catalogue , 'The antivirus found something harmful in the file.' ) ;
        }

        $unread = $scan->isClean() ? mediaUnreadThreat( $file ) : $scan->threat ;

        if ( $unread !== null )
        {
            $this->logger?->notice( sprintf( 'The antivirus could not examine a file sent whole, which is not refused for it : "%s".' , $unread ) , $context ) ;
        }
    }

    /**
     * Whether the files that enter a catalogue are examined : they are, unless its security says otherwise.
     *
     * @param string $catalogue The key of the catalogue.
     *
     * @return bool
     */
    public function examines( string $catalogue ) :bool
    {
        return $this->catalogues->get( $catalogue )?->security->scan !== false ;
    }
}
