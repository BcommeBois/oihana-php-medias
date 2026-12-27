<?php

namespace tests\oihana\medias ;

use oihana\medias\interfaces\MediaMailer ;

use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Address ;
use Symfony\Component\Mime\Email ;

use Twig\Environment ;

/**
 * The mailer an application gives to the media library : a template of Twig, sent by the mailer of Symfony.
 *
 * @package tests\oihana\medias
 * @author  Marc Alcaraz
 */
final readonly class TwigMailer implements MediaMailer
{
    public function __construct( private MailerInterface $mailer , private Environment $twig )
    {
    }

    /**
     * @param array<string, mixed> $variables
     */
    public function sendTemplate( string $to , string $subject , string $template , array $variables = [] , ?string $toName = null ) :void
    {
        $this->mailer->send
        (
            new Email()
                ->from    ( new Address( 'noreply@example.org' ) )
                ->to      ( new Address( $to , $toName ?? '' ) )
                ->subject ( $subject )
                ->html    ( $this->twig->render( $template . '.html' , $variables ) )
        ) ;
    }
}
