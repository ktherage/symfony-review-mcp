<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\RAG;

use Ktherage\SymfonyReviewMcp\RAG\Builder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\StoreInterface;

final class BuilderTest extends TestCase
{
    private string $directory;

    /** @var Stub&StoreInterface&ManagedStoreInterface */
    private Stub $store;

    private LoggerInterface $logger;

    /** @var list<VectorDocument> */
    private array $addedDocuments = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sr-mcp-rag-'.uniqid('', true);
        mkdir($this->directory);
        $this->store = self::createStubForIntersectionOfInterfaces([StoreInterface::class, ManagedStoreInterface::class]);
        $this->store->method('add')->willReturnCallback(function (VectorDocument|array $documents): void {
            /** @var VectorDocument|list<VectorDocument> $docs */
            $docs = $documents;
            foreach (\is_array($docs) ? $docs : [$docs] as $document) {
                $this->addedDocuments[] = $document;
            }
        });
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->recursiveRemove($this->directory);
    }

    private function makeBuilder(VectorizerInterface $vectorizer): Builder
    {
        return new Builder($this->store, $vectorizer, $this->logger, $this->directory);
    }

    private function makeVectorizer(int $dimensions): VectorizerInterface
    {
        $vectorizer = $this->createStub(VectorizerInterface::class);
        $vectorizer->method('vectorize')->willReturn(new Vector(array_fill(0, $dimensions, 0.5)));

        return $vectorizer;
    }

    public function testBuildIndexesDocumentsAndMovesThemToRaggedPrefix(): void
    {
        file_put_contents($this->directory.'/pull-42.txt', 'content');

        $this->makeBuilder($this->makeVectorizer(768))->build();

        self::assertCount(1, $this->addedDocuments);
        self::assertSame(42, $this->addedDocuments[0]->getId());
        self::assertSame('content', $this->addedDocuments[0]->getMetadata()['content']);

        self::assertFileDoesNotExist($this->directory.'/pull-42.txt');
        self::assertFileExists($this->directory.'/'.Builder::RAGGED_PREFIX.'pull-42.txt');
    }

    public function testBuildSkipsRaggedDotAndDotDotFiles(): void
    {
        file_put_contents($this->directory.'/'.Builder::RAGGED_PREFIX.'pull-1.txt', 'old');
        file_put_contents($this->directory.'/pull-3.txt', 'fresh');

        $this->makeBuilder($this->makeVectorizer(768))->build();

        self::assertCount(1, $this->addedDocuments);
        self::assertSame(3, $this->addedDocuments[0]->getId());
        self::assertFileExists($this->directory.'/'.Builder::RAGGED_PREFIX.'pull-1.txt');
    }

    public function testBuildRecoversOrphanedProcessingFilesBeforeIndexing(): void
    {
        file_put_contents($this->directory.'/processing_pull-9.txt', 'orphan');

        $this->makeBuilder($this->makeVectorizer(768))->build();

        self::assertCount(1, $this->addedDocuments);
        self::assertSame(9, $this->addedDocuments[0]->getId());
        self::assertFileExists($this->directory.'/'.Builder::RAGGED_PREFIX.'pull-9.txt');
    }

    public function testBuildLogsAndRevertsFileWhenStoreRejectsVector(): void
    {
        file_put_contents($this->directory.'/pull-1.txt', 'content');
        $exception = new \RuntimeException('Wrong vector dimension');
        $store = self::createStubForIntersectionOfInterfaces([StoreInterface::class, ManagedStoreInterface::class]);
        $store->method('add')->willThrowException($exception);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('error')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => isset($context['dimension'])
                ? 2 === $context['dimension'] && 1 === $context['id'] && $exception === $context['exception']
                : 'Wrong vector dimension' === $context['msg']),
        );

        new Builder($store, $this->makeVectorizer(2), $logger, $this->directory)->build();

        self::assertFileExists($this->directory.'/pull-1.txt');
        self::assertFileDoesNotExist($this->directory.'/'.Builder::RAGGED_PREFIX.'pull-1.txt');
    }

    public function testBuildRevertsFileWhenVectorizerReturnsNonVector(): void
    {
        file_put_contents($this->directory.'/pull-1.txt', 'content');
        $vectorizer = $this->createStub(VectorizerInterface::class);
        $vectorizer->method('vectorize')->willReturn([]);

        $this->makeBuilder($vectorizer)->build();

        self::assertFileExists($this->directory.'/pull-1.txt');
        self::assertFileDoesNotExist($this->directory.'/'.Builder::RAGGED_PREFIX.'pull-1.txt');
        self::assertSame([], $this->addedDocuments);
    }

    public function testBuildThrowsWhenDatasetDirectoryCannotBeCreated(): void
    {
        rmdir($this->directory);
        $this->directory .= '/nonexistent';

        set_error_handler(static fn (int $severity, string $message): bool => str_contains($message, 'mkdir'));
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Directory "'.$this->directory.'" was not created');

            $this->makeBuilder($this->makeVectorizer(768))->build();
        } finally {
            restore_error_handler();
        }
    }

    public function testBuildCallsSetupOnManagedStore(): void
    {
        /** @var MockObject&StoreInterface&ManagedStoreInterface $store */
        $store = $this->createMockForIntersectionOfInterfaces([StoreInterface::class, ManagedStoreInterface::class]);
        $store->expects(self::once())->method('setup');
        $store->method('add')->willReturnCallback(function (VectorDocument|array $documents): void {
            /** @var VectorDocument|list<VectorDocument> $docs */
            $docs = $documents;
            foreach (\is_array($docs) ? $docs : [$docs] as $document) {
                $this->addedDocuments[] = $document;
            }
        });

        new Builder($store, $this->makeVectorizer(768), $this->logger, $this->directory)->build();
    }

    private function recursiveRemove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $directory.'/'.$entry;
            is_dir($path) ? $this->recursiveRemove($path) : unlink($path);
        }

        rmdir($directory);
    }
}
