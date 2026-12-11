<?php

declare(strict_types=1);

namespace App\Test;

use App\Service\Exception\ScanNotFoundException;
use App\Service\ScanConverter;
use App\Service\ScanResultStore;
use PHPUnit\Framework\TestCase;

class ScanResultStoreTest extends TestCase
{
    public function testSaveAndGetRoundTrip(): void
    {
        $directory = sys_get_temp_dir().'/sane_store_'.uniqid('', true);
        $store = new ScanResultStore(new ScanConverter(), $directory, 900);

        try {
            $meta = $store->save($this->copyFixture(), 'скан', 'mock:scanner', 300);
            $loaded = $store->get($meta['id']);

            $this->assertSame('скан', $loaded['fileName']);
            $this->assertStringEndsWith('/'.ScanResultStore::CANONICAL_FILENAME, $loaded['canonicalPath']);
            $this->assertFileExists($loaded['canonicalPath']);
            $this->assertSame(IMAGETYPE_PNG, getimagesize($loaded['canonicalPath'])[2]);
            $this->assertFileExists($loaded['previewPath']);
            $this->assertSame(IMAGETYPE_JPEG, getimagesize($loaded['previewPath'])[2]);
        } finally {
            $this->removeDir($directory);
        }
    }

    public function testExpiredScanIsRejected(): void
    {
        $directory = sys_get_temp_dir().'/sane_store_'.uniqid('', true);
        $store = new ScanResultStore(new ScanConverter(), $directory, 900);

        try {
            $meta = $store->save($this->copyFixture(), 'doc', 'mock:scanner', 300);
            $metaFile = $directory.'/'.$meta['id'].'/meta.json';
            $payload = json_decode((string) file_get_contents($metaFile), true);
            $payload['createdAt'] = time() - 901;
            file_put_contents($metaFile, json_encode($payload));

            $this->expectException(ScanNotFoundException::class);
            $store->get($meta['id']);
        } finally {
            $this->removeDir($directory);
        }
    }

    public function testPngEstimateIsTheCanonicalFileAndOtherFormatsMatchExport(): void
    {
        $directory = sys_get_temp_dir().'/sane_store_'.uniqid('', true);
        $store = new ScanResultStore(new ScanConverter(), $directory, 900);

        try {
            $meta = $store->save($this->copyFixture(), 'doc', 'mock:scanner', 300);
            $canonical = $store->get($meta['id'])['canonicalPath'];
            $this->assertSame(filesize($canonical), $store->estimateBytes($meta['id'], 'PNG'));

            $jpegBytes = $store->estimateBytes($meta['id'], 'jpeg');
            $jpegExport = $store->export($meta['id'], 'jpeg');
            $this->assertSame($jpegBytes, filesize($jpegExport));
            $this->assertSame(IMAGETYPE_JPEG, getimagesize($jpegExport)[2]);
            $this->assertNotSame(filesize($canonical), $jpegBytes);

            touch($jpegExport, time() - 120);
            clearstatcache(true, $jpegExport);
            $mtime = filemtime($jpegExport);
            $this->assertSame($jpegBytes, $store->estimateBytes($meta['id'], 'jpeg'));
            clearstatcache(true, $jpegExport);
            $this->assertSame($mtime, filemtime($jpegExport));

            if (extension_loaded('imagick')) {
                $tiffBytes = $store->estimateBytes($meta['id'], 'tiff');
                $tiff = new \Imagick($store->export($meta['id'], 'tiff'));
                try {
                    $this->assertSame(\Imagick::COMPRESSION_LZW, $tiff->getImageCompression());
                    $this->assertSame($tiffBytes, filesize($store->export($meta['id'], 'tiff')));
                } finally {
                    $tiff->clear();
                    $tiff->destroy();
                }

                $pdfBytes = $store->estimateBytes($meta['id'], 'pdf');
                $pdf = (string) file_get_contents($store->export($meta['id'], 'pdf'));
                $this->assertStringContainsString('FlateDecode', $pdf);
                $this->assertSame($pdfBytes, strlen($pdf));
            }
        } finally {
            $this->removeDir($directory);
        }
    }

    public function testInvalidIdIsRejected(): void
    {
        $store = new ScanResultStore(new ScanConverter(), sys_get_temp_dir().'/sane_store_invalid', 900);

        $this->expectException(ScanNotFoundException::class);
        $store->get('../etc/passwd');
    }

    private function copyFixture(): string
    {
        $source = dirname(__DIR__).'/tests/fixtures/sample.png';
        $copy = sys_get_temp_dir().'/sane_src_'.uniqid('', true).'.png';
        copy($source, $copy);

        return $copy;
    }

    private function removeDir(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (glob($directory.'/*') ?: [] as $child) {
            if (is_dir($child)) {
                $this->removeDir($child);
            } else {
                @unlink($child);
            }
        }
        @rmdir($directory);
    }
}
