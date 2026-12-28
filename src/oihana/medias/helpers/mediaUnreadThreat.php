<?php

namespace oihana\medias\helpers ;

use oihana\files\exceptions\FileException ;
use oihana\medias\MediaDepositExaminer ;

use function oihana\files\archive\isOpaqueArchive ;
use function oihana\files\isLockedDocument ;

/**
 * Tells what an antivirus may have left aside in a file it calls clean : ClamAV says nothing of an Office document with a
 * password, nor of an archive it cannot unfold.
 *
 * ```php
 * mediaUnreadThreat( '/tmp/upload-7f3a' ) ; // 'Document.Encrypted'
 * ```
 *
 * @param string $file The path of the file.
 *
 * @return string|null {@see MediaDepositExaminer::LOCKED} for a document with a password, {@see MediaDepositExaminer::OPAQUE}
 *                     for an archive that may not have been read ; null for any other file.
 *
 * @throws FileException When the file cannot be read.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaUnreadThreat( string $file ) :?string
{
    return match ( true )
    {
        isLockedDocument( $file ) => MediaDepositExaminer::LOCKED ,
        isOpaqueArchive ( $file ) => MediaDepositExaminer::OPAQUE ,
        default                   => null ,
    } ;
}
