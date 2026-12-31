<?php

namespace oihana\medias ;

/**
 * What an import could not do for a media, and why ({@see MediaImport}).
 *
 * @author  Marc Alcaraz
 * @package oihana\medias
 */
final readonly class MediaImportIssue
{
    /**
     * Creates an issue.
     *
     * @param string $name    The name of the media, for a person to know it.
     * @param string $message What happened, in a sentence.
     * @param string $reason  The reason, one of {@see \oihana\medias\enums\MediaRejection}, or
     *                       {@see \oihana\medias\enums\MediaRefusal::FOREIGN_FOLDER} ; empty when there is none.
     */
    public function __construct
    (
        public string $name ,
        public string $message ,
        public string $reason = ''
    )
    {
    }
}
