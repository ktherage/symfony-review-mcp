<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\HTTP;

use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

final readonly class CachedHttpClient implements HttpClientInterface, ResetInterface
{
    /**
     * @param list<string> $blacklistedPatterns
     */
    public function __construct(
        private HttpClientInterface $client,
        private FilesystemAdapter $cache,
        private LoggerInterface $logger,
        private array $blacklistedPatterns = [],
    ) {
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $pattern = array_map(static fn (string $pattern): string => preg_quote($pattern, '#'), $this->blacklistedPatterns)
            |> (static fn ($x): string => implode('|', $x))
            |> (static fn (string $x): string => \sprintf('#^%s$#', $x))
        ;
        $httpCall = $method.' '.$url;
        if (preg_match($pattern, $httpCall, $matches)) {
            $this->logger->debug('{httpCall} has matched the blacklisted pattern {pattern}. Cache skipped.', [
                'httpCall' => $httpCall,
                'pattern' => $pattern,
                'matches' => $matches,
            ]);

            return $this->client->request($method, $url, $options);
        }

        $this->logger->debug('URL has not match the blacklisted pattern. Continuing with cache.');

        $key = md5($method.$url);
        $this->logger->debug('Retrieving cache key : {key}.', [
            'key' => $key,
        ]);

        $cacheItem = $this->cache->getItem($key);
        if ($cacheItem->isHit()) {
            $this->logger->debug('Cache key {key} found.', [
                'key' => $key,
            ]);

            /** @var CachedResponse $response */
            $response = $cacheItem->get();

            return $response;
        }

        $this->logger->debug('Cache key {key} not found or expired for {method} {url} and {options}. Requesting...', [
            'key' => $key,
            'method' => $method,
            'url' => $url,
            'options' => $options,
        ]);

        $response = new CachedResponse($this->client->request($method, $url, $options));

        $this->logger->debug("Storing Response to cache with key {$key}.", ['key' => $key]);

        $cacheItem->set($response);
        $saved = $this->cache->save($cacheItem);

        $this->logger->debug("Response stored to cache with key {$key}: {result}.", [
            'key' => $key,
            'result' => $saved ? 'success' : 'FAILED',
        ]);

        return $response;
    }

    #[\Override]
    public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
    {
        $this->logger->debug('Cache not handled for streams.');

        return $this->client->stream($responses, $timeout);
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function withOptions(array $options): static
    {
        return new self($this->client->withOptions($options), $this->cache, $this->logger, $this->blacklistedPatterns);
    }

    #[\Override]
    public function reset(): void
    {
        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }
}
