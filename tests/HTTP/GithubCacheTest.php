<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\HTTP;

use Ktherage\SymfonyReviewMcp\HTTP\GithubHttpClient;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\PullsFetcher;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\ReviewsFetcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\CachingHttpClient;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\WebLink\HttpHeaderParser;

final class GithubCacheTest extends TestCase
{
    private const int PULL_REQUEST_TTL = 3600;
    private const int REVIEW_TTL = 31536000;

    private MockClock $clock;
    private int $requestCount = 0;

    /** @var array{int, array<string, string>, string} */
    private array $mockedResponse = [200, ['cache-control' => 'no-store'], '[]'];

    /** @param positive-int $maxTtl */
    private function makeClient(int $maxTtl = self::REVIEW_TTL): GithubHttpClient
    {
        $this->clock = new MockClock();
        $mockHttpClient = new MockHttpClient(function (): MockResponse {
            ++$this->requestCount;

            return new MockResponse($this->mockedResponse[2], ['http_code' => $this->mockedResponse[0], 'response_headers' => $this->mockedResponse[1]]);
        });
        $cachePool = new TagAwareAdapter(new ArrayAdapter(clock: $this->clock));

        return new GithubHttpClient(new CachingHttpClient($mockHttpClient, $cachePool, sharedCache: false, maxTtl: $maxTtl), 'x');
    }

    public function testSuccessfulPullsPageIsCachedDespiteNoStore(): void
    {
        $fetcher = new PullsFetcher($this->makeClient(), new HttpHeaderParser(), self::PULL_REQUEST_TTL);

        iterator_to_array($fetcher->fetch());
        iterator_to_array($fetcher->fetch());

        self::assertSame(1, $this->requestCount);
    }

    public function testSuccessfulReviewsWithoutCacheHeadersAreCached(): void
    {
        $this->mockedResponse = [200, [], '[]'];
        $fetcher = new ReviewsFetcher($this->makeClient(), new HttpHeaderParser(), self::REVIEW_TTL);

        iterator_to_array($fetcher->fetch(1));
        iterator_to_array($fetcher->fetch(1));

        self::assertSame(1, $this->requestCount);
    }

    public function testRateLimitResponseIsNotCached(): void
    {
        // Must be empty: an unread body is never cached, whatever the status.
        $this->mockedResponse = [429, ['content-length' => '0'], ''];
        $fetcher = new ReviewsFetcher($this->makeClient(), new HttpHeaderParser(), self::REVIEW_TTL);

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                iterator_to_array($fetcher->fetch(1));
                self::fail('A 429 must throw.');
            } catch (ClientException) {
            }
        }

        self::assertSame(2, $this->requestCount);
    }

    public function testReviewsOutliveTheDefaultOneDayMaxTtl(): void
    {
        $fetcher = new ReviewsFetcher($this->makeClient(), new HttpHeaderParser(), self::REVIEW_TTL);
        iterator_to_array($fetcher->fetch(1));

        $this->clock->sleep(2 * 86400);
        iterator_to_array($fetcher->fetch(1));

        self::assertSame(1, $this->requestCount);
    }

    public function testDefaultMaxTtlWouldEvictReviewsAfterOneDay(): void
    {
        $fetcher = new ReviewsFetcher($this->makeClient(86400), new HttpHeaderParser(), self::REVIEW_TTL);
        iterator_to_array($fetcher->fetch(1));

        $this->clock->sleep(2 * 86400);
        iterator_to_array($fetcher->fetch(1));

        self::assertSame(2, $this->requestCount);
    }
}
