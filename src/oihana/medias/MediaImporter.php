<?php

namespace oihana\medias ;

use Closure ;
use ImagickException ;
use InvalidArgumentException ;
use LogicException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;
use oihana\medias\embeds\MediaEmbedRecorder ;
use oihana\medias\enums\MediaCompanionRole ;
use oihana\medias\enums\MediaDuplicates ;
use oihana\medias\enums\MediaManifest ;
use oihana\medias\enums\MediaNature ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaProvenance ;
use oihana\medias\enums\MediaRefusal ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\strings\key ;
use function oihana\files\deleteDirectory ;
use function oihana\files\fileChecksum ;
use function oihana\files\makePrivateTemporaryDirectory ;
use function oihana\medias\helpers\mediaConvertImage ;
use function oihana\medias\helpers\mediaFileName ;
use function oihana\medias\helpers\mediaRightsLeft ;
use function oihana\medias\helpers\mediaTrashCondition ;

/**
 * Brings the media of an archive ({@see MediaExporter}) in a catalogue : the one of the same key, or another.
 *
 * The catalogue is there already : an import neither makes it nor changes its rules. Each media goes through the usual ways
 * in ({@see MediaRecorder}, {@see MediaEmbedRecorder}) : its type, its weight, the check of a SVG, the room. One that is
 * refused stays out, with its reason ; the others enter.
 *
 * - **a media already there** — the same file, or the same media of another site, out of the trash — is neither made again nor
 *   changed. An import that stopped is so run again, and goes on ;
 * - **a folder** of the same name at the same place is used ; a missing one is made. A closed one is never entered ;
 * - **a published media** is published here when the catalogue is public and its rights have not ended ; a catalogue that
 *   publishes its files at once publishes them all ;
 * - **a link to a resource** is made again when the resource is found by its identifier, and its property holds nothing else
 *   ({@see MediaImportLinks}) ;
 * - **what a photo tells of itself** is shown only when the record of the archive showed it, and the catalogue keeps it.
 *
 * A media brought in belongs to nobody : those who manage the catalogue look after it.
 *
 * Without `apply`, nothing is written : every file is read and checked all the same, and the account tells what would be.
 *
 * ```php
 * $told = $importer->import( '/srv/api/exports/icons.zip' ) ;                          // nothing is written
 * $done = $importer->import( '/srv/api/exports/icons.zip' , apply : true ) ;
 * $done = $importer->import( '/srv/api/exports/icons.zip' , 'drawings' , apply : true ) ; // in another catalogue
 *
 * $done->medias  ; // 40
 * $done->present ; // 0
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias
 */
