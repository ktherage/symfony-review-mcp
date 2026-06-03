<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\HTTP;

use Ktherage\SymfonyReviewMcp\HTTP\CachedResponse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CachedResponseTest extends TestCase
{
    private CachedResponse $cachedResponse;

    protected function setUp(): void
    {
        $inner = new MockHttpClient(new MockResponse('{"hello": "world"}', [
            'http_code' => 201,
            'response_headers' => ['content-type' => ['application/json']],
            'total_time' => 0.42,
        ]));
        $issued = $inner->request('GET', 'https://example.com');

        $this->cachedResponse = new CachedResponse($issued);
    }

    public function testConstructorSnapshotsStatusCodeHeadersContentAndArray(): void
    {
        self::assertSame(201, $this->cachedResponse->getStatusCode());
        self::assertSame('{"hello": "world"}', $this->cachedResponse->getContent());
        self::assertSame(['hello' => 'world'], $this->cachedResponse->toArray());
        self::assertSame('application/json', $this->cachedResponse->getHeaders()['content-type'][0]);
    }

    public function testGetHeadersContainsAllResponseHeaders(): void
    {
        $headers = $this->cachedResponse->getHeaders(false);

        self::assertArrayHasKey('content-type', $headers);
        self::assertNotEmpty($headers['content-type']);
    }

    public function testToArrayParsesJsonContent(): void
    {
        self::assertSame(['hello' => 'world'], $this->cachedResponse->toArray(false));
    }

    public function testGetInfoReturnsSnapshotWithoutClosures(): void
    {
        $info = $this->cachedResponse->getInfo();

        self::assertIsArray($info);
        self::assertArrayHasKey('http_code', $info);
        self::assertSame(201, $info['http_code']);
        foreach ($info as $value) {
            self::assertNotInstanceOf(\Closure::class, $value);
        }
    }

    public function testCancelIsANoOp(): void
    {
        $this->cachedResponse->cancel();

        self::assertSame('{"hello": "world"}', $this->cachedResponse->getContent());
    }
}
