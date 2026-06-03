<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\RAG\Fetcher;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ReviewsFetcher
{
    public function __construct(
        private HttpClientInterface $client,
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
        /** @var list<array<string, mixed>> $response */
        $response = $this->client->request(
            'GET',
            "/repos/symfony/symfony/pulls/$pullId/comments",
            [
                'headers' => [
                    'Accept' => 'application/vnd.github+json',
                ],
            ],
        )->toArray();

        return $this->buildReviews($response);
    }

    /**
     * @param list<array<string, mixed>> $response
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
    private function buildReviews(iterable $response): \Generator
    {
        $reviews = [];

        /** @var array<int|string, array<int, array<string, mixed>>> $repliesTempPool */
        $repliesTempPool = [];

        /** @var array<string, scalar> $githubReview */
        foreach ($response as $githubReview) {
            /** @var array<int|string, int> $reactions */
            $reactions = $githubReview['reactions'] ?? [];
            $id = (int) ($githubReview['id'] ?? throw new \RuntimeException('Missing review id'));

            /** @var int|string $inReplyTo */
            $inReplyTo = $githubReview['in_reply_to_id'] ?? '';

            /** @var array<string, scalar> $user */
            $user = $githubReview['user'] ?? [];

            $review = [
                'id' => $id,
                'reviewer' => (string) ($user['login'] ?? '!!NOT PROVIDED!!'),
                'reviewerAssociation' => (string) ($githubReview['author_association'] ?? '!!NOT PROVIDED!!'),
                'file' => (string) ($githubReview['path'] ?? '!!NOT PROVIDED!!'),
                'diff' => (string) ($githubReview['diff_hunk'] ?? '!!NOT PROVIDED!!'),
                'comment' => (string) ($githubReview['body'] ?? '!!NOT PROVIDED!!'),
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
