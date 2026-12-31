<?php

namespace oihana\medias ;

use Closure ;
use Imagick ;
use ImagickException ;
use InvalidArgumentException ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;
use oihana\medias\enums\MediaDuplicates ;
use oihana\medias\enums\MediaNature ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaProvenance ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaSource ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\numerics\sum ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\date\isValidTimezone ;
use function oihana\core\date\now ;
use function oihana\core\strings\key ;
use function oihana\files\assertFile ;
use function oihana\files\fileChecksum ;
use function oihana\files\formatFileSize ;
use function oihana\files\images\getImageDimensions ;
use function oihana\files\images\getSvgDimensions ;
use function oihana\files\images\getSvgThreats ;
use function oihana\files\images\readImageData ;
use function oihana\medias\helpers\mediaAdditionalType ;
use function oihana\medias\helpers\mediaAssertSafeSvg ;
use function oihana\medias\helpers\mediaAssertStorageRoom ;
use function oihana\medias\helpers\mediaAutoPublication ;
use function oihana\medias\helpers\mediaConvertedName ;
use function oihana\medias\helpers\mediaConvertImage ;
use function oihana\medias\helpers\mediaExisting ;
use function oihana\medias\helpers\mediaHasPixels ;
use function oihana\medias\helpers\mediaKeptPhotoData ;
use function oihana\medias\helpers\mediaMimeType ;
use function oihana\medias\helpers\mediaPhotoFields ;

/**
 * The only way in of a hosted media : every file, wherever it comes from, enters the media library here. A media of another
 * site, that has no file here, has its own ({@see \oihana\medias\embeds\MediaEmbedRecorder}).
 *
 * A file sent by an account, made by the API or fetched from another source goes through the same checks, in
 * this order, and the first that fails refuses it with a {@see MediaRejectedException} :
 *
 * 1. the catalogue exists ;
 * 2. the file holds something, and weighs no more than the catalogue takes — checked before the file is read ;
 * 3. the type read in its content (never what the client declares) is one the catalogue takes, and one the media library
 *    takes ({@see MediaTypes}) — a catalogue that still names a type no longer taken admits none. The name of the file
 *    counts for a text only, whose type the content often tells badly : a Markdown, a CSV, a note ({@see mediaTextType()}).
 *    An MP4 or a WebM that holds a sound and no picture is a sound, told by its tracks ({@see getSoundMimeType()}) ;
 * 4. a SVG only draws : one that carries code, or loads something from elsewhere, is refused with every reason found
 *    ({@see getSvgThreats()}) — its file is never changed ;
 * 5. an image gives its dimensions without being decoded — those of the image turned upright, as it is seen —, and
 *    has no more pixels than the catalogue takes. A SVG gives those its file tells ({@see getSvgDimensions()}) : it has no
 *    pixels, so no limit is checked, and one that tells nothing enters without any ;
 * 6. the antivirus finds nothing in it ({@see MediaFileExaminer}), when one is given and the catalogue has its files
 *    examined — before anything opens the file whole ;
 * 7. an image the catalogue keeps in another type ({@see Catalogue::conversion()}) is written in it : this new file is the
 *    one kept, weighed and compared from here on, and the file received is left aside ;
 * 8. its SHA-256 hash is computed, and the `duplicates` rule of the catalogue is applied ;
 * 9. there is room : the files of the catalogue, its trash included, stay within its `maxTotalBytes`, and its storage
 *    keeps its own `minFreeBytes` free ({@see Storages::minFreeBytes()}) — a file the storage already holds takes no
 *    more room on it ;
 * 10. the file is stored by its hash, in the storage of the catalogue — after the picture sent with it, when the file is
 *    not an image : one that cannot be used refuses the file too ({@see MediaThumbnailer}) ;
 * 11. the record is written — its `additionalType` told by the type of its content (`ImageObject`, `VideoObject`,
 *    `AudioObject`, or `MediaObject`), and what an image tells of itself, as its catalogue and the sending keep it
 *    ({@see mediaKeptPhotoData()}, {@see mediaPhotoFields()}) : the position, the camera, the author in
 *    `contentLocation` and `exifData` ; the date of the shot, the caption and the keywords when the caller gives none
 *    —, and returned. What the sender tells of the file and the library does not measure is written with it, for the type
 *    of file it tells something of ({@see MediaFacts}) : no check above reads it.
 *
 * A catalogue that publishes its files as soon as they enter (`autoPublish`) has the record published at once, by its
 * `author` ({@see mediaAutoPublication()}). A file received by a share link (`deposited`) never is : it comes from someone
 * without an account, and a person publishes it after having seen it.
 *
 * {@see check()} runs the same checks and writes nothing : what a run tells before it is confirmed.
 *
 * The data of the photo are read in the file received, never an error : a data the file does not give, or cannot be read,
 * is left out. The file stored keeps them all, as it came — but one written in another type, that has none.
 *
 * **The file first, the record after** : a stored file without a record is harmless — a diagnostic finds it —,
 * a record without a file would be a loss. The record is written once, with all it holds : a base that goes away leaves
 * no record that lacks a part. The file given is neither moved nor removed : the caller created it, the caller removes it.
 *
 * A file takes time to enter, and the same one may be sent twice meanwhile. With a transaction ({@see self::__construct()},
 * `$atomic`), the rule `duplicates` is applied once more just before the record is written, and nobody writes in between :
 * the second sending gets the record of the first, or is refused, as if it came later. The antivirus, the conversion and the
 * storage stay out of the transaction, so that a long sending keeps nobody waiting.
 *
 * ```php
 * $media = $recorder->record
 * (
 *     catalogue  : 'posters' ,
 *     file       : '/tmp/upload-7f3a' ,
 *     provenance : MediaProvenance::UPLOADED ,
 *     fields     : [ 'name' => 'Spring fair' ] ,
 *     photoData  : [ 'location' => 'keep' ] ,
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias
 */
