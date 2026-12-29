<?php

namespace oihana\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the caller may do with a storage : the keys of its `can` map, as the routes of the storages serve it.
 *
 * ```json
 * "can" : { "history" : true , "update" : true , "rules" : false }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias\enums
 */
class MediaStorageCan
{
    use ConstantsTrait ;

    /**
     * Whether the caller may read the measures of the storage, day after day : the route `…/history`.
     */
    public const string HISTORY = 'history' ;

    /**
     * Whether the caller may change the room of the storage : the capability {@see MediaCapability::RULES_UPDATE}, on
     * a storage that is not protected.
     */
    public const string RULES = 'rules' ;

    /**
     * Whether the caller may change the storage : the route `PATCH` of the storages.
     */
    public const string UPDATE = 'update' ;
}
