<?php

declare(strict_types=1);

namespace App\Test;

use App\Service\Exception\RuntimeException;
use App\Service\ScanImage;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class ScanFlowTest extends WebTestCase
{
    public function testScanPreviewAndCyrillicPdfDownload(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Scan')->form([
            'scan[resolution]' => '300',
        ]);
        $client->submit($form);

        $this->assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertIsArray($payload);
        $this->assertArrayHasKey('scanId', $payload);

        $client->request('GET', $payload['previewUrl']);
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'image/jpeg');

        $client->request('GET', sprintf(
            '/scan/%s/download?format=pdf&filename=%s',
            $payload['scanId'],
            rawurlencode('скан')
        ));
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/pdf');

        $disposition = (string) $client->getResponse()->headers->get('content-disposition');
        $this->assertStringContainsString('attachment', $disposition);
        $this->assertStringContainsString('filename*=utf-8\'\'', $disposition);
        $this->assertStringContainsString(rawurlencode('скан.pdf'), $disposition);
    }

    public function testFileNameIsNotAcceptedOnTheScanForm(): void
    {
        $client = static::createClient();
        $token = $this->csrfToken($client);
        $client->request('POST', '/scan', [
            'scan' => [
                'deviceName' => 'mock:scanner',
                'resolution' => '300',
                'fileName' => 'too-early',
                '_token' => $token,
            ],
        ]);

        $this->assertResponseStatusCodeSame(422);
    }

    public function testFormatEstimateMatchesTheDownloadedFile(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/');
        $form = $crawler->selectButton('Scan')->form([
            'scan[resolution]' => '300',
        ]);
        $client->submit($form);
        $this->assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertIsArray($payload);
        $this->assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}_\d{2}_\d{2}_\d{2}$/', $payload['fileName']);

        $id = $payload['scanId'];
        $sizes = [];
        $formats = ['png', 'jpeg'];
        if (extension_loaded('imagick')) {
            $formats[] = 'tiff';
            $formats[] = 'pdf';
        }

        foreach ($formats as $format) {
            $client->request('GET', sprintf('/scan/%s/estimate?format=%s', $id, $format));
            $this->assertResponseIsSuccessful();
            $estimate = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertIsArray($estimate);
            $this->assertSame($format, $estimate['format']);
            $this->assertGreaterThan(0, $estimate['bytes']);
            $sizes[$format] = $estimate['bytes'];

            $client->request('GET', sprintf('/scan/%s/download?format=%s&filename=%s', $id, $format, rawurlencode('page')));
            $this->assertResponseIsSuccessful();
            $this->assertSame((string) $estimate['bytes'], (string) $client->getResponse()->headers->get('content-length'));
        }

        $this->assertNotSame($sizes['png'], $sizes['jpeg']);

        $client->request('GET', sprintf('/scan/%s/estimate?format=gif', $id));
        $this->assertResponseStatusCodeSame(400);

        $client->request('GET', '/scan/'.str_repeat('ab', 16).'/estimate?format=png');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testScannerOptionsAcceptsColonInDeviceName(): void
    {
        $client = static::createClient();
        $client->request('GET', '/scanner/options?device='.rawurlencode('mock:scanner'));

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertSame([150, 300, 600], $data['resolutions']);
    }

    public function testScanAcceptsResolutionAdvertisedOnlyBySelectedDevice(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $scanned = null;
        $this->installTwoScanners($client, $scanned);

        $token = $this->csrfToken($client);
        $client->request('POST', '/scan', [
            'scan' => [
                'deviceName' => 'feeder',
                'resolution' => '1200',
                '_token' => $token,
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $payload = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertIsArray($payload);
        $this->assertArrayHasKey('scanId', $payload);
        $this->assertSame(['feeder', 1200], $scanned);
    }

    public function testScanRejectsResolutionMissingFromSelectedDevice(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $scanned = null;
        $this->installTwoScanners($client, $scanned);

        $token = $this->csrfToken($client);
        $client->request('POST', '/scan', [
            'scan' => [
                'deviceName' => 'feeder',
                'resolution' => '150',
                '_token' => $token,
            ],
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertNull($scanned);
    }

    public function testScannerOptionsRejectsDeviceOutsideScannerList(): void
    {
        $client = static::createClient();
        $scanImage = $this->createMock(ScanImage::class);
        $scanImage->method('getScanners')->willReturn(['mock:scanner']);
        $scanImage->expects($this->never())->method('getScannerOptions');
        $client->getContainer()->set(ScanImage::class, $scanImage);

        $client->request('GET', '/scanner/options?device='.rawurlencode('net:not-listed'));

        $this->assertResponseStatusCodeSame(400);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertSame('Unknown scanner.', $data['error']);
    }

    public function testScannerOptionsDoesNotReturnScanimageStderr(): void
    {
        $client = static::createClient();
        $scanImage = $this->createMock(ScanImage::class);
        $scanImage->method('getScanners')->willReturn(['mock:scanner']);
        $scanImage->method('getScannerOptions')->willThrowException(
            new RuntimeException("scanimage failed (1):\nsecret-stderr-token")
        );
        $client->getContainer()->set(ScanImage::class, $scanImage);

        $client->request('GET', '/scanner/options?device='.rawurlencode('mock:scanner'));

        $this->assertResponseStatusCodeSame(502);
        $content = (string) $client->getResponse()->getContent();
        $this->assertStringNotContainsString('secret-stderr-token', $content);
        $data = json_decode($content, true);
        $this->assertSame('Could not obtain scanner options', $data['error']);
    }

    private function csrfToken($client): string
    {
        $crawler = $client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        return (string) $crawler->filter('input[name="scan[_token]"]')->attr('value');
    }

    /**
     * @param mixed $scanned
     */
    private function installTwoScanners($client, mixed &$scanned): void
    {
        $fixture = dirname(__DIR__).'/tests/fixtures/sample.png';
        $scanImage = $this->createMock(ScanImage::class);
        $scanImage->method('getScanners')->willReturn(['flatbed', 'feeder']);
        $scanImage->method('getScannerOptions')->willReturnCallback(static function (string $device): array {
            return match ($device) {
                'flatbed' => ['resolutions' => [150, 300]],
                'feeder' => ['resolutions' => [600, 1200]],
                default => throw new RuntimeException('unexpected device'),
            };
        });
        $scanImage->method('scanToFile')->willReturnCallback(static function ($task, string $path) use (&$scanned, $fixture): void {
            $scanned = [$task->getDeviceName(), $task->getResolution()];
            copy($fixture, $path);
        });
        $client->getContainer()->set(ScanImage::class, $scanImage);
    }
}