final class MediaRecorder
{
    /**
     * Creates the way in.
     *
     * @param Catalogues             $catalogues The catalogues.
     * @param Storages               $storages   The storages of the catalogues.
     * @param InsertModel&ListModel  $model      The model of the collection of the records.
     * @param callable():string|null $clock      Returns the current date, as `now()` writes it (ISO 8601, UTC, with
     *                                           milliseconds) — the format of `created` and `modified`, which the
     *                                           model sets ; `now()` when null.
     * @param string|null            $timezone   The timezone a photo is taken in when its camera writes no offset
     *                                           (`Europe/Paris`) : the date of the shot is read there ; the timezone
     *                                           of PHP when null.
     * @param MediaRoomAlerter|null  $alerter    Told when a file is refused for want of room, to email the team ;
     *                                           null : only the caller knows.
     * @param MediaTypes             $types      The types of file the media library takes : a file of any other is
     *                                           refused, whatever its catalogue says.
     * @param MediaThumbnailer|null  $thumbnailer Keeps the picture sent with a file that is not an image ; null for one made
     *                                           of the storages, the types and the alerter given here.
     * @param MediaFileExaminer|null $examiner   Has the antivirus examine a file ; null examines none.
     * @param (Closure(Closure():mixed):mixed)|null $atomic Runs a work in one transaction, all or none, and returns what the
     *                                           work returns. It holds the records for itself (`exclusive`) ; null has none :
     *                                           the same file sent twice at the same moment may get two records.
     *
     * ```php
     * fn( Closure $work ) :mixed => $database->withTransaction( $work , exclusive : [ 'medias' ] )
     * ```
     *
     * @throws InvalidArgumentException When the timezone is not one PHP knows.
     */
    public function __construct
    (
        private readonly Catalogues            $catalogues  ,
        private readonly Storages              $storages    ,
        private readonly InsertModel&ListModel $model       ,
        ?callable                              $clock       = null ,
        ?string                                $timezone    = null ,
        private readonly ?MediaRoomAlerter     $alerter     = null ,
        private readonly MediaTypes            $types       = new MediaTypes() ,
        ?MediaThumbnailer                      $thumbnailer = null ,
        private readonly ?MediaFileExaminer    $examiner    = null ,
        private readonly ?Closure              $atomic      = null
    )
    {
        $timezone ??= date_default_timezone_get() ;

        if ( !isValidTimezone( $timezone ) )
        {
            throw new InvalidArgumentException( sprintf( 'The timezone "%s" is not one PHP knows.' , $timezone ) ) ;
        }

        $this->clock       = $clock ;
        $this->thumbnailer = $thumbnailer ?? new MediaThumbnailer( $storages , $types , $alerter ) ;
        $this->timezone    = $timezone ;
    }

    /**
     * The bind variable of the catalogue, when a duplicate is looked for.
     */
    public const string BIND_CATALOGUE = 'mediaRecorderCatalogue' ;

    /**
     * The bind variable of the closed folder the file enters, when a duplicate is looked for.
     */
    public const string BIND_CLOSED_IN = 'mediaRecorderClosedIn' ;

    /**
     * The bind variable of the hash, when a duplicate is looked for.
     */
    public const string BIND_SHA256 = 'mediaRecorderSha256' ;

    /**
     * The variable of the sum of the sizes of the files of a catalogue.
     */
    public const string BYTES = 'bytes' ;

