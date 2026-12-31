<?php

namespace oihana\medias ;

use LogicException ;

use oihana\enums\Char ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaRefusal ;
use oihana\medias\enums\MediaShareObject ;
use oihana\medias\exceptions\MediaRejectedException ;

use org\schema\constants\Schema ;

/**
 * The folders of an archive, found again in the catalogue its media enter, or made there ({@see MediaImporter}).
 *
 * A folder is known by the names that lead to it : the one that has the same name at the same place is used, whatever its
 * key, and stays as it is. A closed folder is never entered, nor one it holds.
 *
 * ```php
 * $folders = new MediaImportFolders( $tree , 'posters' , apply : true ) ;
 *
 * $folders->place( [ 'Shows' , 'Summer' ] ) ; // '102' : found, or made with « Shows » when it was missing too
 * $folders->made ;                            // 2
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias
 */
final class MediaImportFolders
{
    /**
     * Creates the folders of an import.
     *
     * @param MediaFolders $tree      The tree of the folders.
     * @param string       $catalogue The key of the catalogue the media enter.
     * @param bool         $apply     Whether a missing folder is made ; false only counts it.
     */
    public function __construct
    (
        private readonly MediaFolders $tree ,
        private readonly string       $catalogue ,
        private readonly bool         $apply = false
    )
    {
    }

    /**
     * How many folders are made — or would be.
     */
    public private(set) int $made = 0 ;

    /**
     * The key of each folder already placed, null when it is still to be made, false when it is closed.
     *
     * @var array<string, string|false|null>
     */
    private array $places = [] ;

    /**
     * Finds a folder, or makes it, with those that lead to it.
     *
     * @param list<string> $path        The names that lead to it, from the root ; none for the root.
     * @param string|null  $description Its description, when it is made.
     * @param string|null  $color       Its color, when it is made.
     *
     * @return string|false|null Its key ; null for the root, and for a folder that is only counted ; false when it lies in a
     *                           closed folder, or is one.
     *
     * @throws MediaRejectedException When the folder that holds it was removed since the import found it.
     */
    public function place( array $path , ?string $description = null , ?string $color = null ) :string|false|null
    {
        if ( $path === [] )
        {
            return null ;
        }

        $id = mb_strtolower( implode( PHP_EOL , $path ) ) ;

        if ( !array_key_exists( $id , $this->places ) )
        {
            $this->places[ $id ] = $this->find( $path , $description , $color ) ;
        }

        return $this->places[ $id ] ;
    }

    /**
     * Returns the folders that lead to what lies in a folder, from the root.
     *
     * @param string|null $folder The key of the folder ; null for the root.
     *
     * @return list<string>
     */
    public function ancestorsOf( ?string $folder ) :array
    {
        return $this->tree->ancestorsOf( $folder ) ;
    }

    /**
     * Gives a media just written the place of its folder, when it was moved or closed meanwhile
     * ({@see MediaFolders::settle()}).
     *
     * @param string       $media     The key of the media.
     * @param string       $folder    The key of its folder.
     * @param list<string> $ancestors The path the media was written with.
     *
     * @return bool False when the folder is gone.
     */
    public function settle( string $media , string $folder , array $ancestors ) :bool
    {
        return $this->tree->settle( MediaShareObject::MEDIA , $media , $folder , $ancestors , null ) ;
    }

    /**
     * Finds a folder in its parent, or makes it.
     *
     * @param non-empty-list<string> $path
     *
     * @throws LogicException         When the folder made cannot be read.
     * @throws MediaRejectedException When its parent was removed since the import found it.
     */
    private function find( array $path , ?string $description , ?string $color ) :string|false|null
    {
        $above  = array_slice( $path , 0 , -1 ) ;
        $name   = $path[ count( $path ) - 1 ] ;
        $parent = $this->place( $above ) ;

        if ( $parent === false )
        {
            return false ;
        }

        // Looked for and made together : two imports never make it twice.

        $work = function() use ( $above , $color , $description , $name , $parent ) :string|false|null
        {
            $key = $above !== [] && $parent === null ? null : $this->tree->childOf( $this->catalogue , $parent , $name ) ;

            if ( $key !== null )
            {
                return $this->tree->closedInOf( $key ) === null ? $key : false ;
            }

            if ( $parent !== null && !$this->tree->belongsTo( $parent , $this->catalogue ) )
            {
                throw new MediaRejectedException( MediaRefusal::FOREIGN_FOLDER , $this->catalogue , 'Its folder was removed meanwhile.' ) ;
            }

            $this->made++ ;

            return $this->apply ? $this->make( $name , $parent , $description , $color ) : null ;
        } ;

        $place = $this->apply ? $this->tree->atomic( $work ) : $work() ;

        return is_string( $place ) || $place === false ? $place : null ;
    }

    /**
     * Makes a folder in its parent.
     *
     * @param string      $name        Its name.
     * @param string|null $parent      The key of its parent ; null for the root.
     * @param string|null $description Its description.
     * @param string|null $color       Its color.
     *
     * @return string Its key.
     *
     * @throws LogicException When the folder made cannot be read.
     */
    private function make( string $name , ?string $parent , ?string $description , ?string $color ) :string
    {
        $folder = $this->tree->make
        (
            [
                Schema::NAME         => $name ,
                MediaProp::CATALOGUE => $this->catalogue ,
                ...( $description === null || $description === Char::EMPTY ? [] : [ Schema::DESCRIPTION => $description ] ) ,
                ...( $color === null ? [] : [ MediaProp::COLOR => $color ] ) ,
            ] ,
            $parent
        ) ;

        $key = is_object( $folder ) ? ( $folder->{ Schema::_KEY } ?? null ) : null ;

        return is_string( $key ) ? $key : throw new LogicException( sprintf( 'The folder "%s" could not be made.' , $name ) ) ;
    }
}
