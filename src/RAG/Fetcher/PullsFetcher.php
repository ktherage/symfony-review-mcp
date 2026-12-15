<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\RAG\Fetcher;

use Symfony\Component\HttpClient\CachePolicy;
use Symfony\Component\WebLink\HttpHeaderParser;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class PullsFetcher
{
    public function __construct(
        private HttpClientInterface $client,
        private HttpHeaderParser $linkParser,
        private int $cacheTtl,
    ) {
    }

    /**
     * @return \Generator<int|string, array{"id": int|string, "author": string, "authorAssociation": string, "description": string}> Generator of pulls links
     */
    public function fetch(): \Generator
    {
        $url = '/repos/symfony/symfony/pulls';
        $options = [
            'query' => [
                'state' => 'all',
                'per_page' => 100,
            ],
            'extra' => ['cache_policy' => function (CachePolicy $policy, int $statusCode): void {
                if (200 === $statusCode) {
                    $policy->expiresAfter($this->cacheTtl);
                }
            }],
        ];

        do {
            $response = $this->client->request('GET', $url, $options);
            /** @var list<array<string, mixed>> $pullRequests */
            $pullRequests = $response->toArray();
            $url = $this->nextPageUrl($response->getHeaders()['link'] ?? []);

            /** @var array<string, scalar> $pullRequest */
            foreach ($pullRequests as $pullRequest) {
                if (!isset($pullRequest['url'])) {
                    continue;
                }

                if (null === ($pullRequest['merged_at'] ?? null)) {
                    continue;
                }

                /** @var array<string, scalar> $user */
                $user = $pullRequest['user'] ?? [];
                $id = (int) $pullRequest['number'];

                yield $id => [
                    'id' => $id,
                    'author' => (string) ($user['login'] ?? '!!NOT PROVIDED!!'),
                    'authorAssociation' => (string) ($pullRequest['author_association'] ?? '!!NOT PROVIDED!!'),
                    'description' => (string) ($pullRequest['body'] ?? '!!NOT PROVIDED!!'),
                ];
            }
        } while (null !== $url);
    }

    /**
     * @param list<string> $linkHeaders
     */
    private function nextPageUrl(array $linkHeaders): ?string
    {
        foreach ($this->linkParser->parse($linkHeaders)->getLinksByRel('next') as $link) {
            return $link->getHref();
        }

        return null;
    }
}
