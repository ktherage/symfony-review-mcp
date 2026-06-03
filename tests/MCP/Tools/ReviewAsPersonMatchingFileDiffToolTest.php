<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\MCP\Tools;

use Ktherage\SymfonyReviewMcp\MCP\Tools\ReviewAsPersonMatchingFileDiffTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\RetrieverInterface;

final class ReviewAsPersonMatchingFileDiffToolTest extends TestCase
{
    /**
     * @param iterable<VectorDocument> $documents
     */
    private function makeTool(iterable $documents): ReviewAsPersonMatchingFileDiffTool
    {
        $retriever = $this->createStub(RetrieverInterface::class);
        $retriever->method('retrieve')->willReturnCallback(static fn (string $query, array $options): iterable => $documents);

        return new ReviewAsPersonMatchingFileDiffTool($retriever, new NullLogger());
    }

    private function document(int $id, ?string $content): VectorDocument
    {
        return new VectorDocument($id, new Vector([0.1, 0.2]), new Metadata(null === $content ? [] : ['content' => $content]));
    }

    public function testInvokeJoinsRetrievedContents(): void
    {
        $tool = $this->makeTool([
            $this->document(1, 'First review'),
            $this->document(2, 'Second review'),
        ]);

        $result = $tool->__invoke('dunglas', 'src/Kernel.php', '@@ -1 +1 @@', 2);

        self::assertSame("First review\n\n---\n\nSecond review", $result);
    }

    public function testInvokeReturnsNoReviewsFoundWhenRetrievalIsEmpty(): void
    {
        $tool = $this->makeTool([]);

        self::assertSame('No reviews found.', $tool->__invoke('dunglas', 'src/Kernel.php', 'diff', 5));
    }

    public function testInvokeSkipsDocumentsMissingContentMetadata(): void
    {
        $tool = $this->makeTool([
            $this->document(1, null),
            $this->document(2, 'Kept review'),
        ]);

        $result = $tool->__invoke('dunglas', 'src/Kernel.php', 'diff', 5);

        self::assertSame('Kept review', $result);
    }

    public function testInvokeReturnsNoReviewsWhenEveryDocumentLacksContent(): void
    {
        $tool = $this->makeTool([$this->document(1, null)]);

        self::assertSame('No reviews found.', $tool->__invoke('dunglas', 'src/Kernel.php', 'diff', 5));
    }

    public function testInvokeReturnsErrorWhenRetrievalThrows(): void
    {
        $retriever = $this->createStub(RetrieverInterface::class);
        $retriever->method('retrieve')->willThrowException(new \RuntimeException('boom'));
        $tool = new ReviewAsPersonMatchingFileDiffTool($retriever, new NullLogger());

        $result = $tool->__invoke('dunglas', 'src/Kernel.php', 'diff', 5);

        self::assertSame('Error retrieving reviews: boom', $result);
    }

    public function testInvokeBuildsQueryWithPseudonymAndPassesLimit(): void
    {
        /** @var array{query: string, options: array<string, mixed>} $captured */
        $captured = [];
        $retriever = $this->createStub(RetrieverInterface::class);
        $retriever->method('retrieve')->willReturnCallback(static function (string $query, array $options) use (&$captured): iterable {
            $captured = ['query' => $query, 'options' => $options];

            return [];
        });
        $tool = new ReviewAsPersonMatchingFileDiffTool($retriever, new NullLogger());

        $tool->__invoke('dunglas', 'src/Kernel.php', '@@ -1 +1 @@', 3);

        self::assertStringContainsString('reviewer: dunglas', $captured['query']);
        self::assertStringContainsString('file: src/Kernel.php', $captured['query']);
        self::assertStringContainsString('diff:', $captured['query']);
        self::assertStringContainsString('@@ -1 +1 @@', $captured['query']);
        self::assertSame(['limit' => 3], $captured['options']);
    }
}