    /**
     * The properties the way in writes itself : the fields given by the caller can never write them. What the sender
     * tells of the file comes by its own way ({@see MediaFacts}).
     */
    public const array COMPUTED =
    [
        Schema::_KEY            ,
        Schema::ADDITIONAL_TYPE ,
        Schema::CONTENT_LOCATION ,
        Schema::CONTENT_SIZE    ,
        Schema::CREATED         ,
        Schema::DATE_PUBLISHED  ,
        Schema::DURATION        ,
        Schema::ENCODING_FORMAT ,
        Schema::EXIF_DATA       ,
        Schema::HEIGHT          ,
        Schema::MODIFIED        ,
        Schema::NUMBER_OF_PAGES ,
        Schema::SHA256          ,
        Schema::UPLOAD_DATE     ,
        Schema::WIDTH           ,
        MediaProp::CATALOGUE    ,
        MediaProp::COMPANIONS   ,
        MediaProp::NATURE       ,
        MediaProp::PEAKS        ,
        MediaProp::PROVENANCE   ,
        MediaProp::PUBLISHED_BY ,
        MediaProp::SOURCE       ,
        MediaProp::STORAGE      ,
    ] ;

    /**
     * The detail of a refusal that lists what makes a SVG unsafe, values of {@see \oihana\files\enums\SvgThreat}.
     */
    public const string THREATS = 'threats' ;

    /**
     * The keys the identity of a file at its source may hold.
     */
    private const array SOURCE_KEYS =
    [
        MediaSource::CHECKSUM      ,
        MediaSource::DATE_MODIFIED ,
        MediaSource::IDENTIFIER    ,
        MediaSource::NAME          ,
    ] ;

    /**
     * The injected clock, if any.
     *
     * @var callable():string|null
     */
    private $clock ;

    /**
     * Keeps the picture sent with a file that is not an image.
     */
    private readonly MediaThumbnailer $thumbnailer ;

    /**
     * The timezone a photo is taken in when its camera writes no offset.
     */
    private readonly string $timezone ;

    /**
     * Tells whether a file may enter a catalogue, and what is read of it : the checks of {@see record()}, in the same order.
     * Nothing is stored, no record is written, and the team is told nothing of a want of room.
     *
     * Several files that would enter together are checked one after the other : `entering` and `stored` hold the bytes of
     * those already let in, so that the last is refused when there is no room for all.
     *
     * The room the picture takes on the storage is not counted, and a picture damaged after its header is only found when it
     * is written again, by {@see record()}.
     *
     * ```php
     * $entry = $recorder->check( 'posters' , '/tmp/upload-7f3a' , 'fair.png' , entering : $bytes , stored : $bytes ) ;
     * $bytes += $entry->size ;
     * ```
     *
     * @param string      $catalogue The key of the catalogue the file would enter.
     * @param string      $file      The path of the file.
     * @param string|null $filename  The name of the file where it comes from, with its extension : it tells the type of a text.
     * @param string|null $closedIn  The key of the closed folder the file would enter ; null for none.
     * @param string|null $thumbnail The path of the picture that shows a file that is not an image ; left aside for an image.
     * @param int         $entering  The bytes that enter the catalogue before the file, and are not there yet.
     * @param int         $stored    The bytes that enter its storage before the file, and are not there yet : a file the
     *                               storage already holds counts for none.
     *
     * @return MediaEntry
     *
     * @throws MediaRejectedException   When the file breaks a rule of its catalogue.
     * @throws InvalidArgumentException When the catalogue has no storage.
     * @throws FileException            When the file, or its picture, does not exist or cannot be read.
     * @throws StorageException         When the storage cannot be read.
     */
    public function check
    (
        string  $catalogue ,
        string  $file ,
        ?string $filename  = null ,
        ?string $closedIn  = null ,
        ?string $thumbnail = null ,
        int     $entering  = 0 ,
        int     $stored    = 0
    )
    :MediaEntry
    {
        $rules      = $this->catalogues->open( $catalogue ) ;
        $storageKey = $this->storages->keyOf( $rules ) ;
        $converted  = null ;

        try
        {
            $entry = $this->inspect( $rules , $file , [ $filename ] , closedIn : $closedIn , converted : $converted ) ;
        }
        finally
        {
            self::discard( $converted ) ;
        }

        if ( $entry->existing !== null )
        {
            return $entry ;
        }

        $this->assertRoom( $rules , $storageKey , $entry , entering : $entering , stored : $stored ) ;

        if ( $thumbnail !== null && !mediaHasPixels( $entry->mimeType ) )
        {
            $this->thumbnailer->check( $catalogue , $thumbnail ) ;
        }

        return $entry ;
    }

