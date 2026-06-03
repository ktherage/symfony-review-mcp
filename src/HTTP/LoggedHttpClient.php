<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\HTTP;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

final readonly class LoggedHttpClient implements HttpClientInterface, ResetInterface
{
    public function __construct(
        private HttpClientInterface $client,
        private LoggerInterface $logger,
    ) {
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->logger->info('HTTP request started', [
            'method' => $method,
            'url' => $url,
        ]);

        $info = [];
        try {
            $response = $this->client->request($method, $url, $options);

            /** @var array{http_code?: int, total_time?: float} $info */
            $info = $response->getInfo();

            $this->logger->info('HTTP request completed', [
                'http_code' => $info['http_code'] ?? 0,
                'url' => $url,
                'total_time' => $info['total_time'] ?? 0,
            ]);

            return $response;
        } catch (ExceptionInterface $exception) {
            $context = [
                'method' => $method,
                'url' => $url,
                'error' => $exception->getMessage(),
            ];

            $this->logger->error('HTTP request failed', [...$context, ...$info]);

            throw $exception;
        }
    }

    #[\Override]
    public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function withOptions(array $options): static
    {
        return new self($this->client->withOptions($options), $this->logger);
    }

    #[\Override]
    public function reset(): void
    {
        if (method_exists($this->client, 'reset')) {
            $this->client->reset();
        }
    }
}
