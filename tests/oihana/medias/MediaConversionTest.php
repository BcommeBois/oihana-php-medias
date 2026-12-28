<?php

namespace tests\oihana\medias ;

use InvalidArgumentException ;

use oihana\files\enums\ImageMimeType ;
use oihana\medias\MediaConversion ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\constants\Oihana ;

/**
 * What a catalogue does with an image of a type : read from its rules, checked, and how it is written always told.
 */
#[CoversClass( MediaConversion::class )]
final class MediaConversionTest extends TestCase
{
    public function testAConversionIsRead() :void
    {
        $logo  = MediaConversion::fromArray( [ Oihana::FROM => 'image/png'  , Oihana::TO => 'image/webp' , Oihana::LOSSLESS => true ] , 'logos' ) ;
        $photo = MediaConversion::fromArray( [ Oihana::FROM => 'image/jpeg' , Oihana::TO => 'image/webp' , Oihana::QUALITY  => 90   ] , 'logos' ) ;

        $this->assertEquals( new MediaConversion( ImageMimeType::PNG , ImageMimeType::WEBP , lossless : true ) , $logo ) ;
        $this->assertSame( [ 'from' => 'image/png'  , 'to' => 'image/webp' , 'lossless' => true ] , $logo->toArray() , 'no quality' ) ;
        $this->assertSame( [ 'from' => 'image/jpeg' , 'to' => 'image/webp' , 'lossless' => false , 'quality' => 90 ] , $photo->toArray() ) ;
    }

    public function testHowItIsWrittenIsToldWhenItIsNotGiven() :void
    {
        $this->assertSame( [ 'from' => 'image/png'  , 'to' => 'image/webp' , 'lossless' => false , 'quality' => 80 ] , new MediaConversion( 'image/png'  , 'image/webp' )->toArray() ) ;
        $this->assertSame( [ 'from' => 'image/png'  , 'to' => 'image/jpeg' , 'lossless' => false , 'quality' => 80 ] , new MediaConversion( 'image/png'  , 'image/jpeg' )->toArray() ) ;
        $this->assertSame( [ 'from' => 'image/webp' , 'to' => 'image/png'  , 'lossless' => true ]                    , new MediaConversion( 'image/webp' , 'image/png'  )->toArray() ) ;
    }

    /**
     * 🔑 What is written is what is read again : a catalogue exported, or sent back by a client, changes nothing.
     */
    public function testWhatItTellsIsReadAgain() :void
    {
        foreach ( [ [ 'image/png' , 'image/webp' , true ] , [ 'image/jpeg' , 'image/webp' , false , 90 ] , [ 'image/webp' , 'image/png' ] , [ 'image/png' , 'image/jpeg' ] ] as $values )
        {
            $conversion = new MediaConversion( ...$values ) ;

            $this->assertEquals( $conversion , MediaConversion::fromArray( $conversion->toArray() , 'logos' ) ) ;
        }
    }

    /**
     * @return array<string, array{0: array<mixed>, 1: string}>
     */
    public static function unreadableConversions() :array
    {
        $png = [ 'from' => 'image/png' , 'to' => 'image/webp' ] ;

        return
        [
            'no type received'          => [ [ 'to' => 'image/webp' ]                                      , 'two types' ] ,
            'no type kept'              => [ [ 'from' => 'image/png' ]                                     , 'two types' ] ,
            'a type not a string'       => [ [ 'from' => 1 , 'to' => 'image/webp' ]                        , 'two types' ] ,
            'a type it cannot read'     => [ [ 'from' => 'png' , 'to' => 'image/webp' ]                    , 'made of pixels' ] ,
            'every image'               => [ [ 'from' => 'image/*' , 'to' => 'image/webp' ]                , 'made of pixels' ] ,
            'a drawing'                 => [ [ 'from' => 'image/svg+xml' , 'to' => 'image/webp' ]          , 'made of pixels' ] ,
            'a document'                => [ [ 'from' => 'application/pdf' , 'to' => 'image/webp' ]        , 'made of pixels' ] ,
            'a type it cannot write'    => [ [ 'from' => 'image/png' , 'to' => 'image/gif' ]               , 'keeps one of' ] ,
            'the same type'             => [ [ 'from' => 'image/webp' , 'to' => 'image/webp' ]             , 'given twice' ] ,
            'a lossless JPEG'           => [ [ 'from' => 'image/png' , 'to' => 'image/jpeg' , 'lossless' => true ]  , 'cannot be lossless' ] ,
            'a PNG that loses'          => [ [ 'from' => 'image/webp' , 'to' => 'image/png' , 'lossless' => false ] , 'is lossless' ] ,
            'a PNG with a quality'      => [ [ 'from' => 'image/webp' , 'to' => 'image/png' , 'quality' => 90 ]     , 'has no quality' ] ,
            'lossless with a quality'   => [ [ ...$png , 'lossless' => true , 'quality' => 90 ]            , 'has no quality' ] ,
            'a quality of zero'         => [ [ ...$png , 'quality' => 0 ]                                  , 'from 1 to 100' ] ,
            'a quality too high'        => [ [ ...$png , 'quality' => 101 ]                                , 'from 1 to 100' ] ,
            'a quality as text'         => [ [ ...$png , 'quality' => '90' ]                               , 'as a number' ] ,
            'lossless as text'          => [ [ ...$png , 'lossless' => 'yes' ]                             , 'true or false' ] ,
            'a key it does not know'    => [ [ ...$png , 'width' => 800 ]                                  , 'does not know : width' ] ,
        ] ;
    }

    /**
     * @param array<mixed> $definition
     */
    #[DataProvider( 'unreadableConversions' )]
    public function testAnUnreadableConversionIsRefused( array $definition , string $message ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( $message ) ;

        MediaConversion::fromArray( $definition , 'logos' ) ;
    }

    public function testTheQualityMayBeOneOrAHundred() :void
    {
        $this->assertSame( 1   , new MediaConversion( 'image/png' , 'image/webp' , quality : 1   )->quality ) ;
        $this->assertSame( 100 , new MediaConversion( 'image/png' , 'image/webp' , quality : 100 )->quality ) ;
    }
}