    /**
     * Lets a file enter the media library, and returns its record.
     *
     * @param string                    $catalogue  The key of the catalogue the file enters.
     * @param string                    $file       The path of the file.
     * @param string                    $provenance How the file came, one of {@see MediaProvenance}.
     * @param array<string, mixed>      $fields     The properties the caller gives (`name`, `caption`…) ; none of {@see COMPUTED}.
     * @param array<string, mixed>|null $source     The identity of the file at the source it came from, with the keys of {@see MediaSource} ; `name` and `identifier` required.
     * @param bool                      $reused     Set to `true` when the rule `reuse` returns the record that already held the file, to `false` when a record is written.
     * @param array<mixed, mixed>       $photoData  The choices of the sending on the data of the photo : `keep` or `drop` by data of {@see \oihana\medias\enums\MediaPhotoData} ; never more than the catalogue allows.
     * @param array<string, string>     $photoRules The rules of the property the file is sent through, on the data of the photo : they only narrow those of the catalogue ({@see mediaKeptPhotoData()}).
     * @param Closure(string):bool|null $reusable   Whether the rule `reuse` may return the record of a key ; null for any. A file held only by records it may not return gets a new one.
     * @param string|null               $filename   The name of the file where it comes from, with its extension : it tells the type of a text, and is not kept. Without an extension, the `name` of the fields is read instead.
     * @param list<string>              $mimeTypes  The types the property the file is sent through takes ; none, any. The name or the tracks tell a type only when the property takes it ; the property itself judges the media afterwards.
     * @param MediaFacts|null           $facts      What the sender tells of the file, that the library does not measure ; what tells nothing of its type is left aside. A record the rule `reuse` returns stays as it is.
     * @param string|null               $thumbnail  The path of the picture that shows a file that is not an image ({@see MediaThumbnailer}) ; left aside for an image, and for a record the rule `reuse` returns.
     * @param bool                      $examined   Whether the antivirus has examined the file already : it is not asked again. Never what the sender says.
     * @param list<MediaCompanion>      $companions The files that go with it, stored already, as the subtitles of a video ({@see MediaSubtitler::keep()}) : they follow its picture. Left aside for a record the rule `reuse` returns.
     * @param bool                      $published  Whether it is published as it enters, by nobody ; the caller judged that it may be. A catalogue that publishes its files at once does it by itself.
     *
     * @return mixed The record written — or, with the rule `reuse`, the record that already held the file.
     *
     * @throws MediaRejectedException   When the file breaks a rule of its catalogue : nothing is stored, no record is written.
     * @throws InvalidArgumentException When the provenance, the fields, the source or the choices on the data of the photo cannot be read, or the catalogue has no storage.
     * @throws FileException            When the file does not exist or cannot be read.
     * @throws ImagickException         When the picture that shows the file cannot be written again.
     * @throws StorageException         When the file cannot be stored.
     */
    public function record
    (
        string      $catalogue ,
        string      $file ,
        string      $provenance ,
        array       $fields     = [] ,
        ?array      $source     = null ,
        bool        &$reused    = false ,
        array       $photoData  = [] ,
        array       $photoRules = [] ,
        ?Closure    $reusable   = null ,
        ?string     $filename   = null ,
        array       $mimeTypes  = [] ,
        ?MediaFacts $facts      = null ,
        ?string     $thumbnail  = null ,
        bool        $examined   = false ,
        array       $companions = [] ,
        bool        $published  = false
    )
    :mixed
    {
        $reused = false ;

        self::assertEntry( $provenance , $fields ) ;

        $source = $source === null ? null : $this->source( $source ) ;

        $rules = $this->catalogues->open( $catalogue ) ;

        $kept = mediaKeptPhotoData( $rules , $photoData , $photoRules ) ;

        $storageKey = $this->storages->keyOf( $rules ) ;
        $storage    = $this->storages->forCatalogue( $rules ) ;

        $converted = null ;

        try
        {
            $entry = $this->inspect
            (
                rules     : $rules ,
                file      : $file ,
                names     : [ $filename , $fields[ Schema::NAME ] ?? null ] ,
                mimeTypes : $mimeTypes ,
                closedIn  : $fields[ MediaProp::CLOSED_IN ] ?? null ,
                reusable  : $reusable ,
                converted : $converted ,
                examined  : $examined ,
                sender    : $fields[ Schema::AUTHOR ] ?? $fields[ MediaProp::SERVICE ] ?? null
            ) ;

            $stored = $converted ?? $file ;

            if ( $entry->existing !== null )
            {
                $storage->put( $entry->sha256 , $stored ) ;

                $reused = true ;

                return $entry->existing ;
            }

            $this->assertRoom( $rules , $storageKey , $entry , $this->alerter ) ;

            if ( $thumbnail !== null && !mediaHasPixels( $entry->mimeType ) )
            {
                $companions = [ $this->thumbnailer->keep( $catalogue , $storageKey , $thumbnail ) , ...$companions ] ;
            }

            $storage->put( $entry->sha256 , $stored ) ;

            $now = $this->clock !== null ? ( $this->clock )() : now() ;

            $record =
            [
                ...( mediaHasPixels( $entry->mimeType ) ? $this->photoFields( $file , $kept , $fields ) : [] ) ,
                ...$fields ,
                ...( $facts?->of( $entry->mimeType ) ?? [] ) ,
                MediaProp::CATALOGUE    => $catalogue ,
                MediaProp::NATURE       => MediaNature::HOSTED ,
                MediaProp::PROVENANCE   => $provenance ,
                MediaProp::STORAGE      => $storageKey ,
                Schema::ADDITIONAL_TYPE => mediaAdditionalType( $entry->mimeType , $this->types ) ,
                Schema::ENCODING_FORMAT => $entry->mimeType ,
                Schema::CONTENT_SIZE    => $entry->size ,
                Schema::SHA256          => $entry->sha256 ,
                Schema::UPLOAD_DATE     => $now ,
            ] ;

            if ( $entry->from !== null && is_string( $record[ Schema::NAME ] ?? null ) )
            {
                $record[ Schema::NAME ] = mediaConvertedName( $record[ Schema::NAME ] , $entry->from , $entry->mimeType ) ;
            }

            if ( $companions !== [] )
            {
                $record[ MediaProp::COMPANIONS ] = array_map( static fn( MediaCompanion $companion ) :array => $companion->toArray() , $companions ) ;
            }

            if ( $entry->dimensions !== null )
            {
                [ $record[ Schema::WIDTH ] , $record[ Schema::HEIGHT ] ] = $entry->dimensions ;
            }

            if ( $source !== null )
            {
                $record[ MediaProp::SOURCE ] = $source ;
            }

            if ( $provenance !== MediaProvenance::DEPOSITED )
            {
                $record = [ ...$record , ...mediaAutoPublication( $rules , $record , $fields[ Schema::AUTHOR ] ?? null , $now ) ] ;
            }

            if ( $published && !isset( $record[ Schema::DATE_PUBLISHED ] ) )
            {
                $record[ Schema::DATE_PUBLISHED  ] = $now ;
                $record[ MediaProp::PUBLISHED_BY ] = null ;
            }

            return $this->insert( $rules , $entry->sha256 , $record , $reusable , $reused ) ;
        }
        finally
        {
            self::discard( $converted ) ;
        }
    }

