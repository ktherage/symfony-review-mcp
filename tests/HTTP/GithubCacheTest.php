<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\HTTP;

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
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\WebLink\HttpHeaderParser;

final class GithubCacheTest extends TestCase
{
    private const int PULL_REQUEST_TTL = 3600;
    private const int REVIEW_TTL = 31536000;

    private MockClock $clock;
    private int $requestCount = 0;

    /** @var array{int, array<string, string>, string} */
    private array $mockedResponse = [200, ['cache-control' => 'no-store'], '[]'];

    /** @var array<string, list<string>> */
    private array $sentHeaders = [];
    private string $sentUrl = '';

    /** @param positive-int $maxTtl */
    private function makeClient(int $maxTtl = self::REVIEW_TTL, ?string $token = 'x'): ScopingHttpClient
    {
        $this->clock = new MockClock();
        $mockHttpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            ++$this->requestCount;
            $this->sentUrl = $url;
            /** @var array{normalized_headers: array<string, list<string>>} $options */
            $this->sentHeaders = $options['normalized_headers'];

            return new MockResponse($this->mockedResponse[2], ['http_code' => $this->mockedResponse[0], 'response_headers' => $this->mockedResponse[1]]);
        });
        $cachePool = new TagAwareAdapter(new ArrayAdapter(clock: $this->clock));

        return ScopingHttpClient::forBaseUri(new CachingHttpClient($mockHttpClient, $cachePool, sharedCache: false, maxTtl: $maxTtl), 'https://api.github.com/', [
            'headers' => [
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2026-03-10',
            ],
            'auth_bearer' => $token,
        ]);
    }

    public function testRequestsGoToGithubWithDefaultHeadersAndBearerToken(): void
    {
        $this->makeClient(token: 'ghp_123456')->request('GET', '/repos/owner/repo/pulls')->getContent();

        self::assertSame('https://api.github.com/repos/owner/repo/pulls', $this->sentUrl);
        self::assertSame(['Accept: application/vnd.github+json'], $this->sentHeaders['accept']);
        self::assertSame(['X-GitHub-Api-Version: 2026-03-10'], $this->sentHeaders['x-github-api-version']);
        self::assertSame(['Authorization: Bearer ghp_123456'], $this->sentHeaders['authorization']);
    }

    public function testNoAuthorizationHeaderWithoutToken(): void
    {
        $this->makeClient(token: null)->request('GET', '/repos/owner/repo/pulls')->getContent();

        self::assertArrayNotHasKey('authorization', $this->sentHeaders);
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
