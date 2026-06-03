<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\HTTP;

use Ktherage\SymfonyReviewMcp\HTTP\LoggedHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

final class LoggedHttpClientTest extends TestCase
{
    private MockResponse $response;

    private MockHttpClient $inner;

    private LoggerInterface $logger;

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $records = [];

    private LoggedHttpClient $client;

    protected function setUp(): void
    {
        $this->response = new MockResponse('{"ok": true}', ['http_code' => 200, 'total_time' => 1.234]);
        $this->inner = new MockHttpClient($this->response);

        $this->logger = $this->createStub(LoggerInterface::class);
        $this->logger->method('info')->willReturnCallback(function (string $message, array $context = []): void {
            /** @var array<string, mixed> $normalizedContext */
            $normalizedContext = $context;
            $this->records[] = ['level' => 'info', 'message' => $message, 'context' => $normalizedContext];
        });
        $this->logger->method('error')->willReturnCallback(function (string $message, array $context = []): void {
            /** @var array<string, mixed> $normalizedContext */
            $normalizedContext = $context;
            $this->records[] = ['level' => 'error', 'message' => $message, 'context' => $normalizedContext];
        });

        $this->client = new LoggedHttpClient($this->inner, $this->logger);
    }

    public function testRequestLogsStartAndCompletionAndReturnsResponse(): void
    {
        $inner = $this->createStub(HttpClientInterface::class);
        $inner->method('request')->willReturn($this->response);

        $loggedClient = new LoggedHttpClient($inner, $this->logger);
        $result = $loggedClient->request('GET', 'https://example.com/pulls');

        self::assertSame($this->response, $result);
        self::assertCount(2, $this->records);
        self::assertSame('HTTP request started', $this->records[0]['message']);
        self::assertSame('GET', $this->records[0]['context']['method']);
        self::assertSame('https://example.com/pulls', $this->records[0]['context']['url']);

        self::assertSame('HTTP request completed', $this->records[1]['message']);
        self::assertSame(200, $this->records[1]['context']['http_code']);
        self::assertSame(1.234, $this->records[1]['context']['total_time']);
    }

    public function testRequestForwardsOptionsToInnerClient(): void
    {
        /** @var array{method: string, url: string, options: array{headers: array<string, string>}}|null $captured */
        $captured = null;
        $inner = $this->createStub(HttpClientInterface::class);
        $inner->method('request')->willReturnCallback(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
            /** @var array{headers: array<string, string>} $options */
            $captured = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('[]', ['http_code' => 200]);
        });

        $loggedClient = new LoggedHttpClient($inner, $this->logger);
        $loggedClient->request('POST', 'https://example.com/things', ['headers' => ['X-Foo' => 'bar']]);

        self::assertNotNull($captured);
        self::assertSame('POST', $captured['method']);
        self::assertSame('https://example.com/things', $captured['url']);
        self::assertSame('bar', $captured['options']['headers']['X-Foo']);
    }

    public function testRequestLogsFailureAndRethrows(): void
    {
        $this->inner->setResponseFactory(static fn (): MockResponse => throw new TransportException('boom'));

        $this->expectException(ExceptionInterface::class);
        $this->expectExceptionMessage('boom');

        try {
            $this->client->request('GET', 'https://example.com/fail');
        } finally {
            self::assertCount(2, $this->records);
            $errorRecord = $this->records[1];
            self::assertSame('error', $errorRecord['level']);
            self::assertSame('HTTP request failed', $errorRecord['message']);
            self::assertSame('boom', $errorRecord['context']['error']);
            self::assertSame('https://example.com/fail', $errorRecord['context']['url']);
        }
    }

    public function testStreamDelegatesToInnerClient(): void
    {
        $stream = $this->createStub(ResponseStreamInterface::class);

        $wrappedInner = $this->createStub(HttpClientInterface::class);
        $wrappedInner->method('stream')->willReturn($stream);

        $loggedClient = new LoggedHttpClient($wrappedInner, $this->createStub(LoggerInterface::class));

        self::assertSame($stream, $loggedClient->stream([$this->response]));
    }

    public function testWithOptionsReturnsNewInstanceWrappingScopedInnerClient(): void
    {
        $loggedClient = new LoggedHttpClient(new MockHttpClient(), $this->logger);

        $scoped = $loggedClient->withOptions(['base_uri' => 'https://example.com']);

        self::assertNotSame($loggedClient, $scoped);
        self::assertNotSame($loggedClient, $this->getInnerClient($scoped));
        self::assertInstanceOf(MockHttpClient::class, $this->getInnerClient($scoped));
    }

    public function testResetDelegatesWhenInnerSupportsReset(): void
    {
        $inner = $this->createMockForIntersectionOfInterfaces([HttpClientInterface::class, ResetInterface::class]);
        $inner->expects(self::once())->method('reset');

        $loggedClient = new LoggedHttpClient($inner, $this->createStub(LoggerInterface::class));
        $loggedClient->reset();
    }

    public function testResetIsNoOpWhenInnerDoesNotSupportReset(): void
    {
        $this->client->reset();

        $response = $this->client->request('GET', 'https://example.com/pulls');
        self::assertSame('{"ok": true}', $response->getContent());
    }

    private function getInnerClient(LoggedHttpClient $client): HttpClientInterface
    {
        $reflection = new \ReflectionProperty(LoggedHttpClient::class, 'client');
        $inner = $reflection->getValue($client);
        \assert($inner instanceof HttpClientInterface);

        return $inner;
    }
}