    /**
     * Checks what comes with a media, whatever it is : how it came, and that the properties given are not ones a way in
     * writes itself.
     *
     * @param string               $provenance How the media came, one of {@see MediaProvenance}.
     * @param array<string, mixed> $fields     The properties the caller gives.
     * @param list<string>         $computed   The properties the way in writes itself.
     *
     * @return void
     *
     * @throws InvalidArgumentException When the provenance or the fields cannot be read.
     */
    public static function assertEntry( string $provenance , array $fields , array $computed = self::COMPUTED ) :void
    {
        if ( !MediaProvenance::includes( $provenance , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'The provenance "%s" is not one the media library knows.' , $provenance ) ) ;
        }

        $forbidden = array_intersect( array_map( strval( ... ) , array_keys( $fields ) ) , $computed ) ;

        if ( $forbidden !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'The media library writes these properties itself : %s.' , implode( ', ' , $forbidden ) ) ) ;
        }
    }

    /**
     * Refuses a file there is no room for : in its catalogue, or on its storage.
     *
     * @param Catalogue             $rules      The catalogue.
     * @param string                $storageKey The key of its storage ({@see mediaAssertStorageRoom()}).
     * @param MediaEntry            $entry      The file.
     * @param MediaRoomAlerter|null $alerter    Told of the refusal ; null : only the caller knows.
     * @param int                   $entering   The bytes that enter the catalogue before the file, and are not there yet.
     * @param int                   $stored     The bytes that enter the storage before the file, and are not there yet.
     *
     * @return void
     *
     * @throws MediaRejectedException When the catalogue or the storage has no room for the file.
     */
    private function assertRoom( Catalogue $rules , string $storageKey , MediaEntry $entry , ?MediaRoomAlerter $alerter = null , int $entering = 0 , int $stored = 0 ) :void
    {
        if ( $rules->maxTotalBytes !== null )
        {
            $used = $this->catalogueBytes( $rules->key ) + $entering ;

            if ( $used + $entry->size > $rules->maxTotalBytes )
            {
                $alerter?->refusedCatalogue( $rules->key , $used , $rules->maxTotalBytes ) ;

                throw new MediaRejectedException
                (
                    MediaRejection::CATALOGUE_FULL ,
                    $rules->key ,
                    sprintf
                    (
                        'The files of the catalogue "%s" take %s of the %s it has room for : the file of %s does not fit.' ,
                        $rules->key ,
                        formatFileSize( $used ) ,
                        formatFileSize( $rules->maxTotalBytes ) ,
                        formatFileSize( $entry->size )
                    )
                ) ;
            }
        }

        mediaAssertStorageRoom( $this->storages , $storageKey , $rules->key , $entry->sha256 , $entry->size , $alerter , $stored ) ;
    }

    /**
     * The room the files of a catalogue take, in bytes : the sum of the sizes of its records, its trash included — a
     * media thrown away keeps its file until the purge.
     *
     * @param string $catalogue The key of the catalogue.
     *
     * @return int
     */
    private function catalogueBytes( string $catalogue ) :int
    {
        $binds = [] ;

        $rows = $this->model->list
        ([
            Arango::CONDITIONS =>
            [
                equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $catalogue , $binds , self::BIND_CATALOGUE ) ) ,
            ] ,
            Arango::BINDS   => $binds ,
            Arango::COLLECT => [ AQL::AGGREGATE => [ self::BYTES => sum( key( Schema::CONTENT_SIZE , AQL::DOC ) ) ] ] ,
        ]) ;

        $row   = $rows[ 0 ] ?? null ;
        $bytes = is_object( $row ) ? ( $row->{ self::BYTES } ?? 0 ) : 0 ;

        return is_numeric( $bytes ) ? (int) $bytes : 0 ;
    }

    /**
     * Writes an image in the type its catalogue keeps, and refuses one that cannot be, or that then weighs too much.
     *
     * @param Catalogue       $rules      The catalogue.
     * @param string          $file       The path of the image received.
     * @param MediaConversion $conversion What the catalogue does with it.
     *
     * @return string The path of the file written : the caller removes it.
     *
     * @throws MediaRejectedException When the image cannot be written in this type, or weighs more than the catalogue takes.
     * @throws FileException          When the file cannot be written.
     */
    private function convert( Catalogue $rules , string $file , MediaConversion $conversion ) :string
    {
        try
        {
            $converted = mediaConvertImage( $file , $conversion ) ;
        }
        catch ( ImagickException )
        {
            throw new MediaRejectedException
            (
                MediaRejection::UNREADABLE_IMAGE ,
                $rules->key ,
                sprintf( 'The image of type "%s" cannot be written as "%s".' , $conversion->from , $conversion->to )
            ) ;
        }

        $size = (int) filesize( $converted ) ;

        if ( $size > $rules->maxBytes )
        {
            unlink( $converted ) ;

            throw new MediaRejectedException
            (
                MediaRejection::TOO_LARGE ,
                $rules->key ,
                sprintf( 'Written as "%s", the image weighs %d bytes, the catalogue "%s" takes %d at most.' , $conversion->to , $size , $rules->key , $rules->maxBytes )
            ) ;
        }

        return $converted ;
    }

    /**
     * Reads the dimensions of an image, and refuses one that has too many pixels.
     *
     * A SVG has no pixels : its dimensions are those its file tells, they give its shape, and are never refused. A type that
     * is not an image is not measured.
     *
     * @return array{0: int, 1: int}|null
     *
     * @throws MediaRejectedException When the image cannot be measured, or has too many pixels.
     * @throws FileException          When the file cannot be read.
     */
    private function dimensions( Catalogue $rules , string $file , string $mimeType ) :?array
    {
        if ( $mimeType === ImageMimeType::SVG )
        {
            return getSvgDimensions( $file ) ;
        }

        if ( !mediaHasPixels( $mimeType ) )
        {
            return null ;
        }

        $dimensions = getImageDimensions( $file ) ?? throw new MediaRejectedException
        (
            MediaRejection::UNREADABLE_IMAGE ,
            $rules->key ,
            sprintf( 'The image of type "%s" cannot be measured.' , $mimeType )
        ) ;

        [ $width , $height ] = $dimensions ;

        if ( $rules->maxPixels !== null && $width * $height > $rules->maxPixels )
        {
            throw new MediaRejectedException
            (
                MediaRejection::TOO_MANY_PIXELS ,
                $rules->key ,
                sprintf( 'The image has %d × %d pixels, the catalogue "%s" takes %d at most.' , $width , $height , $rules->key , $rules->maxPixels )
            ) ;
        }

        return $dimensions ;
    }

    /**
     * Removes the file an image was written in, once it is stored or refused.
     *
     * @param string|null $converted Its path ; null when nothing was converted.
     *
     * @return void
     */
    private static function discard( ?string $converted ) :void
    {
        if ( $converted !== null && is_file( $converted ) )
        {
            unlink( $converted ) ;
        }
    }

    /**
     * Applies the rule `duplicates` of a catalogue to a file.
     *
     * @param Catalogue                 $rules    The catalogue.
     * @param string                    $sha256   The hash of the file.
     * @param mixed                     $closedIn The key of the closed folder the file enters ; null for none.
     * @param Closure(string):bool|null $reusable Whether the rule `reuse` may return the record of a key ; null for any.
     *
     * @return object|null The record the rule `reuse` returns ; null when the file gets a new one.
     *
     * @throws MediaRejectedException When the catalogue refuses the duplicates, and holds the file.
     */
    private function duplicate( Catalogue $rules , string $sha256 , mixed $closedIn , ?Closure $reusable ) :?object
    {
        if ( $rules->duplicates === MediaDuplicates::ALLOW )
        {
            return null ;
        }

        $refused  = $rules->duplicates === MediaDuplicates::REFUSE ;
        $existing = $this->existing( $rules->key , $sha256 , $closedIn , $refused ? null : $reusable ) ;

        if ( $refused && $existing !== null )
        {
            throw new MediaRejectedException( MediaRejection::DUPLICATE , $rules->key , sprintf( 'The catalogue "%s" already holds this file.' , $rules->key ) ) ;
        }

        return $existing ;
    }

    /**
     * Writes a record, once the rule `duplicates` of its catalogue is applied again, in one transaction : the same file may have
     * entered since it was checked. Without a transaction, or for a catalogue that allows the duplicates, it is written as it is.
     *
     * @param Catalogue                 $rules    The catalogue.
     * @param string                    $sha256   The hash of the file.
     * @param array<mixed>              $record   The record.
     * @param Closure(string):bool|null $reusable Whether the rule `reuse` may return the record of a key ; null for any.
     * @param bool                      $reused   Set to `true` when the record of the file is returned in place of this one.
     *
     * @return mixed The record written, or the one that entered meanwhile.
     *
     * @throws MediaRejectedException When the file entered meanwhile and the catalogue refuses the duplicates.
     */
    private function insert( Catalogue $rules , string $sha256 , array $record , ?Closure $reusable , bool &$reused ) :mixed
    {
        if ( $this->atomic === null || $rules->duplicates === MediaDuplicates::ALLOW )
        {
            return $this->model->insert( [ Arango::DOC => $record ] ) ;
        }

        return ( $this->atomic )( function() use ( $record , $reusable , &$reused , $rules , $sha256 ) :mixed
        {
            $existing = $this->duplicate( $rules , $sha256 , $record[ MediaProp::CLOSED_IN ] ?? null , $reusable ) ;
            $reused   = $existing !== null ;

            return $existing ?? $this->model->insert( [ Arango::DOC => $record ] ) ;
        } ) ;
    }

    /**
     * Runs the checks of the way in that ask nothing of the room, and tells what is read of the file. Nothing is stored.
     *
     * @param Catalogue                 $rules     The catalogue.
     * @param string                    $file      The path of the file.
     * @param list<mixed>               $names     The names that may tell the type of a text, the first with an extension first.
     * @param list<string>              $mimeTypes The types the property the file is sent through takes ; none, any.
     * @param mixed                     $closedIn  The key of the closed folder the file enters ; null for none.
     * @param Closure(string):bool|null $reusable  Whether the rule `reuse` may return the record of a key ; null for any.
     * @param string|null               $converted Set to the path of the file to keep, when the catalogue keeps the image in
     *                                             another type : the caller removes it, even after a refusal.
     * @param bool                      $examined  Whether the antivirus has examined the file already.
     * @param mixed                     $sender    The key of who sends the file, for the journal ; null when nobody is known.
     *
     * @return MediaEntry What is read of the file to keep.
     *
     * @throws MediaRejectedException When the file breaks a rule of its catalogue.
     * @throws FileException          When the file does not exist or cannot be read.
     */
    private function inspect( Catalogue $rules , string $file , array $names , array $mimeTypes = [] , mixed $closedIn = null , ?Closure $reusable = null , ?string &$converted = null , bool $examined = false , mixed $sender = null ) :MediaEntry
    {
        assertFile( $file ) ;

        clearstatcache( true , $file ) ;

        $size = (int) filesize( $file ) ;

        if ( $size === 0 )
        {
            throw new MediaRejectedException( MediaRejection::EMPTY , $rules->key , 'The file holds nothing.' ) ;
        }

        if ( $size > $rules->maxBytes )
        {
            throw new MediaRejectedException
            (
                MediaRejection::TOO_LARGE ,
                $rules->key ,
                sprintf( 'The file weighs %d bytes, the catalogue "%s" takes %d at most.' , $size , $rules->key , $rules->maxBytes )
            ) ;
        }

        $mimeType = mediaMimeType( $rules , $this->types , $file , $names , $mimeTypes ) ;

        if ( !$rules->receives( $mimeType ) )
        {
            throw new MediaRejectedException
            (
                MediaRejection::TYPE_NOT_ALLOWED ,
                $rules->key ,
                sprintf( 'The catalogue "%s" does not take the type "%s".' , $rules->key , $mimeType )
            ) ;
        }

        $conversion = $rules->conversion( $mimeType ) ;
        $refused    = array_find( [ $mimeType , $conversion->to ?? $mimeType ] , fn( string $type ) :bool => !$this->types->admits( $type ) ) ;

        if ( $refused !== null )
        {
            throw new MediaRejectedException
            (
                MediaRejection::TYPE_NOT_ALLOWED ,
                $rules->key ,
                sprintf( 'The media library does not take the type "%s".' , $refused )
            ) ;
        }

        if ( $mimeType === ImageMimeType::SVG )
        {
            mediaAssertSafeSvg( $rules->key , getSvgThreats( $file ) ) ;
        }

        $dimensions = $this->dimensions( $rules , $file , $mimeType ) ;

        if ( !$examined )
        {
            $name = array_find( $names , static fn( mixed $name ) :bool => is_string( $name ) && $name !== '' ) ;

            $this->examiner?->examine( $rules->key , $file , is_string( $name ) ? $name : null , is_string( $sender ) ? $sender : null ) ;
        }

        if ( $conversion !== null )
        {
            $converted = $this->convert( $rules , $file , $conversion ) ;
            $file      = $converted ;
            $mimeType  = $conversion->to ;
            $size      = (int) filesize( $converted ) ;
        }

        $sha256 = fileChecksum( $file ) ;

        $existing = $this->duplicate( $rules , $sha256 , $closedIn , $reusable ) ;

        return new MediaEntry( $mimeType , $size , $sha256 , $dimensions , $existing , $conversion?->from ) ;
    }

    /**
     * Returns the properties a photo fills with what it tells of itself : the data kept, but the date of the shot, the
     * caption and the keywords the caller already gives. A file whose data cannot be read fills nothing.
     *
     * @param string               $file   The path of the image.
     * @param list<string>         $kept   The data kept ({@see mediaKeptPhotoData()}).
     * @param array<string, mixed> $fields The properties the caller gives.
     *
     * @return array<string, mixed>
     */
    private function photoFields( string $file , array $kept , array $fields ) :array
    {
        if ( $kept === [] )
        {
            return [] ;
        }

        $image = new Imagick() ;

        try
        {
            $image->pingImage( $file ) ;

            return array_diff_key( mediaPhotoFields( readImageData( $image ) , $kept , $this->timezone ) , $fields ) ;
        }
        catch ( ImagickException )
        {
            return [] ;
        }
        finally
        {
            $image->clear() ;
        }
    }

    /**
     * Returns the record of the catalogue that already holds a file, or null ({@see mediaExisting()}). A record of a closed
     * folder is not one : a file sent elsewhere says nothing of it ; in a closed folder, only its own records count.
     *
     * @param string                    $catalogue The key of the catalogue.
     * @param string                    $sha256    The hash of the file.
     * @param mixed                     $closedIn  The key of the closed folder the file enters ; null for none.
     * @param Closure(string):bool|null $reusable  Whether the record of a key may be returned ; null for any.
     */
    private function existing( string $catalogue , string $sha256 , mixed $closedIn = null , ?Closure $reusable = null ) :?object
    {
        $binds = [] ;

        $conditions =
        [
            equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $catalogue , $binds , self::BIND_CATALOGUE ) ) ,
            equal( key( Schema::SHA256       , AQL::DOC ) , aqlBind( $sha256    , $binds , self::BIND_SHA256    ) ) ,
            equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , $closedIn === null ? AQL::NULL : aqlBind( $closedIn , $binds , self::BIND_CLOSED_IN ) ) ,
        ] ;

        return mediaExisting( $this->model , $conditions , $binds , $reusable ) ;
    }

    /**
     * Checks the identity of a file at its source : only the keys of {@see MediaSource}, a name and an identifier.
     *
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException When the identity cannot be read.
     */
    private function source( array $source ) :array
    {
        $unknown = array_diff( array_map( strval( ... ) , array_keys( $source ) ) , self::SOURCE_KEYS ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'The source of a media has keys it does not know : %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        foreach ( [ MediaSource::NAME , MediaSource::IDENTIFIER ] as $required )
        {
            if ( !is_string( $source[ $required ] ?? null ) || trim( $source[ $required ] ) === '' )
            {
                throw new InvalidArgumentException( sprintf( 'The source of a media must have a "%s".' , $required ) ) ;
            }
        }

        return $source ;
    }
}
