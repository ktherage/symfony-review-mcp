<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\HTTP;

use Ktherage\SymfonyReviewMcp\HTTP\GithubHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

final class GithubHttpClientTest extends TestCase
{
    private function makeClientAndCapture(callable $capture, ?string $token = null): GithubHttpClient
    {
        $inner = new MockHttpClient(static function (string $method, string $url, array $options) use ($capture): MockResponse {
            $capture(['method' => $method, 'url' => $url, 'options' => $options]);

            return new MockResponse('[]', ['http_code' => 200]);
        });

        return new GithubHttpClient($inner, $token);
    }

    public function testRequestAddsBaseUriAndDefaultHeaders(): void
    {
        $captured = null;
        $client = $this->makeClientAndCapture(static function (array $request) use (&$captured): void {
            /** @var array{method: string, url: string, options: array{normalized_headers: array<string, list<string>>}} $captured */
            $captured = $request;
        });

        $client->request('GET', '/repos/symfony/symfony/pulls');

        self::assertNotNull($captured);
        self::assertSame('GET', $captured['method']);
        self::assertSame('https://api.github.com/repos/symfony/symfony/pulls', $captured['url']);
        self::assertSame('Accept: application/vnd.github+json', $captured['options']['normalized_headers']['accept'][0]);
        self::assertSame('X-GitHub-Api-Version: 2026-03-10', $captured['options']['normalized_headers']['x-github-api-version'][0]);
        self::assertArrayNotHasKey('authorization', $captured['options']['normalized_headers']);
    }

    public function testRequestAddsBearerAuthorizationHeaderWhenTokenProvided(): void
    {
        $captured = null;
        $client = $this->makeClientAndCapture(static function (array $request) use (&$captured): void {
            /** @var array{method: string, url: string, options: array{normalized_headers: array<string, list<string>>}} $captured */
            $captured = $request;
        }, 'ghp_123456');

        $client->request('GET', '/repos/symfony/symfony');

        self::assertNotNull($captured);
        self::assertSame('Authorization: Bearer ghp_123456', $captured['options']['normalized_headers']['authorization'][0]);
    }

    public function testRequestDoesNotAddAuthorizationHeaderWithoutToken(): void
    {
        $captured = null;
        $client = $this->makeClientAndCapture(static function (array $request) use (&$captured): void {
            /** @var array{method: string, url: string, options: array{normalized_headers: array<string, list<string>>}} $captured */
            $captured = $request;
        }, '');

        $client->request('GET', '/repos/symfony/symfony');

        self::assertNotNull($captured);
        self::assertArrayNotHasKey('authorization', $captured['options']['normalized_headers']);
    }

    public function testStreamDelegatesToScopedClient(): void
    {
        $stream = $this->createStub(ResponseStreamInterface::class);
        $inner = $this->createMock(HttpClientInterface::class);
        $inner->expects(self::once())->method('stream')->willReturn($stream);

        $client = new GithubHttpClient($inner, 'token');
        $result = $client->stream([$this->createStub(ResponseInterface::class)]);

        self::assertSame($stream, $result);
    }

    public function testWithOptionsReturnsNewInstancePreservingToken(): void
    {
        $captured = null;
        $client = $this->makeClientAndCapture(static function (array $request) use (&$captured): void {
            /** @var array{method: string, url: string, options: array{normalized_headers: array<string, list<string>>}} $captured */
            $captured = $request;
        }, 'ghp_secret');

        $scoped = $client->withOptions(['timeout' => 5]);

        self::assertNotSame($client, $scoped);

        $scoped->request('GET', '/repos/symfony/symfony');
        self::assertNotNull($captured);
        self::assertSame('Authorization: Bearer ghp_secret', $captured['options']['normalized_headers']['authorization'][0]);
    }

    public function testResetDelegatesWhenInnerSupportsReset(): void
    {
        $inner = $this->createMockForIntersectionOfInterfaces([HttpClientInterface::class, ResetInterface::class]);
        $inner->expects(self::exactly(2))->method('reset');

        $client = new GithubHttpClient($inner);
        $client->reset();
    }

    public function testResetIsNoOpWhenInnerDoesNotSupportReset(): void
    {
        $client = $this->makeClientAndCapture(static function (array $request): void {});
        $client->reset();

        $response = $client->request('GET', '/repos/symfony/symfony');
        self::assertSame(200, $response->getStatusCode());
    }
}
