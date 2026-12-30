<?php

namespace oihana\medias\interfaces ;

use oihana\medias\MediaResource ;

use Psr\Http\Message\ServerRequestInterface as Request ;

use Throwable ;

/**
 * Tells which resources of a type a caller may not know, not even that they exist : a page still being written, a file kept
 * from most people.
 *
 * A media tells where it is used to whoever reads it, and a link names its resource by its key. For most types that key says
 * nothing ; when it does, or when the resource is a secret in itself, the type names its guard ({@see MediaResource::GUARD}).
 * The link then stays, so that the media is still told to be used, and no longer says by which resource.
 *
 * ```php
 * final readonly class DraftGuard implements MediaResourceGuard
 * {
 *     public function hidden( ?Request $request , MediaResource $resource , array $ids ) :array
 *     {
 *         return $this->writes( $request ) ? [] : array_values( array_diff( $ids , $this->published( $ids ) ) ) ;
 *     }
 * }
 * ```
 *
 * @package oihana\medias\interfaces
 * @author  Marc Alcaraz
 */
interface MediaResourceGuard
{
    /**
     * Returns the resources the caller may not know, among those given. It is asked once for all the resources of a type.
     *
     * @param Request|null  $request  The request ; null outside of one : nobody is known to ask.
     * @param MediaResource $resource The type of the resources.
     * @param list<string>  $ids      Their keys, each once. One may be gone.
     *
     * @return list<string> The keys to keep from the caller ; empty when he may know them all.
     *
     * @throws Throwable When it cannot tell : nothing is answered then, rather than too much.
     */
    public function hidden( ?Request $request , MediaResource $resource , array $ids ) :array ;
}
