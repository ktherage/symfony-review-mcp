<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\HTTP;

final readonly class CacheTtlResolver
{
    /**
     * @param array<string, int> $rules regex matched against "METHOD url" => TTL in seconds (0 = no cache)
     */
    public function __construct(
        private array $rules = [],
    ) {
    }

    /**
     * First matching rule wins. Null means no rule matched: the cache adapter default lifetime applies.
     */
    public function resolve(string $method, string $url): ?int
    {
        $httpCall = $method.' '.$url;

        return array_find($this->rules, static fn (int $ttl, string $regex): bool => 1 === preg_match($regex, $httpCall));
    }
}
