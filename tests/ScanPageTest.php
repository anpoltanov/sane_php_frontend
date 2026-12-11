<?php

declare(strict_types=1);

namespace App\Test;

use App\Service\ScanImage;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class ScanPageTest extends WebTestCase
{
    public function testScanPageReturnsSuccessfulResponse(): void
    {
        $client = static::createClient();
        $this->mockScanImage($client);

        $client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Scanner');
        $this->assertSelectorExists('select[name="scan[deviceName]"]');
        $this->assertSelectorNotExists('select[name="scan[extension]"]');
    }

    public function testScanFormIncludesCsrfToken(): void
    {
        $client = static::createClient();
        $this->mockScanImage($client);

        $crawler = $client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form');
        $this->assertGreaterThan(
            0,
            $crawler->filter('input[type="hidden"][name$="[_token]"]')->count(),
            'CSRF token field should be present on the scan form'
        );
    }

    public function testPreviewPanelAndFormatChoicesAreRendered(): void
    {
        $client = static::createClient();
        $this->mockScanImage($client);

        $client->request('GET', '/');

        $this->assertSelectorExists('[data-controller="scan"]');
        $this->assertSelectorExists('input[name="downloadFormat"][value="pdf"]');
        $this->assertSelectorExists('input[name="downloadFormat"][value="jpeg"]');
        $this->assertSelectorExists('.scan-preview[hidden]');
    }

    public function testScanLayoutPutsTheFormLeftOfThePreview(): void
    {
        $client = static::createClient();
        $this->mockScanImage($client);

        $crawler = $client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.scan-layout > .scan-layout__form.col-12.col-lg-6 form[data-scan-target="form"]');
        $this->assertSelectorExists('.scan-layout > .scan-layout__result.col-12.col-lg-6 .scan-preview[hidden]');
        $this->assertSelectorExists('.scan-layout__result [data-scan-target="downloadButton"]');
        $this->assertSelectorExists('.scan-layout__result input[name="downloadFormat"]');

        $columns = $crawler->filter('.scan-layout > .col-12');
        $this->assertCount(2, $columns);
        $this->assertGreaterThan(0, $columns->eq(0)->filter('form')->count());
        $this->assertSame(0, $columns->eq(0)->filter('.scan-preview')->count());
        $this->assertGreaterThan(0, $columns->eq(1)->filter('.scan-preview')->count());
        $this->assertSame(0, $columns->eq(1)->filter('form')->count());
        $this->assertSame(0, $columns->eq(0)->filter('[data-scan-target="filename"]')->count());
        $this->assertSame(0, $columns->eq(0)->filter('[data-scan-target="downloadButton"]')->count());
    }

    public function testDownloadControlsSitAboveThePreview(): void
    {
        $client = static::createClient();
        $this->mockScanImage($client);

        $crawler = $client->request('GET', '/');
        $preview = $crawler->filter('.scan-preview')->html();
        $positions = [
            'filename' => strpos($preview, 'data-scan-target="filename"'),
            'format' => strpos($preview, 'data-scan-target="format"'),
            'estimate' => strpos($preview, 'data-scan-target="sizeEstimate"'),
            'download' => strpos($preview, 'data-scan-target="downloadButton"'),
            'image' => strpos($preview, 'data-scan-target="previewImage"'),
        ];
        foreach ($positions as $name => $position) {
            $this->assertNotFalse($position, $name.' should be rendered in the preview column');
        }

        $this->assertLessThan($positions['format'], $positions['filename']);
        $this->assertLessThan($positions['estimate'], $positions['format']);
        $this->assertLessThan($positions['download'], $positions['estimate']);
        $this->assertLessThan($positions['image'], $positions['download']);
        $this->assertSelectorTextContains('[data-scan-target="sizeEstimate"]', 'Estimated size');
        $this->assertStringContainsString(
            'max-width: min(100%, 50vw);',
            (string) file_get_contents(dirname(__DIR__).'/assets/styles/app.css')
        );
    }

    public function testFileNameIsOnlyOnThePostScanPanel(): void
    {
        $client = static::createClient();
        $this->mockScanImage($client);

        $crawler = $client->request('GET', '/');

        $this->assertSelectorNotExists('input[name="scan[fileName]"]');
        $this->assertSelectorExists('.scan-layout__result #download-file-name[data-scan-target="filename"][maxlength="50"]');
        $this->assertSame(
            0,
            $crawler->filter('form[data-scan-target="form"]')->filter('#download-file-name')->count()
        );
    }

    public function testWebAppManifestIsInstallableWithoutAServiceWorker(): void
    {
        $client = static::createClient();
        $this->mockScanImage($client);

        $client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('link[rel="manifest"][href="/manifest.webmanifest"]');
        $this->assertSelectorExists('meta[name="theme-color"][content="#212529"]');
        $this->assertSelectorExists('meta[name="mobile-web-app-capable"][content="yes"]');
        $this->assertSelectorExists('link[rel="apple-touch-icon"][href="/icons/apple-touch-icon.png"]');
        $this->assertStringNotContainsString('serviceWorker', (string) $client->getResponse()->getContent());

        $manifestPath = dirname(__DIR__).'/public/manifest.webmanifest';
        $this->assertFileExists($manifestPath);
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $this->assertIsArray($manifest);
        $this->assertSame('Scanner', $manifest['name']);
        $this->assertSame('Scanner', $manifest['short_name']);
        $this->assertSame('/', $manifest['start_url']);
        $this->assertSame('/', $manifest['scope']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('#212529', $manifest['theme_color']);
        $this->assertArrayNotHasKey('serviceworker', $manifest);

        $sizes = [];
        foreach ($manifest['icons'] as $icon) {
            $this->assertSame('image/png', $icon['type']);
            $relative = (string) $icon['src'];
            $this->assertStringStartsWith('/icons/', $relative);
            $path = dirname(__DIR__).'/public'.$relative;
            $this->assertFileExists($path);
            $info = getimagesize($path);
            $this->assertNotFalse($info);
            $this->assertSame(IMAGETYPE_PNG, $info[2]);
            $this->assertSame($icon['sizes'], $info[0].'x'.$info[1]);
            $sizes[] = $icon['sizes'];
        }
        $this->assertContains('192x192', $sizes);
        $this->assertContains('512x512', $sizes);

        $apple = dirname(__DIR__).'/public/icons/apple-touch-icon.png';
        $this->assertFileExists($apple);
        $appleInfo = getimagesize($apple);
        $this->assertNotFalse($appleInfo);
        $this->assertSame(180, $appleInfo[0]);
        $this->assertSame(180, $appleInfo[1]);
        $this->assertFileDoesNotExist(dirname(__DIR__).'/public/sw.js');
        $this->assertFileDoesNotExist(dirname(__DIR__).'/public/service-worker.js');
    }

    private function mockScanImage($client): void
    {
        $scanImage = $this->createMock(ScanImage::class);
        $scanImage->method('getScanners')->willReturn(['test-scanner']);
        $scanImage->method('getScannerOptions')->willReturn(['resolutions' => [300, 600]]);

        $client->getContainer()->set(ScanImage::class, $scanImage);
    }
}
