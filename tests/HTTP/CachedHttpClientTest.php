<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\HTTP;

use Ktherage\SymfonyReviewMcp\HTTP\CachedHttpClient;
use Ktherage\SymfonyReviewMcp\HTTP\CachedResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

final class CachedHttpClientTest extends TestCase
{
    private MockHttpClient $inner;

    private FilesystemAdapter $cache;

    private string $cacheDirectory;

    private LoggerInterface $logger;

    private CachedHttpClient $client;

    protected function setUp(): void
    {
        $this->cacheDirectory = sys_get_temp_dir().'/sr-mcp-cache-'.uniqid('', true);
        $this->inner = new MockHttpClient(static fn (): MockResponse => new MockResponse('{"n": 1}', ['http_code' => 200]));
        $this->cache = new FilesystemAdapter('test', 0, $this->cacheDirectory);

        $logger = $this->createStub(LoggerInterface::class);

        $this->logger = $logger;

        $this->client = new CachedHttpClient($this->inner, $this->cache, $this->logger);
    }

    protected function tearDown(): void
    {
        $this->recursiveRemove($this->cacheDirectory);
    }

    public function testZeroTtlRuleSkipsCacheAndDelegatesEveryTime(): void
    {
        $client = new CachedHttpClient($this->inner, $this->cache, $this->logger, ['#^GET https://example\\.com/pulls$#' => 0]);

        $first = $client->request('GET', 'https://example.com/pulls');
        $second = $client->request('GET', 'https://example.com/pulls');

        self::assertSame(2, $this->inner->getRequestsCount());
        self::assertNotInstanceOf(CachedResponse::class, $first);
        self::assertNotInstanceOf(CachedResponse::class, $second);
        self::assertSame('{"n": 1}', $first->getContent());
    }

    public function testPositiveTtlRuleExpiresTheCachedEntry(): void
    {
        $client = new CachedHttpClient($this->inner, $this->cache, $this->logger, ['#/pulls#' => 1]);

        $client->request('GET', 'https://example.com/pulls');
        $client->request('GET', 'https://example.com/pulls');
        self::assertSame(1, $this->inner->getRequestsCount());

        sleep(2);
        $client->request('GET', 'https://example.com/pulls');
        self::assertSame(2, $this->inner->getRequestsCount());
    }

    public function testRequestMatchingNoRuleUsesAdapterDefaultLifetime(): void
    {
        $client = new CachedHttpClient($this->inner, $this->cache, $this->logger, ['#/issues#' => 0]);

        $client->request('GET', 'https://example.com/pulls');
        $client->request('GET', 'https://example.com/pulls');

        self::assertSame(1, $this->inner->getRequestsCount());
    }

    public function testFirstMatchingRuleWins(): void
    {
        $client = new CachedHttpClient($this->inner, $this->cache, $this->logger, ['#/pulls\\?#' => 0, '#/pulls#' => 3600]);

        $client->request('GET', 'https://example.com/pulls?page=1');
        $client->request('GET', 'https://example.com/pulls?page=1');
        self::assertSame(2, $this->inner->getRequestsCount());

        $client->request('GET', 'https://example.com/pulls/1/comments');
        $client->request('GET', 'https://example.com/pulls/1/comments');
        self::assertSame(3, $this->inner->getRequestsCount());
    }

    public function testErrorResponseIsNotCached(): void
    {
        $inner = new MockHttpClient([
            new MockResponse('{"message": "rate limited"}', ['http_code' => 429]),
            new MockResponse('{"n": 1}', ['http_code' => 200]),
        ]);
        $client = new CachedHttpClient($inner, $this->cache, $this->logger);

        try {
            $client->request('GET', 'https://example.com/pulls');
            self::fail('A 429 response must throw.');
        } catch (ClientExceptionInterface) {
        }

        self::assertSame('{"n": 1}', $client->request('GET', 'https://example.com/pulls')->getContent());
        self::assertSame(2, $inner->getRequestsCount());
    }

    public function testRequestIsCachedOnMissAndReusedOnHit(): void
    {
        $first = $this->client->request('GET', 'https://example.com/pulls');
        $second = $this->client->request('GET', 'https://example.com/pulls');

        self::assertSame(1, $this->inner->getRequestsCount());
        self::assertInstanceOf(CachedResponse::class, $first);
        self::assertInstanceOf(CachedResponse::class, $second);
        self::assertSame('{"n": 1}', $first->getContent());
        self::assertSame(200, $second->getStatusCode());
    }

    public function testDifferentRequestsAreCachedIndependently(): void
    {
        $this->client->request('GET', 'https://example.com/pulls');
        $this->client->request('GET', 'https://example.com/issues');

        self::assertSame(2, $this->inner->getRequestsCount());
        $this->client->request('GET', 'https://example.com/pulls');
        self::assertSame(2, $this->inner->getRequestsCount());
    }

    public function testCacheIsPersistedAcrossClientInstancesSharingTheAdapter(): void
    {
        $this->client->request('GET', 'https://example.com/pulls');

        $otherClient = new CachedHttpClient(new MockHttpClient(new MockResponse('{"n": 2}')), $this->cache, $this->logger);
        $result = $otherClient->request('GET', 'https://example.com/pulls');

        self::assertSame('{"n": 1}', $result->getContent());
    }

    public function testStreamDelegatesToInnerClient(): void
    {
        $stream = $this->createStub(ResponseStreamInterface::class);
        $wrappedInner = $this->createStub(HttpClientInterface::class);
        $wrappedInner->method('stream')->willReturn($stream);

        $client = new CachedHttpClient($wrappedInner, $this->cache, $this->logger);

        self::assertSame($stream, $client->stream([new MockResponse('')]));
    }

    public function testWithOptionsReturnsNewInstancePreservingCache(): void
    {
        $scoped = $this->client->withOptions(['base_uri' => 'https://example.com']);

        self::assertNotSame($this->client, $scoped);
        self::assertSame($this->cache, $this->getProperty($scoped, 'cache'));
        self::assertSame($this->logger, $this->getProperty($scoped, 'logger'));
        self::assertSame([], $this->getProperty($scoped, 'ttlRules'));
    }

    public function testResetDelegatesWhenInnerSupportsReset(): void
    {
        $inner = $this->createMockForIntersectionOfInterfaces([HttpClientInterface::class, ResetInterface::class]);
        $inner->expects(self::once())->method('reset');

        $client = new CachedHttpClient($inner, $this->cache, $this->logger);
        $client->reset();
    }

    public function testResetIsNoOpWhenInnerDoesNotSupportReset(): void
    {
        $this->client->reset();

        $response = $this->client->request('GET', 'https://example.com/pulls');
        self::assertSame('{"n": 1}', $response->getContent());
    }

    private function getProperty(CachedHttpClient $client, string $property): mixed
    {
        $reflection = new \ReflectionProperty(CachedHttpClient::class, $property);

        return $reflection->getValue($client);
    }

    private function recursiveRemove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $directory.'/'.$entry;
            is_dir($path) ? $this->recursiveRemove($path) : unlink($path);
        }

        rmdir($directory);
    }
}
