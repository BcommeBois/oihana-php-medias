<?php

namespace oihana\medias ;

use Closure ;
use LogicException ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\exceptions\BindException ;
use oihana\medias\enums\MediaClosedField ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaShareObject ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateManyModel ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\numerics\sum ;
use function oihana\arango\db\functions\strings\lower ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\arango\db\operators\ternary ;
use function oihana\core\objects\toAssociativeArray ;
use function oihana\core\strings\key ;
use function oihana\medias\helpers\mediaFolderCondition ;
use function oihana\medias\helpers\mediaTrashCondition ;

/**
 * The tree of the folders of the media library : what the controllers ask of it before they write.
 *
 * A folder belongs to one catalogue ; `isPartOf` holds the key of its parent, null at the root of the catalogue. A
 * media lies in one folder the same way. Both keep their path, `ancestors` : the keys of the folders above them, from
 * the root to the parent — `[]` at the root. The questions :
 *
 * - {@see ancestorsOf()} — the path of what lies in a folder ;
 * - {@see find()} — the folder of a key ;
 * - {@see belongsTo()} — whether a key names a folder of a catalogue (null : the root, always) ;
 * - {@see isWithin()} — whether a folder lies under another, or is that one : a folder never goes under itself ;
 * - {@see nameTaken()} — whether a name is already taken among the folders of a parent, case and edge spaces ignored ;
 *   {@see childOf()} — the folder that has it ;
 * - {@see isEmpty()} — whether a folder holds no folder and no media out of the trash ;
 * - {@see closedInOf()} — the closed folder what lies in a folder lies in ; {@see enclosed()} — what closing it closes ;
 *   {@see isTrashing()} — whether the trash holds media of it ; {@see misplaced()} — what is not marked with its place ;
 * - {@see closed()} — the closed folders and the folders they hold ; {@see weigh()} — how much each holds.
 *
 * And four writes : {@see make()} — a new folder —, {@see carry()} — the path of everything a folder holds, once the
 * folder has moved, was closed or was opened —, {@see settle()} — the place of what was written while its folder was
 * moved, closed or opened —, and {@see sweep()} — the media of a closed folder put in the trash.
 *
 * ```php
 * $folders = new MediaFolders( $foldersModel , $mediasModel ) ;
 *
 * if ( !$folders->belongsTo( $parent , 'products' ) ) { ... } // 422
 * if ( $folders->nameTaken( 'products' , $parent , 'Pin' ) ) { ... } // 409
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias
 */
final class MediaFolders
{
    /**
     * Creates the tree.
     *
     * @param CountModel&GetModel&InsertModel&ListModel&UpdateManyModel $model The model of the folders.
     * @param (CountModel&ListModel&UpdateManyModel)|null     $medias The model of the media ; needed by {@see isEmpty()} and {@see carry()} only.
     * @param (Closure(Closure():mixed):mixed)|null            $atomic Runs a work in one transaction, all or none, and
     *                                                                 returns what the work returns ; needed to close or
     *                                                                 open a folder. It holds the folders, the media,
     *                                                                 their shares and their share links for itself
     *                                                                 (`exclusive`) : a file sent meanwhile waits, and is
     *                                                                 settled after ({@see settle()}). It holds the links
     *                                                                 between the media and the resources too, when there
     *                                                                 are some : a media thrown away is not put in a
     *                                                                 resource in between ({@see MediaAttacher}).
     *
     * ```php
     * fn( Closure $work ) :mixed => $database->withTransaction
     * (
     *     $work ,
     *     exclusive : [ 'medias' , 'folders' , 'shares' , 'share_links' , 'resource_has_media' ]
     * )
     * ```
     */
    public function __construct
    (
        private readonly CountModel&GetModel&InsertModel&ListModel&UpdateManyModel $model ,
        private readonly ( CountModel&ListModel&UpdateManyModel )|null             $medias = null ,
        private readonly ?Closure                                                  $atomic = null
    )
    {
    }

    /**
     * The name of the bind variable of a path, in the search of the media of a wrong place.
     */
    public const string BIND_ANCESTORS = 'mediaFoldersAncestors' ;

    /**
     * The name of the bind variable of the catalogue, in the count of the names.
     */
    public const string BIND_CATALOGUE = 'mediaFoldersCatalogue' ;

    /**
     * The name of the bind variable of a closed folder.
     */
    public const string BIND_CLOSED_IN = 'mediaFoldersClosedIn' ;