final readonly class MediaImporter
{
    /**
     * Creates the way in of the archives.
     *
     * @param Catalogues                    $catalogues    The register of the catalogues.
     * @param ListModel                     $medias        The model of the records of the media.
     * @param MediaFolders                  $folders       The tree of the folders.
     * @param Storages                      $storages      The storages of the media.
     * @param MediaRecorder                 $recorder      The way in of a file.
     * @param MediaSubtitler                $subtitler     Keeps the subtitles of a video.
     * @param MediaEmbedRecorder|null       $embedRecorder The way in of a media of another site ; null takes none.
     * @param MediaAttacher|null            $attacher      The links between the media and the resources ; null makes none.
     * @param MediaResources|null           $resources     The register of the types of resource.
     * @param MediaResourceIdentifiers|null $identifiers   What names a resource in every instance.
     * @param MediaPurger|null              $purger        The way out of a media whose folder is gone once it entered ; null
     *                                                     leaves it there.
     */
    public function __construct
    (
        private Catalogues                $catalogues ,
        private ListModel                 $medias ,
        private MediaFolders              $folders ,
        private Storages                  $storages ,
        private MediaRecorder             $recorder ,
        private MediaSubtitler            $subtitler ,
        private ?MediaEmbedRecorder       $embedRecorder = null ,
        private ?MediaAttacher            $attacher      = null ,
        private ?MediaResources           $resources     = null ,
        private ?MediaResourceIdentifiers $identifiers   = null ,
        private ?MediaPurger              $purger        = null
    )
    {
    }

    /**
     * The bind variable of the catalogue, when its media are read.
     */
    public const string BIND_CATALOGUE = 'mediaImporterCatalogue' ;

    /**
     * The fields of a record read, to know a media that is already there and to link it.
     */
    public const array FIELDS =
    [
        ...MediaAttacher::MEDIA_FIELDS ,
        Schema::SHA256 => Filter::DEFAULT ,
    ] ;

    /**
     * The start of the name of the directory the files are read in, one at a time.
     */
    public const string TEMPORARY_PREFIX = 'media-import-' ;

    /**
     * The names of the files of a media in this directory.
     */
    private const string FILE_CONTENT   = 'content' ;
    private const string FILE_SUBTITLES = 'subtitles-' ;
    private const string FILE_THUMBNAIL = 'thumbnail' ;

    /**
     * Brings the media of an archive in a catalogue, or tells what would be.
     *
     * @param string                          $file   The path of the archive.
     * @param string|null                     $to     The key of the catalogue the media enter ; null for the one of the archive.
     * @param bool                            $apply  Whether it is written.
     * @param (Closure( string ):void)|null   $starts Called once, before the first write, with the key of the catalogue ; never
     *                                                without `apply`.
     *
     * @return MediaImport
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DirectoryException         When no directory can be made to read the files.
     * @throws FileException              When the archive cannot be read : nothing is written.
     * @throws InvalidArgumentException   When the catalogue has no storage.
     * @throws MediaRejectedException     When the catalogue is not there, or is archived : nothing is written.
     * @throws NotFoundExceptionInterface
     */
    public function import( string $file , ?string $to = null , bool $apply = false , ?Closure $starts = null ) :MediaImport
    {
        $archive   = MediaExportArchive::open( $file ) ;
        $catalogue = $this->catalogues->open( $to ?? $archive->catalogue ) ;
        $folders   = new MediaImportFolders( $this->folders , $catalogue->key , $apply ) ;
        $links     = new MediaImportLinks( $this->attacher , $this->resources , $this->identifiers , $apply ) ;
        $once      = $catalogue->duplicates !== MediaDuplicates::ALLOW ;
        $known     = $this->known( $catalogue->key ) ;
        $free      = $known ;
        $medias    = 0 ;
        $present   = 0 ;
        $published = 0 ;
        $entering  = 0 ;
        $stored    = [] ;
        $refused   = [] ;

        if ( $apply && $starts !== null )
        {
            $starts( $catalogue->key ) ;
        }

        foreach ( $archive->folders as $folder )
        {
            try
            {
                $folders->place( $folder[ MediaManifest::PATH ] , $folder[ Schema::DESCRIPTION ] , $folder[ MediaProp::COLOR ] ) ;
            }
            catch ( MediaRejectedException )
            {
                // Nothing is made in a folder removed meanwhile : the media that go there are refused, one by one.
            }
        }

        $directory = makePrivateTemporaryDirectory( self::TEMPORARY_PREFIX . bin2hex( random_bytes( 8 ) ) ) ;

        try
        {
            foreach ( $archive->entries as $entry )
            {
                $identity = $entry->identity() ;
                $identity = isset( $known[ $identity ] ) ? $identity : $this->identityIn( $catalogue , $archive , $entry , $directory ) ;
                $media    = $free[ $identity ][ 0 ] ?? null ;

                if ( $media !== null )
                {
                    // Where the same file may be there twice, a record answers for one media of the archive only.

                    if ( !$once )
                    {
                        array_shift( $free[ $identity ] ) ;
                    }

                    $links->add( $entry , $media , self::keysOf( $known[ $identity ] ) ) ;
                    $present++ ;
                    continue ;
                }

                try
                {
                    $folder = $folders->place( $entry->folder ) ;

                    if ( $folder === false )
                    {
                        throw new MediaRejectedException( MediaRejection::CLOSED , $catalogue->key , sprintf( 'The folder "%s" is closed here.' , implode( ' / ' , $entry->folder ) ) ) ;
                    }

                    $media = $entry->nature === MediaNature::HOSTED
                           ? $this->host( $catalogue , $archive , $entry , $directory , $folders , $folder , $apply , $entering , $stored )
                           : $this->embed( $catalogue , $archive , $entry , $directory , $folders , $folder , $apply ) ;
                }
                catch ( FileException | ImagickException | MediaRejectedException $exception )
                {
                    $refused[] = new MediaImportIssue( $entry->label() , $exception->getMessage() , $exception instanceof MediaRejectedException ? $exception->reason : Char::EMPTY ) ;
                    continue ;
                }

                $known[ $identity ][] = $media ;

                if ( $once )
                {
                    $free[ $identity ][] = $media ;
                }

                $links->add( $entry , $media , self::keysOf( $known[ $identity ] ) ) ;

                $medias++ ;
                $published += $this->isPublished( $catalogue , $entry ) ? 1 : 0 ;
            }
        }
        finally
        {
            deleteDirectory( $directory ) ;
        }

        $links->write() ;

        return new MediaImport
        (
            catalogue : $catalogue->key ,
            applied   : $apply ,
            medias    : $medias ,
            present   : $present ,
            published : $published ,
            folders   : $folders->made ,
            links     : $links->made ,
            refused   : $refused ,
            kept      : $links->kept ,
            lost      : $links->lost ,
            unlinked  : $links->refused
        ) ;
    }

    /**
     * Lets a media of another site enter, or checks that it may.
     *
     * @return object Its record, or the one it would have.
     *
     * @throws BindException
     * @throws FileException
     * @throws ImagickException
     * @throws MediaRejectedException
     */
    private function embed( Catalogue $catalogue , MediaExportArchive $archive , MediaExportEntry $entry , string $directory , MediaImportFolders $folders , ?string $folder , bool $apply ) :object
    {
        $recorder = $this->embedRecorder ?? throw new MediaRejectedException
        (
            MediaRejection::EMBED_NOT_ALLOWED ,
            $catalogue->key ,
            'The media library takes no media of another site.'
        ) ;

        $thumbnail = $this->thumbnail( $archive , $entry , $directory ) ;

        if ( !$apply )
        {
            $embed = $recorder->check( $catalogue->key , $entry->address , thumbnail : $thumbnail ) ;

            return (object)
            [
                Schema::_KEY            => $entry->identity() ,
                Schema::ADDITIONAL_TYPE => $embed->service->additionalType ,
                MediaProp::CATALOGUE    => $catalogue->key ,
            ] ;
        }

        $ancestors = $folders->ancestorsOf( $folder ) ;
        $reused    = false ;

        $media = $recorder->record
        (
            catalogue  : $catalogue->key ,
            address    : $entry->address ,
            provenance : $entry->provenance ,
            fields     : self::fields( $entry , $folder , $ancestors ) ,
            reused     : $reused ,
            facts      : $entry->facts ,
            thumbnail  : $thumbnail
        ) ;

        return $this->written( $catalogue , $media , $folders , $folder , $ancestors , $reused ) ;
    }

    /**
     * Returns what the record of a media tells, besides what the way in writes : what the archive tells, its folder, and
     * nobody for its owner.
     *
     * @param list<string> $ancestors The path of its folder.
     *
     * @return array<string, mixed>
     */
    private static function fields( MediaExportEntry $entry , ?string $folder , array $ancestors ) :array
    {
        return
        [
            ...$entry->fields ,
            Schema::AUTHOR       => null ,
            Schema::OWNER        => null ,
            MediaProp::ANCESTORS => $ancestors ,
            MediaProp::SERVICE   => null ,
            ...( $folder === null ? [] : [ Schema::IS_PART_OF => $folder ] ) ,
        ] ;
    }

    /**
     * Lets a file enter, with its picture and its subtitles, or checks that it may.
     *
     * @param int                $entering The bytes of the media let in before it by a run that writes nothing, by reference.
     * @param array<string, int> $stored   The bytes they add to the storage, by hash, by reference.
     *
     * @return object Its record, or the one it would have.
     *
     * @throws BindException
     * @throws FileException
     * @throws ImagickException
     * @throws MediaRejectedException
     */
    private function host
    (
        Catalogue          $catalogue ,
        MediaExportArchive $archive ,
        MediaExportEntry   $entry ,
        string             $directory ,
        MediaImportFolders $folders ,
        ?string            $folder ,
        bool               $apply ,
        int                &$entering ,
        array              &$stored
    )
    :object
    {
        $content   = $directory . DIRECTORY_SEPARATOR . self::FILE_CONTENT ;
        $thumbnail = $this->thumbnail( $archive , $entry , $directory ) ;

        // The type of a text is told by an extension : the one of the type it had, whatever its name.

        $filename = mediaFileName( $entry->mimeType , Char::EMPTY , $entry->sha256 ) ;

        $archive->extract( $entry->sha256 , $content ) ;

        $subtitles = $this->subtitles( $catalogue , $archive , $entry , $directory ) ;

        // The way in checks by itself : asked first, it lets no subtitles be stored for a video it refuses.

        $checked = $apply && $subtitles === [] ? null : $this->recorder->check( $catalogue->key , $content , $filename , null , $thumbnail , $entering , (int) array_sum( $stored ) ) ;

        if ( !$apply )
        {
            $entering += $checked->size ;

            if ( $this->storages->forCatalogue( $catalogue )->has( $checked->sha256 ) === false )
            {
                $stored[ $checked->sha256 ] = $checked->size ;
            }

            return (object)
            [
                Schema::_KEY            => $entry->identity() ,
                Schema::CONTENT_SIZE    => $checked->size ,
                Schema::ENCODING_FORMAT => $checked->mimeType ,
                Schema::HEIGHT          => $checked->dimensions[ 1 ] ?? null ,
                Schema::WIDTH           => $checked->dimensions[ 0 ] ?? null ,
                MediaProp::CATALOGUE    => $catalogue->key ,
            ] ;
        }

        // The subtitles first : a file without a record is harmless, a video without its subtitles is a loss.

        $storage    = $this->storages->keyOf( $catalogue ) ;
        $companions = [] ;

        foreach ( $subtitles as $path => $subtitle )
        {
            $companions[] = $this->subtitler->keep( $catalogue->key , $storage , $path , (string) $subtitle->inLanguage , $subtitle->name ) ;
        }

        // The record is written once, whole : what lacked in it after a cut would never be added, the media being there.

        $ancestors = $folders->ancestorsOf( $folder ) ;
        $reused    = false ;

        $media = $this->recorder->record
        (
            catalogue  : $catalogue->key ,
            file       : $content ,
            provenance : $entry->provenance ,
            fields     : self::fields( $entry , $folder , $ancestors ) ,
            source     : $entry->source ,
            reused     : $reused ,
            photoData  : $entry->photoData ,
            filename   : $filename ,
            facts      : $entry->facts ,
            thumbnail  : $thumbnail ,
            examined   : $checked !== null ,
            companions : $companions ,
            published  : $this->isPublished( $catalogue , $entry )
        ) ;

        return $this->written( $catalogue , $media , $folders , $folder , $ancestors , $reused ) ;
    }

    /**
     * Returns what tells a media of the archive from another in the catalogue : its identity, or the hash of the file it
     * becomes when the catalogue keeps this type of image in another. An import run again then finds what it brought.
     * Asked only when the catalogue does not hold the image as it is, as it may from before the conversion was set.
     *
     * An image that cannot be converted keeps its own : the way in refuses it, and says why.
     */
    private function identityIn( Catalogue $catalogue , MediaExportArchive $archive , MediaExportEntry $entry , string $directory ) :string
    {
        $conversion = $entry->nature === MediaNature::HOSTED ? $catalogue->conversion( $entry->mimeType ) : null ;

        if ( $conversion === null )
        {
            return $entry->identity() ;
        }

        $converted = null ;

        try
        {
            $content = $directory . DIRECTORY_SEPARATOR . self::FILE_CONTENT ;

            $archive->extract( $entry->sha256 , $content ) ;

            $converted = mediaConvertImage( $content , $conversion ) ;

            return fileChecksum( $converted ) ;
        }
        catch ( FileException | ImagickException )
        {
            return $entry->identity() ;
        }
        finally
        {
            if ( $converted !== null )
            {
                unlink( $converted ) ;
            }
        }
    }

    /**
     * Whether a media is read without a token once it is there.
     */
    private function isPublished( Catalogue $catalogue , MediaExportEntry $entry ) :bool
    {
        return $catalogue->public
            && $entry->nature === MediaNature::HOSTED
            && ( $entry->published || ( $catalogue->autoPublish && $entry->provenance !== MediaProvenance::DEPOSITED ) )
            && mediaRightsLeft( $entry->fields[ Schema::EXPIRES ] ?? null ) !== 0 ;
    }

    /**
     * Returns the keys of records.
     *
     * @param list<object> $medias
     *
     * @return list<string>
     */
    private static function keysOf( array $medias ) :array
    {
        return array_values( array_filter( array_map( static fn( object $media ) :mixed => $media->{ Schema::_KEY } ?? null , $medias ) , is_string( ... ) ) ) ;
    }

    /**
     * Returns the media of a catalogue, by what tells one from another : its hash, or its identity on its site. The trash and
     * the closed folders are left aside : a file sent elsewhere says nothing of them.
     *
     * @return array<string, list<object>>
     *
     * @throws BindException
     */
    private function known( string $catalogue ) :array
    {
        $binds = [] ;
        $known = [] ;

        $records = $this->medias->list
        ([
            Arango::CONDITIONS   =>
            [
                equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $catalogue , $binds , self::BIND_CATALOGUE ) ) ,
                equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , AQL::NULL ) ,
                mediaTrashCondition() ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        foreach ( $records as $record )
        {
            if ( !is_object( $record ) )
            {
                continue ;
            }

            $sha256   = $record->{ Schema::SHA256 } ?? null ;
            $identity = match ( $record->{ MediaProp::NATURE } ?? null )
            {
                MediaNature::EMBEDDED => MediaExportEntry::identityOf( $record->{ MediaProp::SOURCE } ?? null ) ,
                MediaNature::HOSTED   => is_string( $sha256 ) ? $sha256 : Char::EMPTY ,
                default               => Char::EMPTY ,
            } ;

            if ( $identity !== Char::EMPTY )
            {
                $known[ $identity ][] = $record ;
            }
        }

        return $known ;
    }

    /**
     * Reads the subtitles of a video in the archive, and checks them.
     *
     * @return array<string, MediaCompanion> The subtitles, by the path of their file.
     *
     * @throws FileException
     * @throws MediaRejectedException
     */
    private function subtitles( Catalogue $catalogue , MediaExportArchive $archive , MediaExportEntry $entry , string $directory ) :array
    {
        $told  = str_starts_with( $entry->mimeType , Catalogue::VIDEO_FAMILY ) ? $entry->companions : [] ;
        $told  = array_values( array_filter( $told , static fn( MediaCompanion $companion ) :bool => $companion->role === MediaCompanionRole::SUBTITLE ) ) ;
        $files = [] ;

        if ( count( $told ) > MediaSubtitler::MAX_LANGUAGES )
        {
            throw new MediaRejectedException( MediaRejection::SUBTITLE , $catalogue->key , sprintf( 'A video has subtitles in %d languages at most.' , MediaSubtitler::MAX_LANGUAGES ) ) ;
        }

        foreach ( $told as $index => $subtitle )
        {
            $path = $directory . DIRECTORY_SEPARATOR . self::FILE_SUBTITLES . $index ;

            $archive->extract( $subtitle->sha256 , $path ) ;

            $this->subtitler->check( $catalogue->key , $path , (string) $subtitle->inLanguage , $subtitle->name ) ;

            $files[ $path ] = $subtitle ;
        }

        return $files ;
    }

    /**
     * Reads the picture of a media in the archive.
     *
     * @return string|null The path of its file ; null when it has none.
     *
     * @throws FileException
     */
    private function thumbnail( MediaExportArchive $archive , MediaExportEntry $entry , string $directory ) :?string
    {
        $picture = array_find( $entry->companions , static fn( MediaCompanion $companion ) :bool => $companion->role === MediaCompanionRole::THUMBNAIL ) ;

        if ( $picture === null )
        {
            return null ;
        }

        $path = $directory . DIRECTORY_SEPARATOR . self::FILE_THUMBNAIL ;

        $archive->extract( $picture->sha256 , $path ) ;

        return $path ;
    }

    /**
     * Returns the record a way in wrote, once it has the place of its folder. One the rule `reuse` returned keeps its own.
     *
     * @param list<string> $ancestors The path it was written with.
     *
     * @throws BindException
     * @throws LogicException         When the way in wrote none.
     * @throws MediaRejectedException When its folder is gone : the media does not stay.
     */
    private function written( Catalogue $catalogue , mixed $media , MediaImportFolders $folders , ?string $folder , array $ancestors , bool $reused ) :object
    {
        $key = is_object( $media ) ? ( $media->{ Schema::_KEY } ?? null ) : null ;

        if ( !is_object( $media ) || !is_string( $key ) )
        {
            throw new LogicException( 'The way in wrote no record.' ) ;
        }

        if ( $folder !== null && !$reused && !$folders->settle( $key , $folder , $ancestors ) && $this->purger !== null )
        {
            $this->purger->purge( $media ) ;

            throw new MediaRejectedException( MediaRefusal::FOREIGN_FOLDER , $catalogue->key , 'Its folder was removed meanwhile.' ) ;
        }

        return $media ;
    }
}
