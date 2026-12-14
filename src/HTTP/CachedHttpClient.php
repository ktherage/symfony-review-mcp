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
     * @param array<string, int> $ttlRules regex matched against "METHOD url" => TTL in seconds (0 = no cache); first match wins, no match = adapter default lifetime
     */
    public function __construct(
        private HttpClientInterface $client,
        private FilesystemAdapter $cache,
        private LoggerInterface $logger,
        private array $ttlRules = [],
    ) {
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $httpCall = $method.' '.$url;
        $ttl = null;
        foreach ($this->ttlRules as $regex => $ruleTtl) {
            if (1 === preg_match($regex, $httpCall)) {
                $ttl = $ruleTtl;
                break;
            }
        }

        if (0 === $ttl) {
            $this->logger->debug('{httpCall} matched a TTL 0 rule. Cache skipped.', ['httpCall' => $httpCall]);

            return $this->client->request($method, $url, $options);
        }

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

        // CachedResponse reads the content, which throws on 3xx-5xx: error responses (403/429 rate limit...) are never cached.
        $response = new CachedResponse($this->client->request($method, $url, $options));

        $this->logger->debug("Storing Response to cache with key {$key} (TTL {ttl}).", ['key' => $key, 'ttl' => $ttl ?? 'default']);

        $cacheItem->set($response);
        if (null !== $ttl) {
            $cacheItem->expiresAfter($ttl);
        }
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
        return new self($this->client->withOptions($options), $this->cache, $this->logger, $this->ttlRules);
    }

    #[\Override]
    public function reset(): void
    {
        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }
}
