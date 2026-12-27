<?php

namespace tests\oihana\medias\helpers ;

use oihana\medias\enums\MediaCompanionRole ;
use oihana\medias\MediaCompanion ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\medias\helpers\mediaCompanionsExpression ;

/**
 * Tests of {@see mediaCompanionsExpression()}.
 *
 * @package tests\oihana\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\medias\helpers\mediaCompanionsExpression' )]
final class MediaCompanionsExpressionTest extends TestCase
{
    /**
     * The names of the bind variables.
     */
    private const string COMPANION = 'companion' ;
    private const string LANGUAGE  = 'language'  ;
    private const string ROLE      = 'role'      ;

    /**
     * Returns the expression, and the bind variables it fills.
     *
     * @return array{ string , array<mixed> }
     */
    private static function written( string $role , ?string $language , ?MediaCompanion $companion ) :array
    {
        $binds   = [] ;
        $written = mediaCompanionsExpression( $role , $language , $companion , $binds , self::ROLE , self::LANGUAGE , self::COMPANION ) ;

        return [ $written , $binds ] ;
    }

    public function testTheFileOfARoleIsReplaced() :void
    {
        $companion            = new MediaCompanion( MediaCompanionRole::THUMBNAIL , 'aa' ) ;
        [ $written , $binds ] = self::written( MediaCompanionRole::THUMBNAIL , null , $companion ) ;

        $this->assertSame( 'PUSH(doc.companions[* FILTER CURRENT.role != @role],@companion)' , $written ) ;
        $this->assertSame( [ self::ROLE => MediaCompanionRole::THUMBNAIL , self::COMPANION => $companion->toArray() ] , $binds ) ;
    }

    public function testTheFileOfARoleInALanguageIsReplaced() :void
    {
        $companion            = new MediaCompanion( MediaCompanionRole::SUBTITLE , 'aa' , inLanguage : 'fr' , name : 'Français' ) ;
        [ $written , $binds ] = self::written( MediaCompanionRole::SUBTITLE , 'fr' , $companion ) ;

        $this->assertSame( 'PUSH(doc.companions[* FILTER CURRENT.role != @role || CURRENT.inLanguage != @language],@companion)' , $written ) ;
        $this->assertSame( [ self::ROLE => MediaCompanionRole::SUBTITLE , self::LANGUAGE => 'fr' , self::COMPANION => $companion->toArray() ] , $binds ) ;
        $this->assertSame( 'fr' , $companion->toArray()[ Schema::IN_LANGUAGE ] ?? null ) ;
    }

    public function testAFileIsTakenAway() :void
    {
        $this->assertSame( [ 'doc.companions[* FILTER CURRENT.role != @role]' , [ self::ROLE => MediaCompanionRole::THUMBNAIL ] ] , self::written( MediaCompanionRole::THUMBNAIL , null , null ) ) ;

        $this->assertSame
        (
            [ 'doc.companions[* FILTER CURRENT.role != @role || CURRENT.inLanguage != @language]' , [ self::ROLE => MediaCompanionRole::SUBTITLE , self::LANGUAGE => 'fr' ] ] ,
            self::written( MediaCompanionRole::SUBTITLE , 'fr' , null )
        ) ;
    }
}