    /**
     * The name of the bind variable of the folder left out of the count of the names : the one renamed or moved.
     */
    public const string BIND_EXCEPT = 'mediaFoldersExcept' ;

    /**
     * The name of the bind variable of the folder moved, in the search of what it holds.
     */
    public const string BIND_FOLDER = 'mediaFoldersFolder' ;

    /**
     * The name of the bind variable of the name, in lowercase.
     */
    public const string BIND_NAME = 'mediaFoldersName' ;

    /**
     * The name of the bind variable of the parent : the folder whose content is counted.
     */
    public const string BIND_PARENT = 'mediaFoldersParent' ;

    /**
     * The fields of a closed folder, or of a folder one holds, read by {@see closed()} : its path named.
     */
    public const array CLOSED_FIELDS =
    [
        ...self::FIELDS ,
        MediaProp::ANCESTORS => [ Field::FILTER => Filter::JOINS , Field::ELSE => true ] ,
    ] ;

    /**
     * The fields of a folder read by {@see find()}.
     */
    public const array FIELDS =
    [
        Schema::_KEY         => Filter::DEFAULT ,
        Schema::NAME         => Filter::DEFAULT ,
        Schema::IS_PART_OF   => Filter::DEFAULT ,
        MediaProp::ANCESTORS => Filter::DEFAULT ,
        MediaProp::CATALOGUE => Filter::DEFAULT ,
        MediaProp::CLOSED    => Filter::BOOL ,
        MediaProp::CLOSED_IN => Filter::DEFAULT ,
    ] ;

    /**
     * The fields read of what a folder moved holds.
     */
    public const array PATH_FIELDS =
    [
        Schema::_KEY         => Filter::DEFAULT ,
        MediaProp::ANCESTORS => Filter::DEFAULT ,
        MediaProp::CLOSED_IN => Filter::DEFAULT ,
    ] ;

    /**
     * The path of what lies in a folder : the path of the folder, then the folder.
     *
     * The folder carries its own path : one reading. A folder written before the paths were kept has none ; its
     * parents are then read up to the root, one after the other.
     *
     * ```php
     * $folders->ancestorsOf( null  ) ; // [] — the root of the catalogue
     * $folders->ancestorsOf( '200' ) ; // [ '100' , '200' ] — « Photos » (200) lies in « Works » (100)
     * ```
     *
     * @param string|null $folder The key of the folder ; null for the root of the catalogue.
     *
     * @return list<string> The keys, from the root to the folder ; `[ $folder ]` when no folder has this key.
     */
    public function ancestorsOf( ?string $folder ) :array
    {
        if ( $folder === null || $folder === '' )
        {
            return [] ;
        }

        return $this->placeIn( $folder )[ MediaProp::ANCESTORS ] ?? [ $folder ] ;
    }

    /**
     * Refuses to go on without a transaction : a folder is not closed, nor opened, in several times.
     *
     * @return void
     *
     * @throws LogicException When the tree has no transaction ({@see __construct()}).
     */
    public function assertAtomic() :void
    {
        if ( $this->atomic === null )
        {
            throw new LogicException( 'The tree of the folders needs a transaction to close a folder or to open it.' ) ;
        }
    }

    /**
     * Runs a work in one transaction, all or none ; as it is when the tree has none ({@see __construct()}).
     *
     * What the work reads does not change until it ends : a rule checked there still holds when the work writes. It never calls
     * this method again : the second transaction would wait for the first, without end.
     *
     * @param Closure():mixed $work     The work.
     * @param bool            $required Whether the work is refused without a transaction.
     *
     * @return mixed What the work returns.
     *
     * @throws LogicException When a transaction is required and the tree has none.
     */
    public function atomic( Closure $work , bool $required = false ) :mixed
    {
        if ( $required )
        {
            $this->assertAtomic() ;
        }

        return $this->atomic === null ? $work() : ( $this->atomic )( $work ) ;
    }

    /**
     * Whether a key names a folder of a catalogue. Null names the root of the catalogue, which always is.
     *
     * @param string|null $key       The key of the folder, or null.
     * @param string      $catalogue The key of the catalogue.
     *
     * @return bool
     */
    public function belongsTo( ?string $key , string $catalogue ) :bool
    {
        if ( $key === null )
        {
            return true ;
        }

        return self::textOf( $this->find( $key ) , MediaProp::CATALOGUE ) === $catalogue ;
    }

