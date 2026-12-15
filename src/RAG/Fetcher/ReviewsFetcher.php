<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\RAG\Fetcher;

use Symfony\Component\HttpClient\CachePolicy;
use Symfony\Component\WebLink\HttpHeaderParser;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ReviewsFetcher
{
    public function __construct(
        private HttpClientInterface $client,
        private HttpHeaderParser $linkParser,
        private int $cacheTtl,
    ) {
    }

    /**
     * @return \Generator<int|string, array{
     *    "id": int|string,
     *    "reviewer": string,
     *    "reviewerAssociation": string,
     *    "file": string,
     *    "diff": string,
     *    "comment": string,
     *    "replyTo": int|string,
     *    "reactions": array{
     *         "+1": int,
     *         "-1": int,
     *         "laugh": int,
     *         "hooray": int,
     *         "confused": int,
     *         "heart": int,
     *         "rocket": int,
     *         "eyes": int
     *    },
     *    "replies": array<int, array<string, mixed>>
     * }>
     */
    public function fetch(int|string $pullId): \Generator
    {
        $url = "/repos/symfony/symfony/pulls/$pullId/comments";
        $options = [
            'query' => ['per_page' => 100],
            'headers' => [
                'Accept' => 'application/vnd.github+json',
            ],
            'extra' => ['cache_policy' => function (CachePolicy $policy, int $statusCode): void {
                if (200 === $statusCode) {
                    $policy->expiresAfter($this->cacheTtl);
                }
            }],
        ];
        $comments = [];

        // A reply can land on a later page than its parent.
        do {
            $response = $this->client->request('GET', $url, $options);
            /** @var list<array<string, mixed>> $pageComments */
            $pageComments = $response->toArray();
            $comments = [...$comments, ...$pageComments];
            $url = $this->nextPageUrl($response->getHeaders()['link'] ?? []);
        } while (null !== $url);

        return $this->buildReviews($comments);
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

    /**
     * @param list<array<string, mixed>> $comments
     *
     * @return \Generator<int|string, array{
     *     "id": int|string,
     *     "reviewer": string,
     *     "reviewerAssociation": string,
     *     "file": string,
     *     "diff": string,
     *     "comment": string,
     *     "replyTo": int|string,
     *     "reactions": array{
     *          "+1": int,
     *          "-1": int,
     *          "laugh": int,
     *          "hooray": int,
     *          "confused": int,
     *          "heart": int,
     *          "rocket": int,
     *          "eyes": int
     *     },
     *     "replies": array<int, array<string, mixed>>
     * }>
     */
    private function buildReviews(iterable $comments): \Generator
    {
        $reviews = [];

        /** @var array<int|string, array<int, array<string, mixed>>> $repliesTempPool */
        $repliesTempPool = [];

        /** @var array<string, scalar> $comment */
        foreach ($comments as $comment) {
            /** @var array<int|string, int> $reactions */
            $reactions = $comment['reactions'] ?? [];
            $id = (int) ($comment['id'] ?? throw new \RuntimeException('Missing review id'));

            /** @var int|string $inReplyTo */
            $inReplyTo = $comment['in_reply_to_id'] ?? '';

            /** @var array<string, scalar> $user */
            $user = $comment['user'] ?? [];

            $review = [
                'id' => $id,
                'reviewer' => (string) ($user['login'] ?? '!!NOT PROVIDED!!'),
                'reviewerAssociation' => (string) ($comment['author_association'] ?? '!!NOT PROVIDED!!'),
                'file' => (string) ($comment['path'] ?? '!!NOT PROVIDED!!'),
                'diff' => (string) ($comment['diff_hunk'] ?? '!!NOT PROVIDED!!'),
                'comment' => (string) ($comment['body'] ?? '!!NOT PROVIDED!!'),
                'replyTo' => $inReplyTo,
                'reactions' => [
                    '+1' => $reactions['+1'] ?? 0,
                    '-1' => $reactions['-1'] ?? 0,
                    'laugh' => $reactions['laugh'] ?? 0,
                    'hooray' => $reactions['hooray'] ?? 0,
                    'confused' => $reactions['confused'] ?? 0,
                    'heart' => $reactions['heart'] ?? 0,
                    'rocket' => $reactions['rocket'] ?? 0,
                    'eyes' => $reactions['eyes'] ?? 0,
                ],
                'replies' => $repliesTempPool[$id] ?? [],
            ];
            unset($repliesTempPool[$id]);

            $reviews[$id] = $review;

            if ('' !== $inReplyTo) {
                if (!isset($reviews[$inReplyTo])) {
                    $repliesTempPool[$inReplyTo][] = $review;
                } else {
                    $reviews[$inReplyTo]['replies'][] = $review;
                }

                unset($reviews[$id]);
            }
        }

        yield from $reviews;
    }
}
