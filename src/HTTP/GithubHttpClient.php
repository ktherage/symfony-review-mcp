<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\HTTP;

use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

final readonly class GithubHttpClient implements HttpClientInterface, ResetInterface
{
    private ScopingHttpClient $scopedClient;

    public function __construct(
        private HttpClientInterface $client,
        private ?string $githubToken = null,
    ) {
        $additionalHeaders = [];
        if (null !== $githubToken && '' !== $githubToken) {
            $additionalHeaders['Authorization'] = \sprintf('Bearer %s', $githubToken);
        }

        $this->scopedClient = ScopingHttpClient::forBaseUri($client, 'https://api.github.com/', [
            'headers' => [
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2026-03-10',
                ...$additionalHeaders,
            ],
        ]);
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->scopedClient->request($method, $url, $options);
    }

    #[\Override]
    public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->scopedClient->stream($responses, $timeout);
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function withOptions(array $options): static
    {
        return new self($this->client->withOptions($options), $this->githubToken);
    }

    #[\Override]
    public function reset(): void
    {
        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }

        $this->scopedClient->reset();
    }
}