    /**
     * Writes the path of everything a folder holds, at any depth — folders and media, the trash included — once the
     * folder has moved : the part of their path up to the folder becomes its new path.
     *
     * « Photos » (200) moves from « Works » (100) to the root : a media of « Photos » goes from `[ '100' , '200' ]`
     * to `[ '200' ]`. One reading and one writing by collection ; the writing is all or none, and changes no
     * `modified` : nothing of the content was edited.
     *
     * What lay in the same closed folder as the folder moved (`$from`) lies in the one it goes to (`$to`) ; what lies in
     * a closed folder under it keeps it.
     *
     * @param string       $folder    The key of the folder moved.
     * @param list<string> $ancestors Its new path, from the root to its new parent.
     * @param string|null  $from      The key of the closed folder it lay in ; null for none.
     * @param string|null  $to        The key of the closed folder it lies in now ; null for none.
     *
     * @return int The number of folders and media whose path is written.
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media.
     */
    public function carry( string $folder , array $ancestors , ?string $from = null , ?string $to = null ) :int
    {
        $medias = $this->medias ?? throw new LogicException( 'The tree of the folders needs the model of the media to carry the path of what a folder holds.' ) ;

        return $this->carryIn( $this->model , $folder , $ancestors , $from , $to ) + $this->carryIn( $medias , $folder , $ancestors , $from , $to ) ;
    }

    /**
     * Returns the key of the folder of a parent that has a name, in a catalogue — case and edge spaces ignored, as
     * {@see nameTaken()} compares them.
     *
     * A name is taken once in a parent : a folder is known by the names that lead to it, whatever its key.
     *
     * ```php
     * $works  = $folders->childOf( 'products' , null   , 'Works'  ) ; // '100'
     * $photos = $folders->childOf( 'products' , $works , 'Photos' ) ; // '200', or null when it is to be made
     * ```
     *
     * @param string      $catalogue The key of the catalogue.
     * @param string|null $parent    The key of the parent ; null for the root of the catalogue.
     * @param string      $name      The name.
     *
     * @return string|null Null when the parent holds no such folder.
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    public function childOf( string $catalogue , ?string $parent , string $name ) :?string
    {
        $binds = [] ;

        $folders = $this->model->list
        ([
            Arango::CONDITIONS   => self::namedConditions( $catalogue , $parent , $name , $binds ) ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => 1 ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
        ]) ;

        $folder = $folders[ 0 ] ?? null ;

        return is_object( $folder ) ? self::textOf( $folder , Schema::_KEY ) : null ;
    }

    /**
     * Returns the folders that lie in a closed folder, the closed ones among them, each with its path named
     * ({@see self::CLOSED_FIELDS}).
     *
     * @return list<object>
     */
    public function closed() :array
    {
        $folders = self::objects
        (
            $this->model->list
            ([
                Arango::CONDITIONS   => [ greaterThan( key( MediaProp::CLOSED_IN , AQL::DOC ) , AQL::NULL ) ] ,
                Arango::QUERY_FIELDS => self::CLOSED_FIELDS ,
            ])
        ) ;

        return array_values( array_filter( $folders , static fn( object $folder ) :bool => self::textOf( $folder , MediaProp::CLOSED_IN ) !== null ) ) ;
    }

    /**
     * Returns the key of the closed folder a folder lies in : the folder itself when it is closed, else the nearest one
     * above it.
     *
     * @param string|null $folder The key of the folder ; null for the root of the catalogue.
     *
     * @return string|null Null when there is none, or no folder has this key.
     */
    public function closedInOf( ?string $folder ) :?string
    {
        $closedIn = $folder === null ? null : self::textOf( $this->find( $folder ) , MediaProp::CLOSED_IN ) ;

        return $closedIn === '' ? null : $closedIn ;
    }

    /**
     * Returns the media and the folders closing a folder would close : what it holds, at any depth, but what already lies
     * in a closed folder under it.
     *
     * @param string              $folder The key of the folder.
     * @param string|null         $from   The key of the closed folder it lies in ; null for none.
     * @param array<string,mixed> $fields The fields of a media to read, besides those of the path.
     *
     * @return array{0: list<object>, 1: list<object>} The media, the trash included, then the folders.
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media.
     */
    public function enclosed( string $folder , ?string $from = null , array $fields = [] ) :array
    {
        $medias = $this->medias ?? throw new LogicException( 'The tree of the folders needs the model of the media to read what a folder holds.' ) ;
        $loose  = static fn( object $document ) :bool => ( $document->{ MediaProp::CLOSED_IN } ?? null ) === $from ;

        return
        [
            array_values( array_filter( $this->held( $medias , $folder , $fields ) , $loose ) ) ,
            array_values( array_filter( $this->held( $this->model , $folder ) , $loose ) ) ,
        ] ;
    }

