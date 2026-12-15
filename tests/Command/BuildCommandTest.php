<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\Command;

use Ktherage\SymfonyReviewMcp\Command\BuildCommand;
use Ktherage\SymfonyReviewMcp\RAG\Builder;
use Ktherage\SymfonyReviewMcp\RAG\Dataset\DatasetGenerator;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\PullsFetcher;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\ReviewsFetcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\StoreInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\WebLink\HttpHeaderParser;

final class BuildCommandTest extends TestCase
{
    private string $datasetDirectory;

    protected function setUp(): void
    {
        $this->datasetDirectory = sys_get_temp_dir().'/sr-mcp-command-'.bin2hex(random_bytes(6));
        mkdir($this->datasetDirectory);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->datasetDirectory);
    }

    public function testRunsGenerationAndBuildAndReturnsSuccess(): void
    {
        $tester = $this->makeTester();

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    public function testSkipsGenerationWhenFlagIsSet(): void
    {
        $generator = new DatasetGenerator(
            new PullsFetcher(ScopingHttpClient::forBaseUri(new MockHttpClient(static fn (): MockResponse => throw new \LogicException('should not generate')), 'https://api.github.com/'), new HttpHeaderParser(), 3600),
            new ReviewsFetcher(new MockHttpClient(static fn (): MockResponse => throw new \LogicException('should not generate')), new HttpHeaderParser(), 3600),
            new NullLogger(),
            $this->datasetDirectory,
        );
        $tester = $this->makeTester(generator: $generator);

        $exitCode = $tester->execute(['--skip-generation' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    public function testSkipsBuildWhenFlagIsSet(): void
    {
        $store = $this->createMockForIntersectionOfInterfaces([StoreInterface::class, ManagedStoreInterface::class]);
        $store->expects(self::never())->method('setup');
        $tester = $this->makeTester(store: $store);

        $exitCode = $tester->execute(['--skip-build' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    public function testLogsAndReturnsFailureWhenBuildThrowsOutsideDev(): void
    {
        $store = $this->createMockForIntersectionOfInterfaces([StoreInterface::class, ManagedStoreInterface::class]);
        $store->expects(self::once())->method('setup')->willThrowException($exception = new \RuntimeException('Store exploded'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Store exploded', ['exception' => $exception]);
        $tester = $this->makeTester(store: $store, logger: $logger, environment: 'prod');

        self::assertSame(Command::FAILURE, $tester->execute([]));
    }

    public function testLogsAndRethrowsWhenGenerationThrowsInDev(): void
    {
        $generator = new DatasetGenerator(
            new PullsFetcher(ScopingHttpClient::forBaseUri(new MockHttpClient(static fn (): MockResponse => throw new \RuntimeException('API down')), 'https://api.github.com/'), new HttpHeaderParser(), 3600),
            new ReviewsFetcher(new MockHttpClient(), new HttpHeaderParser(), 3600),
            new NullLogger(),
            $this->datasetDirectory,
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('API down');
        $tester = $this->makeTester(generator: $generator, logger: $logger, environment: 'dev');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('API down');

        $tester->execute([]);
    }

    private function makeTester(
        ?DatasetGenerator $generator = null,
        ?StoreInterface $store = null,
        LoggerInterface $logger = new NullLogger(),
        string $environment = 'test',
    ): CommandTester {
        $inner = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if ('HEAD' === $method) {
                return new MockResponse('', ['http_code' => 200]);
            }

            return new MockResponse('[]');
        });
        $githubClient = ScopingHttpClient::forBaseUri($inner, 'https://api.github.com/');

        $vectorizer = $this->createStub(VectorizerInterface::class);
        $vectorizer->method('vectorize')->willReturn(new Vector(array_fill(0, 768, 0.5)));

        $buildCommand = new BuildCommand(
            $logger,
            $generator ?? new DatasetGenerator(
                new PullsFetcher($githubClient, new HttpHeaderParser(), 3600),
                new ReviewsFetcher($githubClient, new HttpHeaderParser(), 3600),
                new NullLogger(),
                $this->datasetDirectory,
            ),
            new Builder(
                $store ?? self::createStubForIntersectionOfInterfaces([StoreInterface::class, ManagedStoreInterface::class]),
                $vectorizer,
                new NullLogger(),
                $this->datasetDirectory,
            ),
            $environment,
        );

        return new CommandTester($buildCommand);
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
