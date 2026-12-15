<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\RAG\Fetcher;

use Ktherage\SymfonyReviewMcp\RAG\Fetcher\PullsFetcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\WebLink\HttpHeaderParser;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

final class PullsFetcherTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function mergedPull(int $number, string $login, string $association, string $body): array
    {
        return [
            'url' => "https://api.github.com/repos/owner/repo/pulls/$number",
            'number' => $number,
            'merged_at' => '2024-01-01T00:00:00Z',
            'user' => ['login' => $login],
            'author_association' => $association,
            'body' => $body,
        ];
    }

    /**
     * @param list<string>          $requests
     * @param \Closure(int): string $pageBodyFactory
     */
    private function makeFetcher(array &$requests, callable $pageBodyFactory, int $lastPageNumber = 1): PullsFetcher
    {
        $mockHttpClient = new MockHttpClient(static function (string $method, string $url) use (&$requests, $pageBodyFactory, $lastPageNumber): MockResponse {
            self::assertSame('GET', $method);
            $requests[] = $method.' '.$url;

            $pageNumber = (int) (preg_match('/[?&]page=(\d+)/', $url, $matches) ? $matches[1] : 1);
            $pageBody = $pageBodyFactory($pageNumber);

            if (1 === $lastPageNumber) {
                return new MockResponse($pageBody);
            }

            if ($pageNumber >= $lastPageNumber) {
                return new MockResponse($pageBody, ['response_headers' => ['link' => \sprintf(
                    '<https://api.github.com/repos/owner/repo/pulls?state=all&per_page=100&page=%d>; rel="prev", <https://api.github.com/repos/owner/repo/pulls?state=all&per_page=100&page=1>; rel="first"',
                    $pageNumber - 1,
                )]]);
            }

            return new MockResponse($pageBody, ['response_headers' => ['link' => \sprintf(
                '<https://api.github.com/repos/owner/repo/pulls?state=all&per_page=100&page=%d>; rel="last", <https://api.github.com/repos/owner/repo/pulls?state=all&per_page=100&page=%d>; rel="next"',
                $lastPageNumber,
                $pageNumber + 1,
            )]]);
        });

        return new PullsFetcher(ScopingHttpClient::forBaseUri($mockHttpClient, 'https://api.github.com/'), new HttpHeaderParser(), 3600);
    }

    public function testFetchYieldsOnlyMergedPullsWithAllFields(): void
    {
        $requests = [];
        $fetcher = $this->makeFetcher(
            $requests,
            static fn (): string => json_encode([
                self::mergedPull(111, 'alice', 'MEMBER', 'Adds a feature'),
                [...self::mergedPull(222, 'bob', 'MEMBER', 'x'), 'merged_at' => null],
                ['number' => 333, 'merged_at' => '2024-01-01T00:00:00Z'],
            ], \JSON_THROW_ON_ERROR),
        );

        $pullRequests = iterator_to_array($fetcher->fetch());

        self::assertSame([111 => [
            'id' => 111,
            'author' => 'alice',
            'authorAssociation' => 'MEMBER',
            'description' => 'Adds a feature',
        ]], $pullRequests);

        self::assertCount(1, $requests);
        self::assertStringContainsString('state=all', $requests[0]);
        self::assertStringContainsString('per_page=100', $requests[0]);
    }

    public function testFetchFollowsNextLinkUntilLastPageWithoutHeadRequest(): void
    {
        $requests = [];
        $fetcher = $this->makeFetcher(
            $requests,
            static fn (int $pageNumber): string => json_encode([
                self::mergedPull(1 === $pageNumber ? 111 : 444, 'carol', 'MEMBER', 'fix'),
            ], \JSON_THROW_ON_ERROR),
            lastPageNumber: 2,
        );

        $pullRequests = iterator_to_array($fetcher->fetch());

        self::assertSame([111, 444], array_keys($pullRequests));

        self::assertCount(2, $requests);
        self::assertMatchesRegularExpression('#^GET https://api\.github\.com/repos/[^/]+/[^/]+/pulls\?state=all&per_page=100$#', $requests[0]);
        self::assertSame('GET https://api.github.com/repos/owner/repo/pulls?state=all&per_page=100&page=2', $requests[1]);
    }

    public function testFetchUsesDefaultsWhenFieldsAreMissing(): void
    {
        $requests = [];
        $fetcher = $this->makeFetcher(
            $requests,
            static fn (): string => json_encode([
                ['url' => 'https://x/pulls/1', 'number' => 1, 'merged_at' => '2024-01-01T00:00:00Z'],
            ], \JSON_THROW_ON_ERROR),
        );

        $pullRequests = iterator_to_array($fetcher->fetch());

        self::assertSame('!!NOT PROVIDED!!', $pullRequests[1]['author']);
        self::assertSame('!!NOT PROVIDED!!', $pullRequests[1]['authorAssociation']);
        self::assertSame('!!NOT PROVIDED!!', $pullRequests[1]['description']);
    }

    public function testFetchRethrowsHttpExceptions(): void
    {
        $requests = [];
        $fetcher = $this->makeFetcher($requests, static fn (): string => throw new ClientException(new MockResponse('', ['http_code' => 500])));

        $this->expectException(HttpExceptionInterface::class);

        iterator_to_array($fetcher->fetch());
    }
}
