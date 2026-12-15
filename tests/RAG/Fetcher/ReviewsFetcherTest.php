<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\RAG\Fetcher;

use Ktherage\SymfonyReviewMcp\RAG\Fetcher\ReviewsFetcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\WebLink\HttpHeaderParser;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

final class ReviewsFetcherTest extends TestCase
{
    private const array EMPTY_REACTIONS = ['+1' => 0, '-1' => 0, 'laugh' => 0, 'hooray' => 0, 'confused' => 0, 'heart' => 0, 'rocket' => 0, 'eyes' => 0];

    /**
     * @param list<array<string, mixed>> $comments
     */
    private function makeFetcher(array $comments): ReviewsFetcher
    {
        return new ReviewsFetcher(new MockHttpClient(new MockResponse(json_encode($comments, \JSON_THROW_ON_ERROR))), new HttpHeaderParser(), 3600);
    }

    public function testFetchMapsReviewFields(): void
    {
        $fetcher = $this->makeFetcher([
            [
                'id' => 42,
                'user' => ['login' => 'alice'],
                'author_association' => 'MEMBER',
                'path' => 'src/Kernel.php',
                'diff_hunk' => '@@ -1 +1 @@',
                'body' => 'Please use readonly.',
                'reactions' => ['+1' => 3, 'heart' => 1],
            ],
        ]);

        $reviews = iterator_to_array($fetcher->fetch(123));

        self::assertSame([
            42 => [
                'id' => 42,
                'reviewer' => 'alice',
                'reviewerAssociation' => 'MEMBER',
                'file' => 'src/Kernel.php',
                'diff' => '@@ -1 +1 @@',
                'comment' => 'Please use readonly.',
                'replyTo' => '',
                'reactions' => ['+1' => 3, '-1' => 0, 'laugh' => 0, 'hooray' => 0, 'confused' => 0, 'heart' => 1, 'rocket' => 0, 'eyes' => 0],
                'replies' => [],
            ],
        ], $reviews);
    }

    public function testFetchUsesDefaultsWhenFieldsAreMissing(): void
    {
        $fetcher = $this->makeFetcher([
            ['id' => 7],
        ]);

        $reviews = iterator_to_array($fetcher->fetch(123));

        self::assertSame('!!NOT PROVIDED!!', $reviews[7]['reviewer']);
        self::assertSame('!!NOT PROVIDED!!', $reviews[7]['reviewerAssociation']);
        self::assertSame('!!NOT PROVIDED!!', $reviews[7]['file']);
        self::assertSame('!!NOT PROVIDED!!', $reviews[7]['diff']);
        self::assertSame('!!NOT PROVIDED!!', $reviews[7]['comment']);
        self::assertSame('', $reviews[7]['replyTo']);
        self::assertSame(self::EMPTY_REACTIONS, $reviews[7]['reactions']);
    }

    public function testFetchAttachesRepliesToParentReview(): void
    {
        $fetcher = $this->makeFetcher([
            ['id' => 1, 'user' => ['login' => 'parent'], 'body' => 'main comment'],
            ['id' => 2, 'in_reply_to_id' => 1, 'user' => ['login' => 'child'], 'body' => 'a reply'],
        ]);

        $reviews = iterator_to_array($fetcher->fetch(123));

        self::assertSame([1], array_keys($reviews));
        self::assertSame('parent', $reviews[1]['reviewer']);
        self::assertSame([[
            'id' => 2,
            'reviewer' => 'child',
            'reviewerAssociation' => '!!NOT PROVIDED!!',
            'file' => '!!NOT PROVIDED!!',
            'diff' => '!!NOT PROVIDED!!',
            'comment' => 'a reply',
            'replyTo' => 1,
            'reactions' => self::EMPTY_REACTIONS,
            'replies' => [],
        ]], $reviews[1]['replies']);
    }

    public function testFetchHandlesReplyAppearingBeforeParent(): void
    {
        $fetcher = $this->makeFetcher([
            ['id' => 2, 'in_reply_to_id' => 1, 'user' => ['login' => 'child'], 'body' => 'early reply'],
            ['id' => 1, 'user' => ['login' => 'parent'], 'body' => 'main comment'],
        ]);

        $reviews = iterator_to_array($fetcher->fetch(123));

        self::assertSame([1], array_keys($reviews));
        $replies = $reviews[1]['replies'] ?? [];
        /** @var array<string, mixed> $firstReply */
        $firstReply = $replies[0] ?? [];
        self::assertSame('early reply', $firstReply['comment']);
        self::assertSame(1, $firstReply['replyTo']);
    }

    public function testFetchFollowsNextLinkAndAttachesReplyFromLaterPage(): void
    {
        $requestedUrls = [];
        $mockHttpClient = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrls): MockResponse {
            $requestedUrls[] = $url;

            if (!str_contains($url, 'page=2')) {
                return new MockResponse(
                    json_encode([['id' => 1, 'user' => ['login' => 'alice'], 'body' => 'main comment']], \JSON_THROW_ON_ERROR),
                    ['response_headers' => ['link' => '<https://api.github.com/repos/owner/repo/pulls/123/comments?per_page=100&page=3>; rel="last", <https://api.github.com/repos/owner/repo/pulls/123/comments?per_page=100&page=2>; rel="next"']],
                );
            }

            return new MockResponse(json_encode([['id' => 2, 'in_reply_to_id' => 1, 'user' => ['login' => 'bob'], 'body' => 'late reply']], \JSON_THROW_ON_ERROR));
        }, 'https://api.github.com');

        $reviews = iterator_to_array((new ReviewsFetcher($mockHttpClient, new HttpHeaderParser(), 3600))->fetch(123));

        self::assertCount(2, $requestedUrls);
        self::assertMatchesRegularExpression('#^https://api\.github\.com/repos/[^/]+/[^/]+/pulls/123/comments\?per_page=100$#', $requestedUrls[0]);
        self::assertSame('https://api.github.com/repos/owner/repo/pulls/123/comments?per_page=100&page=2', $requestedUrls[1]);
        self::assertSame([1], array_keys($reviews));
        $replies = $reviews[1]['replies'] ?? [];
        /** @var array<string, mixed> $firstReply */
        $firstReply = $replies[0] ?? [];
        self::assertSame('late reply', $firstReply['comment']);
        self::assertSame(1, $firstReply['replyTo']);
    }

    public function testFetchThrowsWhenIdIsMissing(): void
    {
        $fetcher = $this->makeFetcher([
            ['user' => ['login' => 'anonymous']],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing review id');

        iterator_to_array($fetcher->fetch(123));
    }

    public function testFetchRethrowsHttpExceptions(): void
    {
        $mockHttpClient = new MockHttpClient(static fn (): MockResponse => throw new ClientException(new MockResponse('', ['http_code' => 500])));
        $fetcher = new ReviewsFetcher($mockHttpClient, new HttpHeaderParser(), 3600);

        $this->expectException(HttpExceptionInterface::class);

        iterator_to_array($fetcher->fetch(123));
    }
}
