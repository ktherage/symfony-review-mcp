<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\RAG\Fetcher;

use Ktherage\SymfonyReviewMcp\HTTP\GithubHttpClient;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\PullsFetcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

final class PullsFetcherTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function mergedPull(int $number, string $login, string $association, string $body): array
    {
        return [
            'url' => "https://api.github.com/repos/symfony/symfony/pulls/$number",
            'number' => $number,
            'merged_at' => '2024-01-01T00:00:00Z',
            'user' => ['login' => $login],
            'author_association' => $association,
            'body' => $body,
        ];
    }

    /**
     * @param list<string>                $requests
     * @param \Closure(int): MockResponse $pageFactory
     */
    private function makeFetcher(array &$requests, callable $pageFactory, int $lastPage = 1): PullsFetcher
    {
        $linkHeader = \sprintf(
            '<https://api.github.com/repos/symfony/symfony/pulls?page=1>; rel="next", <https://api.github.com/repos/symfony/symfony/pulls?page=%d>; rel="last"',
            $lastPage,
        );

        $inner = new MockHttpClient(static function (string $method, string $url) use (&$requests, $pageFactory, $linkHeader): MockResponse {
            $requests[] = $method.' '.$url;

            if ('HEAD' === $method) {
                return new MockResponse('', [
                    'http_code' => 200,
                    'response_headers' => ['link' => $linkHeader],
                ]);
            }

            $page = (int) (preg_match('/[?&]page=(\d+)/', $url, $matches) ? $matches[1] : 1);

            return $pageFactory($page);
        });

        return new PullsFetcher(new GithubHttpClient($inner));
    }

    public function testFetchYieldsOnlyMergedPullsWithAllFields(): void
    {
        $requests = [];
        $fetcher = $this->makeFetcher(
            $requests,
            static fn (): MockResponse => new MockResponse(json_encode([
                self::mergedPull(111, 'fabpot', 'MEMBER', 'Adds a shiny feature'),
                [...self::mergedPull(222, 'dunglas', 'MEMBER', 'x'), 'merged_at' => null],
                ['number' => 333, 'merged_at' => '2024-01-01T00:00:00Z'],
            ], \JSON_THROW_ON_ERROR)),
        );

        $pulls = iterator_to_array($fetcher->fetch());

        self::assertSame([111 => [
            'id' => 111,
            'author' => 'fabpot',
            'authorAssociation' => 'MEMBER',
            'description' => 'Adds a shiny feature',
        ]], $pulls);

        $gets = $this->getRequests($requests);
        self::assertCount(1, $gets);
        self::assertStringContainsString('state=all', $gets[0]);
        self::assertStringContainsString('page=1', $gets[0]);
        self::assertStringContainsString('per_page=100', $gets[0]);
    }

    public function testFetchIteratesOverAllPages(): void
    {
        $requests = [];
        $fetcher = $this->makeFetcher(
            $requests,
            static fn (int $page): MockResponse => new MockResponse(json_encode([
                self::mergedPull(1 === $page ? 111 : 444, 'stof', 'MEMBER', 'fix'),
            ], \JSON_THROW_ON_ERROR)),
            lastPage: 2,
        );

        $pulls = iterator_to_array($fetcher->fetch());

        self::assertSame([111, 444], array_keys($pulls));

        $gets = $this->getRequests($requests);
        self::assertCount(2, $gets);
        self::assertStringContainsString('page=1', $gets[0]);
        self::assertStringContainsString('page=2', $gets[1]);
    }

    public function testFetchUsesDefaultsWhenFieldsAreMissing(): void
    {
        $requests = [];
        $fetcher = $this->makeFetcher(
            $requests,
            static fn (): MockResponse => new MockResponse(json_encode([
                ['url' => 'https://x/pulls/1', 'number' => 1, 'merged_at' => '2024-01-01T00:00:00Z'],
            ], \JSON_THROW_ON_ERROR)),
        );

        $pulls = iterator_to_array($fetcher->fetch());

        self::assertSame('!!NOT PROVIDED!!', $pulls[1]['author']);
        self::assertSame('!!NOT PROVIDED!!', $pulls[1]['authorAssociation']);
        self::assertSame('!!NOT PROVIDED!!', $pulls[1]['description']);
    }

    public function testFetchRethrowsHttpExceptions(): void
    {
        $requests = [];
        $fetcher = $this->makeFetcher($requests, static fn (): MockResponse => throw new ClientException(new MockResponse('', ['http_code' => 500])));

        $this->expectException(HttpExceptionInterface::class);

        iterator_to_array($fetcher->fetch());
    }

    public function testGetPagesCountFallsBackToOneWhenNoLinkHeader(): void
    {
        $inner = new MockHttpClient(static fn (string $method): MockResponse => new MockResponse('HEAD' === $method ? '' : '[]', ['http_code' => 200]));
        $fetcher = new PullsFetcher(new GithubHttpClient($inner));

        $pulls = iterator_to_array($fetcher->fetch());

        self::assertSame([], $pulls);
    }

    public function testFetchRethrowsHttpExceptionsOnHead(): void
    {
        $inner = new MockHttpClient(static fn (string $method): MockResponse => throw new ClientException(new MockResponse('', ['http_code' => 500])));
        $fetcher = new PullsFetcher(new GithubHttpClient($inner));

        $this->expectException(HttpExceptionInterface::class);

        iterator_to_array($fetcher->fetch());
    }

    /**
     * @param list<string> $requests
     *
     * @return list<string>
     */
    private function getRequests(array $requests): array
    {
        return array_values(array_filter($requests, static fn (string $request): bool => str_starts_with($request, 'GET')));
    }
}
