<?php

namespace oihana\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of the `result` of a line of the journal of the media library ({@see \oihana\medias\MediaHistory}).
 *
 * ```json
 * "result" : { "case" : "alert" , "freeBytes" : 19327352832 , "totalBytes" : 268435456000 , "limitBytes" : 26843545600 }
 * ```
 *
 * The measure of a catalogue tells its media too, under the names of the resource of the catalogue :
 *
 * ```json
 * "result" : { "usedBytes" : 6442450944 , "mediaCount" : 1180 , "trashCount" : 12 , "trashBytes" : 52428800 , "addedCount" : 7 }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\enums
 */
class MediaRoomField
{
    use ConstantsTrait ;

    /**
     * The media that entered a catalogue since its measure before, the trash included ; missing from its first measure. A
     * media moved from another catalogue did not enter the library : it is not counted.
     */
    public const string ADDED_COUNT = 'addedCount' ;

    /**
     * The case of an email : a value of {@see MediaRoomCase}.
     */
    public const string CASE = 'case' ;

    /**
     * The first day of a period the measures are read by ({@see MediaHistoryPeriod}), as `2030-03-01` : added by the reading,
     * no line of the journal holds it.
     */
    public const string DATE = 'date' ;

    /**
     * The bytes free on the disk of a storage.
     */
    public const string FREE_BYTES = 'freeBytes' ;

    /**
     * The threshold the room is read against : the `alertFreeBytes` or the `minFreeBytes` of a storage, the
     * `maxTotalBytes` of a catalogue.
     */
    public const string LIMIT_BYTES = 'limitBytes' ;

    /**
     * The media of a catalogue, out of the trash.
     */
    public const string MEDIA_COUNT = 'mediaCount' ;

    /**
     * When the alert began : the Unix time of the first email of an alert that lasts, kept by each email that follows.
     */
    public const string SINCE = 'since' ;

    /**
     * The bytes of the disk of a storage.
     */
    public const string TOTAL_BYTES = 'totalBytes' ;

    /**
     * The bytes the files in the trash of a catalogue take : a part of its `usedBytes`.
     */
    public const string TRASH_BYTES = 'trashBytes' ;

    /**
     * The media in the trash of a catalogue.
     */
    public const string TRASH_COUNT = 'trashCount' ;

    /**
     * The bytes the files take : those of a storage, or those of a catalogue, its trash included.
     */
    public const string USED_BYTES = 'usedBytes' ;
}
