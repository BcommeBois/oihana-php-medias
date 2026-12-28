<?php

namespace oihana\medias\helpers ;

use Closure ;
use LogicException ;

use oihana\files\exceptions\StorageException ;
use oihana\files\storage\Storage ;

/**
 * Gives a function the path of a file a storage keeps, and returns what it says of it.
 *
 * A storage that keeps no local file gives its content : the function reads it in a temporary file, that goes at once.
 *
 * ```php
 * $threats = mediaReadStored( $storages->get( 'disk' ) , $sha256 , getSvgThreats( ... ) ) ;
 * ```
 *
 * @template T
 *
 * @param Storage           $storage The storage.
 * @param string            $sha256  The hash of the file : the storage holds it.
 * @param Closure(string):T $read    Reads the file, given its path.
 *
 * @return T What the function returns.
 *
 * @throws LogicException   When no temporary file can be made.
 * @throws StorageException When the storage cannot be read.
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\helpers
 */
function mediaReadStored( Storage $storage , string $sha256 , Closure $read ) :mixed
{
    $path = $storage->path( $sha256 ) ;

    if ( $path !== null )
    {
        return $read( $path ) ;
    }

    $temporary = tempnam( sys_get_temp_dir() , 'media-read-' ) ;

    if ( $temporary === false )
    {
        // tempnam() fails only when the temporary directory of the system cannot be written either.
        // @codeCoverageIgnoreStart
        throw new LogicException( 'No temporary file can be made to read a file of a storage.' ) ;
        // @codeCoverageIgnoreEnd
    }

    try
    {
        $stream = $storage->open( $sha256 ) ;

        try
        {
            file_put_contents( $temporary , $stream ) ;
        }
        finally
        {
            fclose( $stream ) ;
        }

        return $read( $temporary ) ;
    }
    finally
    {
        unlink( $temporary ) ;
    }
}