    /**
     * Returns the folder of a key, with the fields of {@see self::FIELDS}.
     *
     * @param string $key The key of the folder.
     *
     * @return object|null Null when no folder has this key.
     */
    public function find( string $key ) :?object
    {
        if ( $key === '' )
        {
            return null ;
        }

        $folder = $this->model->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::FIELDS ,
            Arango::VALUE        => $key ,
        ]) ;

        return is_object( $folder ) ? $folder : null ;
    }

    /**
     * Whether a folder holds nothing : no folder, and no media out of the trash. A media of the trash keeps its folder ;
     * restored once its folder is gone, it goes back to the root of its catalogue.
     *
     * @param string $key The key of the folder.
     *
     * @return bool
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media.
     */
    public function isEmpty( string $key ) :bool
    {
        $binds = [] ;

        $folders = $this->model->count
        ([
            Arango::CONDITIONS => [ mediaFolderCondition( $key , $binds , self::BIND_PARENT ) ] ,
            Arango::BINDS      => $binds ,
        ]) ;

        if ( $folders > 0 )
        {
            return false ;
        }

        $medias = $this->medias ?? throw new LogicException( 'The tree of the folders needs the model of the media to tell whether a folder is empty.' ) ;
        $binds  = [] ;

        return $medias->count
        ([
            Arango::CONDITIONS => [ mediaFolderCondition( $key , $binds , self::BIND_PARENT ) , mediaTrashCondition() ] ,
            Arango::BINDS      => $binds ,
        ]) === 0 ;
    }

    /**
     * Whether the trash holds media of a closed folder : those thrown away from it, or from a folder under it.
     *
     * @param string $key The key of the closed folder.
     *
     * @return bool
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media.
     */
    public function isTrashing( string $key ) :bool
    {
        $medias = $this->medias ?? throw new LogicException( 'The tree of the folders needs the model of the media to read the trash of a folder.' ) ;
        $binds  = [] ;

        return $medias->count
        ([
            Arango::CONDITIONS => [ equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , aqlBind( $key , $binds , self::BIND_CLOSED_IN ) ) , mediaTrashCondition( true ) ] ,
            Arango::BINDS      => $binds ,
        ]) > 0 ;
    }

    /**
     * Whether a folder lies under another, or is that one : the other is in its path ({@see ancestorsOf()}).
     *
     * @param string $folder   The key of the folder.
     * @param string $ancestor The key of the folder it may lie under.
     *
     * @return bool True as soon as the ancestor is met ; false at the root, or on a loop already in the data.
     */
    public function isWithin( string $folder , string $ancestor ) :bool
    {
        return in_array( $ancestor , $this->ancestorsOf( $folder ) , true ) ;
    }

    /**
     * Writes a new folder, with its path and the closed folder it lies in ({@see settle()}). Nothing is checked : the caller
     * knows that the parent is of the catalogue ({@see belongsTo()}), and that the name is free ({@see nameTaken()}) — which
     * holds only in the transaction that makes the folder ({@see atomic()}).
     *
     * ```php
     * $folders->make( [ 'name' => 'Photos' , 'catalogue' => 'products' ] , $works , $account ) ;
     * ```
     *
     * @param array<string,mixed> $fields  Its name, its catalogue, its description.
     * @param string|null         $parent  The key of its parent ; null for the root of the catalogue.
     * @param string|null         $author  The key of the user who makes it ; null for none.
     * @param string|null         $service The key of the service that makes it ; null for none.
     *
     * @return mixed The folder.
     */
    public function make( array $fields , ?string $parent = null , ?string $author = null , ?string $service = null ) :mixed
    {
        $ancestors = $this->ancestorsOf( $parent ) ;
        $closedIn  = $this->closedInOf( $parent ) ;

        $folder = $this->model->insert
        ([
            Arango::DOC =>
            [
                ...$fields ,
                Schema::IS_PART_OF   => $parent ,
                MediaProp::ANCESTORS => $ancestors ,
                ...( $closedIn === null ? [] : [ MediaProp::CLOSED_IN => $closedIn ] ) ,
                Schema::AUTHOR       => $author ,
                MediaProp::SERVICE   => $service ,
            ] ,
        ]) ;

        $key = is_object( $folder ) ? self::textOf( $folder , Schema::_KEY ) : null ;

        if ( $key !== null )
        {
            $this->settle( MediaShareObject::FOLDER , $key , $parent , $ancestors , $closedIn ) ;
        }

        return $folder ;
    }

    /**
     * Whether a name is already taken among the folders of a parent, in a catalogue — case and edge spaces ignored.
     *
     * @param string      $catalogue The key of the catalogue.
     * @param string|null $parent    The key of the parent ; null for the root of the catalogue.
     * @param string      $name      The name.
     * @param string|null $except    The key of a folder left out : the one renamed or moved.
     *
     * @return bool
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    public function nameTaken( string $catalogue , ?string $parent , string $name , ?string $except = null ) :bool
    {
        $binds      = [] ;
        $conditions = self::namedConditions( $catalogue , $parent , $name , $binds ) ;

        if ( $except !== null )
        {
            $conditions[] = notEqual( key( Schema::_KEY , AQL::DOC ) , aqlBind( $except , $binds , self::BIND_EXCEPT ) ) ;
        }

        return $this->model->count( [ Arango::CONDITIONS => $conditions , Arango::BINDS => $binds ] ) > 0 ;
    }

    /**
     * Returns the media and the folders that are not marked with the place they lie in : their path is not the one of their
     * folder, or their mark `closedIn` is not the nearest closed folder of it. One read by who may not, or hidden for nothing.
     *
     * A media of the trash whose folder is gone keeps its path : restored, it goes back to the root of its catalogue.
     *
     * @return list<object> Each with its key, its path and its mark.
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media.
     */
    public function misplaced() :array
    {
        $medias  = $this->medias ?? throw new LogicException( 'The tree of the folders needs the model of the media to check their places.' ) ;
        $folders = [] ;

        foreach ( self::objects( $this->model->list( [ Arango::QUERY_FIELDS => [ ...self::PATH_FIELDS , Schema::IS_PART_OF => Filter::DEFAULT , MediaProp::CLOSED => Filter::BOOL ] ] ) ) as $folder )
        {
            $folders[ self::textOf( $folder , Schema::_KEY ) ?? '' ] = $folder ;
        }

        $misplaced = [] ;

        foreach ( $folders as $key => $folder )
        {
            if ( self::isMisplaced( $folders , get_object_vars( $folder ) , (string) $key ) )
            {
                $misplaced[] = $folder ;
            }
        }

        // The media are read by place, one line for all those of a folder : only those of a wrong place are read one by one.

        $places = $medias->list
        ([
            Arango::COLLECT =>
            [
                AQL::ASSIGN =>
                [
                    Schema::IS_PART_OF   => key( Schema::IS_PART_OF   , AQL::DOC ) ,
                    MediaProp::ANCESTORS => key( MediaProp::ANCESTORS , AQL::DOC ) ,
                    MediaProp::CLOSED_IN => key( MediaProp::CLOSED_IN , AQL::DOC ) ,
                    MediaProp::TRASHED   => mediaTrashCondition( true ) ,
                ] ,
            ] ,
        ]) ;

        foreach ( $places as $place )
        {
            $place = is_object( $place ) || is_array( $place ) ? toAssociativeArray( $place ) : [] ;

            if ( !self::isMisplaced( $folders , $place ) )
            {
                continue ;
            }

            $binds = [] ;

            $found = $medias->list
            ([
                Arango::CONDITIONS =>
                [
                    equal( key( Schema::IS_PART_OF   , AQL::DOC ) , aqlBind( $place[ Schema::IS_PART_OF   ] ?? null , $binds , self::BIND_PARENT    ) ) ,
                    equal( key( MediaProp::ANCESTORS , AQL::DOC ) , aqlBind( $place[ MediaProp::ANCESTORS ] ?? null , $binds , self::BIND_ANCESTORS ) ) ,
                    equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , aqlBind( $place[ MediaProp::CLOSED_IN ] ?? null , $binds , self::BIND_CLOSED_IN ) ) ,
                    mediaTrashCondition( ( $place[ MediaProp::TRASHED ] ?? null ) === true ) ,
                ] ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => self::PATH_FIELDS ,
            ]) ;

            array_push( $misplaced , ...self::objects( $found ) ) ;
        }

        return $misplaced ;
    }

    /**
     * Settles a media or a folder just written in a folder : when this folder was moved, closed or opened since it was read,
     * the path and the mark `closedIn` of what was written are corrected.
     *
     * The place is read again once the document is written : whatever moves a folder carries what it already holds
     * ({@see carry()}). It is corrected in a transaction, where the folder no longer moves.
     *
     * @param string       $type      The type of what was written, one of {@see MediaShareObject}.
     * @param string       $key       Its key.
     * @param string|null  $folder    The key of its folder ; null for the root of the catalogue.
     * @param list<string> $ancestors The path it was written with.
     * @param string|null  $closedIn  The mark it was written with.
     *
     * @return bool False when the folder is gone : nothing is written, and the caller decides what becomes of the document.
     *
     * @throws LogicException When the tree has no model of the media.
     */
    public function settle( string $type , string $key , ?string $folder , array $ancestors , ?string $closedIn ) :bool
    {
        $place = $this->placeIn( $folder ) ;

        if ( $place === null || $place === [ MediaProp::ANCESTORS => $ancestors , MediaProp::CLOSED_IN => $closedIn ] )
        {
            return $place !== null ;
        }

        $model = $type === MediaShareObject::FOLDER
               ? $this->model
               : ( $this->medias ?? throw new LogicException( 'The tree of the folders needs the model of the media to settle one.' ) ) ;

        return $this->atomic( function() use ( $folder , $key , $model ) :bool
        {
            $place = $this->placeIn( $folder ) ;

            if ( $place !== null )
            {
                $model->updateMany( [ Arango::DOCUMENTS => [ $key => $place ] , Arango::TOUCH => false ] ) ;
            }

            return $place !== null ;
        }) === true ;
    }

    /**
     * Puts in the trash every media of a closed folder that is not there yet, at any depth — but what lies in a closed
     * folder under it. The folders stay. All of them, or none.
     *
     * @param string              $key    The key of the closed folder.
     * @param array<string,mixed> $fields What is written on each media : when, by whom, and the day it is purged.
     *
     * @return int The number of media put in the trash ; 0 for a folder that is no longer closed.
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media, or no transaction.
     */
    public function sweep( string $key , array $fields ) :int
    {
        $medias = $this->medias ?? throw new LogicException( 'The tree of the folders needs the model of the media to empty a folder.' ) ;

        $swept = $this->atomic
        (
            static function() use ( $fields , $key , $medias ) :int
            {
                $binds = [] ;
                $held  = $medias->list
                ([
                    Arango::CONDITIONS   => [ equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , aqlBind( $key , $binds , self::BIND_CLOSED_IN ) ) , mediaTrashCondition() ] ,
                    Arango::BINDS        => $binds ,
                    Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
                ]) ;

                $documents = [] ;

                foreach ( self::objects( $held ) as $media )
                {
                    $documents[ self::textOf( $media , Schema::_KEY ) ?? '' ] = $fields ;
                }

                $medias->updateMany( [ Arango::DOCUMENTS => $documents ] ) ;

                return count( $documents ) ;
            } ,
            true
        ) ;

        return is_int( $swept ) ? $swept : 0 ;
    }

    /**
     * Returns what each closed folder holds, in one reading, by key : its media out of the trash, their bytes, and its
     * media in the trash. A folder that holds none is not named ; what lies in a closed folder under it is counted there.
     *
     * @return array<array{bytes: int, medias: int, trash: int}> By key of folder.
     *
     * @throws LogicException When the tree has no model of the media.
     */
    public function weigh() :array
    {
        $medias = $this->medias ?? throw new LogicException( 'The tree of the folders needs the model of the media to weigh the closed folders.' ) ;
        $closed = key( MediaProp::CLOSED_IN , AQL::DOC ) ;
        $kept   = mediaTrashCondition() ;

        $rows = $medias->list
        ([
            Arango::CONDITIONS => [ greaterThan( $closed , AQL::NULL ) ] ,
            Arango::COLLECT    =>
            [
                AQL::ASSIGN    => [ MediaProp::CLOSED_IN => $closed ] ,
                AQL::AGGREGATE =>
                [
                    MediaClosedField::BYTES  => sum( ternary( $kept , key( Schema::CONTENT_SIZE , AQL::DOC ) , 0 ) ) ,
                    MediaClosedField::MEDIAS => sum( ternary( $kept , 1 , 0 ) ) ,
                    MediaClosedField::TRASH  => sum( ternary( $kept , 0 , 1 ) ) ,
                ] ,
            ] ,
        ]) ;

        $weights = [] ;

        foreach ( $rows as $row )
        {
            $row = is_object( $row ) || is_array( $row ) ? toAssociativeArray( $row ) : [] ;
            $key = $row[ MediaProp::CLOSED_IN ] ?? null ;

            if ( is_string( $key ) )
            {
                $weights[ $key ] =
                [
                    MediaClosedField::BYTES  => self::integer( $row[ MediaClosedField::BYTES  ] ?? null ) ,
                    MediaClosedField::MEDIAS => self::integer( $row[ MediaClosedField::MEDIAS ] ?? null ) ,
                    MediaClosedField::TRASH  => self::integer( $row[ MediaClosedField::TRASH  ] ?? null ) ,
                ] ;
            }
        }

        return $weights ;
    }

    /**
     * Writes the path of what a folder holds, in one collection.
     *
     * @param ListModel&UpdateManyModel $model     The model of the folders or of the media.
     * @param string                    $folder    The key of the folder moved.
     * @param list<string>              $ancestors Its new path.
     * @param string|null               $from      The closed folder it lay in.
     * @param string|null               $to        The closed folder it lies in now.
     *
     * @return int The number of documents written.
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    private function carryIn( ListModel&UpdateManyModel $model , string $folder , array $ancestors , ?string $from , ?string $to ) :int
    {
        $documents = [] ;

        foreach ( $this->held( $model , $folder ) as $document )
        {
            $fields = get_object_vars( $document ) ;
            $key    = $fields[ Schema::_KEY ] ?? null ;
            $path   = self::keysOf( $fields[ MediaProp::ANCESTORS ] ?? null ) ;
            $index  = $path === null ? false : array_search( $folder , $path , true ) ;

            if ( !is_string( $key ) || $path === null || $index === false )
            {
                continue ;
            }

            $documents[ $key ] = [ MediaProp::ANCESTORS => [ ...$ancestors , ...array_slice( $path , $index ) ] ] ;

            if ( $from !== $to && ( $fields[ MediaProp::CLOSED_IN ] ?? null ) === $from )
            {
                $documents[ $key ][ MediaProp::CLOSED_IN ] = $to ;
            }
        }

        if ( $documents === [] )
        {
            return 0 ;
        }

        $model->updateMany( [ Arango::DOCUMENTS => $documents , Arango::TOUCH => false ] ) ;

        return count( $documents ) ;
    }

    /**
     * The path of a folder written before the paths were kept : its parents read up to the root, one after the
     * other. A loop already in the data ends the climb where it closes.
     *
     * @param string $folder The key of the folder.
     *
     * @return list<string> The keys, from the root to the folder.
     */
    private function climb( string $folder ) :array
    {
        $path    = [] ;
        $current = $folder ;

        while ( $current !== null && !isset( $path[ $current ] ) )
        {
            $path[ $current ] = true ;

            $parent  = self::textOf( $this->find( $current ) , Schema::IS_PART_OF ) ;
            $current = $parent !== '' ? $parent : null ;
        }

        return array_reverse( array_map( strval( ... ) , array_keys( $path ) ) ) ;
    }

    /**
     * Returns what a folder holds in one collection, at any depth, the trash included.
     *
     * @param ListModel           $model  The model of the folders or of the media.
     * @param string              $folder The key of the folder.
     * @param array<string,mixed> $fields The fields to read, besides {@see self::PATH_FIELDS}.
     *
     * @return list<object>
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    private function held( ListModel $model , string $folder , array $fields = [] ) :array
    {
        $binds = [] ;

        return self::objects
        (
            $model->list
            ([
                Arango::CONDITIONS   => [ in( aqlBind( $folder , $binds , self::BIND_FOLDER ) , key( MediaProp::ANCESTORS , AQL::DOC ) ) ] ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => [ ...self::PATH_FIELDS , ...$fields ] ,
            ])
        ) ;
    }

    /**
     * Reads a number a query returns.
     *
     * @param mixed $value The value.
     *
     * @return int 0 when it is not a number.
     */
    private static function integer( mixed $value ) :int
    {
        return is_numeric( $value ) ? (int) $value : 0 ;
    }

    /**
     * Whether a place is not the right one : its path is not the one of its folder, or its mark `closedIn` is not the nearest
     * closed folder of it. A media of the trash whose folder is gone keeps the path it had.
     *
     * @param array<object> $folders The folders, by key.
     * @param array<mixed>  $place   The folder, the path, the mark, and whether what lies there is in the trash.
     * @param string|null   $folder  The key of the folder whose place it is ; null for a media.
     *
     * @return bool
     */
    private static function isMisplaced( array $folders , array $place , ?string $folder = null ) :bool
    {
        $parent = $place[ Schema::IS_PART_OF ] ?? null ;
        $path   = self::keysOf( $place[ MediaProp::ANCESTORS ] ?? null ) ?? [] ;
        $right  = self::pathIn( $folders , is_string( $parent ) ? $parent : '' ) ;
        $gone   = $right === null && ( $place[ MediaProp::TRASHED ] ?? null ) === true ;

        if ( $right !== $path && !$gone )
        {
            return true ;
        }

        $within  = $folder === null ? $path : [ ...$path , $folder ] ;
        $nearest = array_find( array_reverse( $within ) , static fn( string $key ) :bool => ( $folders[ $key ]->{ MediaProp::CLOSED } ?? null ) === true ) ;

        return $nearest !== ( $place[ MediaProp::CLOSED_IN ] ?? null ) ;
    }

    /**
     * Returns a list of keys, or null when the value is not one.
     *
     * @param mixed $value The value.
     *
     * @return list<string>|null
     */
    private static function keysOf( mixed $value ) :?array
    {
        if ( !is_array( $value ) || !array_is_list( $value ) )
        {
            return null ;
        }

        foreach ( $value as $key )
        {
            if ( !is_string( $key ) )
            {
                return null ;
            }
        }

        return $value ;
    }

    /**
     * Returns the conditions of the folder of a parent that has a name, in a catalogue : case and edge spaces ignored.
     *
     * @param string       $catalogue The key of the catalogue.
     * @param string|null  $parent    The key of the parent ; null for the root of the catalogue.
     * @param string       $name      The name.
     * @param array<mixed> $binds     The bind variables of the query, by reference.
     *
     * @return list<string>
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    private static function namedConditions( string $catalogue , ?string $parent , string $name , array &$binds ) :array
    {
        return
        [
            equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $catalogue , $binds , self::BIND_CATALOGUE ) ) ,
            mediaFolderCondition( $parent , $binds , self::BIND_PARENT ) ,
            equal( lower( key( Schema::NAME , AQL::DOC ) ) , aqlBind( mb_strtolower( trim( $name ) ) , $binds , self::BIND_NAME ) ) ,
        ] ;
    }

    /**
     * Keeps the objects of a list.
     *
     * @param array<mixed> $list What a model returns.
     *
     * @return list<object>
     */
    private static function objects( array $list ) :array
    {
        return array_values( array_filter( $list , is_object( ... ) ) ) ;
    }

    /**
     * Returns the path of what lies in a folder, from the parents of the folders already read.
     *
     * @param array<object> $folders The folders, by key.
     * @param string        $folder  The key of the folder ; empty for the root of the catalogue.
     *
     * @return list<string>|null Null when a folder of the path is gone, or lies under itself.
     */
    private static function pathIn( array $folders , string $folder ) :?array
    {
        $path = [] ;

        while ( $folder !== '' )
        {
            if ( !isset( $folders[ $folder ] ) || in_array( $folder , $path , true ) )
            {
                return null ;
            }

            $path[] = $folder ;
            $folder = self::textOf( $folders[ $folder ] , Schema::IS_PART_OF ) ?? '' ;
        }

        return array_reverse( $path ) ;
    }

    /**
     * Returns the place of what lies in a folder : its path, and the closed folder it lies in.
     *
     * @param string|null $folder The key of the folder ; null for the root of the catalogue.
     *
     * @return array{ancestors: list<string>, closedIn: string|null}|null Null when no folder has this key.
     */
    private function placeIn( ?string $folder ) :?array
    {
        if ( $folder === null || $folder === '' )
        {
            return [ MediaProp::ANCESTORS => [] , MediaProp::CLOSED_IN => null ] ;
        }

        $found = $this->find( $folder ) ;

        if ( $found === null )
        {
            return null ;
        }

        $path = self::keysOf( $found->{ MediaProp::ANCESTORS } ?? null ) ;

        return
        [
            MediaProp::ANCESTORS => $path === null ? $this->climb( $folder ) : [ ...$path , $folder ] ,
            MediaProp::CLOSED_IN => self::textOf( $found , MediaProp::CLOSED_IN ) ?: null ,
        ] ;
    }

    /**
     * Returns a text property of an object, or null.
     *
     * @param object|null $object   The object.
     * @param string      $property The name of the property.
     *
     * @return string|null Null when the object is null, or the property is absent or not a text.
     */
    private static function textOf( ?object $object , string $property ) :?string
    {
        $value = $object === null ? null : ( get_object_vars( $object )[ $property ] ?? null ) ;

        return is_string( $value ) ? $value : null ;
    }
}
