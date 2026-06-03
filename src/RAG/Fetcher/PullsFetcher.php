<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\RAG\Fetcher;

use Ktherage\SymfonyReviewMcp\HTTP\GithubHttpClient;

final readonly class PullsFetcher
{
    public function __construct(
        private GithubHttpClient $client,
    ) {
    }

    /**
     * @return \Generator<int|string, array{"id": int|string, "author": string, "authorAssociation": string, "description": string}> Generator of pulls links
     */
    public function fetch(): \Generator
    {
        for ($i = 1; $i <= $this->getPagesCount(); ++$i) {
            /** @var list<array<string, mixed>> $response */
            $response = $this->client->request(
                'GET',
                '/repos/symfony/symfony/pulls',
                [
                    'query' => [
                        'state' => 'all',
                        'page' => $i,
                        'per_page' => 100,
                    ],
                ]
            )->toArray();

            /** @var array<string, scalar> $pulls */
            foreach ($response as $pulls) {
                if (!isset($pulls['url'])) {
                    continue;
                }

                if (null === ($pulls['merged_at'] ?? null)) {
                    continue;
                }

                /** @var array<string, scalar> $user */
                $user = $pulls['user'] ?? [];
                $id = (int) $pulls['number'];

                yield $id => [
                    'id' => $id,
                    'author' => (string) ($user['login'] ?? '!!NOT PROVIDED!!'),
                    'authorAssociation' => (string) ($pulls['author_association'] ?? '!!NOT PROVIDED!!'),
                    'description' => (string) ($pulls['body'] ?? '!!NOT PROVIDED!!'),
                ];
            }
        }
    }

    private function getPagesCount(): int
    {
        $response = $this->client->request('HEAD', '/repos/symfony/symfony/pulls', [
            'query' => [
                'state' => 'all',
                'per_page' => 100,
            ],
        ]);
        $headers = $response->getHeaders();
        $linkHeader = $headers['link'][0] ?? '';
        $linkToLastPage = explode(', ', $linkHeader)[1] ?? '';
        preg_match('/[\&|\?]page=(?<page>\d+)/', $linkToLastPage, $matches);

        return (int) ($matches['page'] ?? 1);
    }
}
