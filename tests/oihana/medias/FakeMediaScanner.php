<?php

namespace tests\oihana\medias ;

use Closure ;
use Throwable ;

use oihana\medias\enums\MediaScanVerdict ;
use oihana\medias\exceptions\MediaScannerUnavailableException ;
use oihana\medias\MediaScan ;
use oihana\medias\MediaScanner ;

/**
 * An examiner of the tests : it says what it is told to say.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
final class FakeMediaScanner implements MediaScanner
{
    /**
     * What happens while a file is examined.
     *
     * @var (Closure(string):void)|null
     */
    public ?Closure $during = null ;

    /**
     * What an examination throws.
     */
    public ?Throwable $error = null ;

    /**
     * What the files examined hold.
     *
     * @var list<string>
     */
    public array $files = [] ;

    /**
     * What it says of a file ; null : it is clean.
     */
    public ?MediaScan $says = null ;

    /**
     * Whether it answers.
     */
    public bool $works = true ;

    public function scan( string $file ) :MediaScan
    {
        if ( !$this->works )
        {
            throw new MediaScannerUnavailableException( 'The examiner is stopped.' ) ;
        }

        $this->files[] = (string) file_get_contents( $file ) ;

        if ( $this->during !== null )
        {
            ( $this->during )( $file ) ;
        }

        return $this->error === null ? ( $this->says ?? new MediaScan( MediaScanVerdict::CLEAN ) ) : throw $this->error ;
    }

    public function version() :string
    {
        return $this->works ? 'Examiner 1.0' : throw new MediaScannerUnavailableException( 'The examiner is stopped.' ) ;
    }
}
