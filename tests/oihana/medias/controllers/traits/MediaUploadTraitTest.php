<?php

namespace tests\oihana\medias\controllers\traits ;

use oihana\medias\controllers\MediasController ;
use oihana\medias\controllers\traits\MediaUploadTrait ;
use oihana\medias\MediaRecorder ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

use tests\oihana\medias\controllers\MediasControllerTestCase ;

/**
 * Tests of {@see MediaUploadTrait} : a file sent whose record is not written, because the model answers nothing.
 *
 * @package tests\oihana\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
#[CoversTrait( MediaUploadTrait::class )]
final class MediaUploadTraitTest extends MediasControllerTestCase
{
    protected function recorder() :MediaRecorder
    {
        $model = $this->createStubForIntersectionOfInterfaces( [ InsertModel::class , ListModel::class ] ) ;

        $model->method( 'insert' )->willReturn( null ) ;
        $model->method( 'list'   )->willReturn( [] ) ;

        return new MediaRecorder( $this->catalogues , $this->storages , $model ) ;
    }

    /**
     * The temporary files the controller made, left in the temporary directory.
     *
     * @return list<string>
     */
    private static function temporaries() :array
    {
        return glob( sys_get_temp_dir() . '/uploaded*' ) ?: [] ;
    }

    public function testAFileWhoseRecordIsNotWrittenIsAFailure() :void
    {
        $before  = self::temporaries() ;
        $file    = $this->png() ;
        $request = $this->request( 'POST' , '/medias' )
                        ->withParsedBody( [ 'catalogue' => 'posters' ] )
                        ->withUploadedFiles( [ 'file' => new UploadedFile( $file , 'facade.png' , 'image/png' , (int) filesize( $file ) ) ] ) ;

        $response = $this->controller( [ 'upload.posters' ] )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 500 , $response->getStatusCode() ) ;
        $this->assertStringContainsString( 'The way in wrote no record.' , (string) $response->getBody() ) ;
        $this->assertSame( $before , self::temporaries() , 'the temporary file is removed' ) ;
    }
}
