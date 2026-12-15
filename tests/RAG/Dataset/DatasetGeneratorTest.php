<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\RAG\Dataset;

use Ktherage\SymfonyReviewMcp\RAG\Builder;
use Ktherage\SymfonyReviewMcp\RAG\Dataset\DatasetGenerator;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\PullsFetcher;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\ReviewsFetcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\WebLink\HttpHeaderParser;

final class DatasetGeneratorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sr-mcp-dataset-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testGenerateWritesPullAndReviewsToFile(): void
    {
        $generator = $this->makeGenerator();

        $generator->generate();

        $content = file_get_contents($this->directory.'/pull-123.txt');
        self::assertIsString($content);
        self::assertStringContainsString('[PULL_REQUEST]', $content);
        self::assertStringContainsString('id: 123', $content);
        self::assertStringContainsString('author: kevthe', $content);
        self::assertStringContainsString('author_association: MEMBER', $content);
        self::assertStringContainsString('[REVIEWS]', $content);
        self::assertStringContainsString('[REVIEW_42]', $content);
        self::assertStringContainsString('reviewer: dunglas', $content);
        self::assertStringContainsString('reviewer_association: MEMBER', $content);
        self::assertStringContainsString('file: src/Kernel.php', $content);
        self::assertStringContainsString('reactions:', $content);
        self::assertStringContainsString('+1: 3', $content);
    }

    public function testGenerateSkipsPullWhenFileAlreadyExists(): void
    {
        file_put_contents($this->directory.'/pull-123.txt', 'sentinel');

        $this->makeGenerator()->generate();

        self::assertSame('sentinel', file_get_contents($this->directory.'/pull-123.txt'));
    }

    public function testGenerateSkipsPullAlreadyFlaggedAsRagged(): void
    {
        file_put_contents($this->directory.'/'.Builder::RAGGED_PREFIX.'pull-123.txt', 'ragged');

        $this->makeGenerator()->generate();

        self::assertFileDoesNotExist($this->directory.'/pull-123.txt');
        self::assertSame('ragged', file_get_contents($this->directory.'/'.Builder::RAGGED_PREFIX.'pull-123.txt'));
    }

    public function testGenerateDoesNotWriteFileWhenPullHasNoReviews(): void
    {
        $generator = $this->makeGenerator([]);

        $generator->generate();

        self::assertFileDoesNotExist($this->directory.'/pull-123.txt');
    }

    /**
     * @param list<array<string, mixed>> $comments
     */
    private function makeGenerator(array $comments = [
        [
            'id' => 42,
            'user' => ['login' => 'dunglas'],
            'author_association' => 'MEMBER',
            'path' => 'src/Kernel.php',
            'diff_hunk' => '@@ -1 +1 @@',
            'body' => 'Please use readonly.',
            'reactions' => ['+1' => 3, 'heart' => 1],
        ],
    ]): DatasetGenerator
    {
        $pull = [
            'url' => 'https://api.github.com/repos/symfony/symfony/pulls/123',
            'number' => 123,
            'merged_at' => '2024-01-01T00:00:00Z',
            'user' => ['login' => 'kevthe'],
            'author_association' => 'MEMBER',
            'body' => 'Add feature',
        ];

        $inner = new MockHttpClient(static function (string $method, string $url) use ($pull, $comments): MockResponse {
            if ('HEAD' === $method) {
                return new MockResponse('', [
                    'http_code' => 200,
                    'response_headers' => [
                        'link' => '<https://api.github.com/repos/symfony/symfony/pulls?page=1>; rel="next", <https://api.github.com/repos/symfony/symfony/pulls?page=1>; rel="last"',
                    ],
                ]);
            }

            if (str_contains($url, '/comments')) {
                return new MockResponse(json_encode($comments, \JSON_THROW_ON_ERROR));
            }

            if (str_contains($url, '/pulls')) {
                return new MockResponse(json_encode([$pull], \JSON_THROW_ON_ERROR));
            }

            throw new \LogicException(\sprintf('Unexpected request: %s %s', $method, $url));
        });

        $githubClient = ScopingHttpClient::forBaseUri($inner, 'https://api.github.com/');

        return new DatasetGenerator(
            new PullsFetcher($githubClient, new HttpHeaderParser(), 3600),
            new ReviewsFetcher($githubClient, new HttpHeaderParser(), 3600),
            new NullLogger(),
            $this->directory,
        );
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $directory.'/'.$entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}
