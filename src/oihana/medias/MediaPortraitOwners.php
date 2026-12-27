<?php

namespace oihana\medias ;

/**
 * Whose photo a record shows, when this record is not the person who has it ({@see MediaPortraits}) : the record of a
 * colleague, for instance, is shown with the photo of the account he signs in with.
 *
 * The library knows neither these records nor what links them to a person : the application tells it.
 *
 * ```php
 * $portraits->show( $colleagues , $owners ) ; // each colleague gets the photo of his account
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\medias
 */
interface MediaPortraitOwners
{
    /**
     * Returns the person each of several records shows, read at once.
     *
     * @param list<string> $records The keys of the records.
     *
     * @return array<array-key, string> The keys of the persons, by the key of the record ; a record without a person is left out.
     */
    public function persons( array $records ) :array ;
}
