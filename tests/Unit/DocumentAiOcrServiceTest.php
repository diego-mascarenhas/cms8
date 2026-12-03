<?php

namespace Tests\Unit;

use App\Services\DocumentAiOcrService;
use Illuminate\Http\UploadedFile;
use ReflectionMethod;
use Tests\TestCase;

class DocumentAiOcrServiceTest extends TestCase
{
    public function test_defaults_to_gpt_4o_mini_for_photos(): void
    {
        $this->assertSame('openai/gpt-4o-mini', app(DocumentAiOcrService::class)->resolveOcrModel());
        $this->assertSame('anthropic/claude-haiku-4-5-20251001', app(DocumentAiOcrService::class)->resolveOcrFailoverModel());
        $this->assertSame(
            ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
            app(DocumentAiOcrService::class)->providerAndModel('openai/gpt-4o-mini'),
        );
    }

    public function test_uses_the_configured_ocr_model(): void
    {
        config(['ai.ocr_model' => 'anthropic/claude-haiku-4.5']);

        $this->assertSame('anthropic/claude-haiku-4.5', app(DocumentAiOcrService::class)->resolveOcrModel());
    }

    public function test_php_temp_uploads_keep_the_original_image_mime(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'php');
        file_put_contents($path, 'fake-image-bytes');

        try
        {
            $method = new ReflectionMethod(DocumentAiOcrService::class, 'uploadedFileFromPath');
            $method->setAccessible(true);
            /** @var UploadedFile $file */
            $file = $method->invoke(app(DocumentAiOcrService::class), $path, 'lista-precios.jpg');
        } finally
        {
            @unlink($path);
        }

        $this->assertSame('lista-precios.jpg', $file->getClientOriginalName());
        $this->assertSame('image/jpeg', $file->getClientMimeType());
    }

    public function test_oversized_photos_are_shrunk_before_vision(): void
    {
        if (! function_exists('imagecreatetruecolor'))
        {
            $this->markTestSkipped('GD is required to build a sample photo.');
        }

        $path = sys_get_temp_dir().'/lista-'.uniqid('', true).'.jpg';
        $canvas = imagecreatetruecolor(3200, 2400);
        imagejpeg($canvas, $path, 90);
        imagedestroy($canvas);

        $prepared = app(DocumentAiOcrService::class)->prepareImageForVision($path, 'lista-grande.jpg');

        try
        {
            $this->assertTrue($prepared['temporary']);
            $this->assertSame('lista-grande.jpg', $prepared['name']);
            $info = getimagesize($prepared['path']);
            $this->assertNotFalse($info);
            $this->assertLessThanOrEqual(DocumentAiOcrService::MAX_IMAGE_EDGE, max((int) $info[0], (int) $info[1]));
        } finally
        {
            @unlink($path);
            if ($prepared['temporary'] ?? false)
            {
                @unlink($prepared['path']);
            }
        }
    }
}
