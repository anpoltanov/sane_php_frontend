<?php

declare(strict_types=1);

namespace App\Test;

use App\Service\ScanConverter;
use PHPUnit\Framework\TestCase;

class ScanConverterTest extends TestCase
{
    public function testJpegExportIsEncodedFromPng(): void
    {
        $converter = new ScanConverter();
        $destination = sys_get_temp_dir().'/sane_convert_'.uniqid('', true).'.jpg';

        try {
            $converter->convert($this->fixture(), $destination, ScanConverter::FORMAT_JPEG);
            $this->assertFileExists($destination);
            $info = getimagesize($destination);
            $this->assertNotFalse($info);
            $this->assertSame(IMAGETYPE_JPEG, $info[2]);
            $this->assertNotSame(md5_file($this->fixture()), md5_file($destination));
        } finally {
            @unlink($destination);
        }
    }

    public function testPngExportCopiesCanonicalBytes(): void
    {
        $converter = new ScanConverter();
        $destination = sys_get_temp_dir().'/sane_convert_'.uniqid('', true).'.png';

        try {
            $converter->convert($this->fixture(), $destination, ScanConverter::FORMAT_PNG);
            $this->assertFileExists($destination);
            $this->assertSame(md5_file($this->fixture()), md5_file($destination));
        } finally {
            @unlink($destination);
        }
    }

    public function testPreviewIsSmallerThanSourceWidth(): void
    {
        $converter = new ScanConverter();
        $destination = sys_get_temp_dir().'/sane_preview_'.uniqid('', true).'.jpg';

        try {
            $converter->generatePreview($this->fixture(), $destination, 16);
            $this->assertFileExists($destination);
            $info = getimagesize($destination);
            $this->assertNotFalse($info);
            $this->assertLessThanOrEqual(16, $info[0]);
        } finally {
            @unlink($destination);
        }
    }

    public function testPdfExport(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('imagick is required for PDF export');
        }

        $converter = new ScanConverter();
        $destination = sys_get_temp_dir().'/sane_convert_'.uniqid('', true).'.pdf';

        try {
            $converter->convert($this->fixture(), $destination, ScanConverter::FORMAT_PDF);
            $this->assertFileExists($destination);
            $bytes = (string) file_get_contents($destination);
            $this->assertGreaterThan(0, strlen($bytes));
            $this->assertStringContainsString('FlateDecode', $bytes);
            $this->assertStringNotContainsString('DCTDecode', $bytes);
            $this->assertSame('application/pdf', $converter->mimeType(ScanConverter::FORMAT_PDF));
        } finally {
            @unlink($destination);
        }
    }

    private function fixture(): string
    {
        $path = dirname(__DIR__).'/tests/fixtures/sample.png';
        $this->assertFileExists($path);

        return $path;
    }
}
