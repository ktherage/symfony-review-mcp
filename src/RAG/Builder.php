<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\RAG;

use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\StoreInterface;

final readonly class Builder
{
    public const string RAGGED_PREFIX = 'ragged_';

    private const string PROCESSING_PREFIX = 'processing_';

    public function __construct(
        private StoreInterface $store,
        private VectorizerInterface $vectorizer,
        private LoggerInterface $logger,
        private string $datasetDirectory,
    ) {
    }

    public function build(): void
    {
        $this->logger->info('Setting up Qdrant collection...');
        \assert($this->store instanceof ManagedStoreInterface);
        $this->store->setup();
        $this->logger->info('Qdrant collection ready.');

        if (!is_dir($this->datasetDirectory) && !mkdir($this->datasetDirectory) && !is_dir($this->datasetDirectory)) {
            throw new \RuntimeException(\sprintf('Directory "%s" was not created', $this->datasetDirectory));
        }

        $this->recoverOrphanedProcessingFiles();

        foreach (scandir($this->datasetDirectory) as $file) {
            if ('.' === $file || '..' === $file || str_starts_with($file, self::RAGGED_PREFIX) || str_starts_with($file, self::PROCESSING_PREFIX)) {
                $this->logger->info('Document {file} skipped.', ['file' => $file]);
                continue;
            }

            if (!rename($this->datasetDirectory.'/'.$file, $this->datasetDirectory.'/'.($processingName = self::PROCESSING_PREFIX.$file))) {
                $this->logger->debug('Failed to rename {file} to {processingName}, skipping.', ['file' => $file, 'processingName' => $processingName]);
                continue;
            }

            try {
                $this->logger->info('File {file} moved to {processingName}.', ['file' => $file, 'processingName' => $processingName]);

                $id = (int) preg_replace('/[^0-9]/', '', pathinfo($file, \PATHINFO_FILENAME));

                $this->logger->info('Indexing document {file}.', ['file' => $file]);

                $content = file_get_contents($this->datasetDirectory.'/'.$processingName);
                if (false === $content) {
                    throw new \RuntimeException(\sprintf('Failed to read file "%s"', $processingName));
                }

                /** @var Vector|VectorDocument|array<Vector>|array<VectorDocument> $vector */
                $vector = $this->vectorizer->vectorize($content);
                if (!$vector instanceof Vector) {
                    throw new \RuntimeException('Vectorization did not return a Vector instance.');
                }

                $vectorData = $vector->getData();
                $this->logger->debug('Returned vector', ['vector' => $vectorData]);

                try {
                    $this->store->add(new VectorDocument(
                        id: $id,
                        vector: $vector,
                        metadata: new Metadata(['content' => $content])
                    ));
                } catch (\Throwable $exception) {
                    $this->logger->error('Store rejected document {file} (id {id}, {dimension} dimensions): {msg}', [
                        'file' => $file,
                        'id' => $id,
                        'dimension' => \count($vectorData),
                        'msg' => $exception->getMessage(),
                        'exception' => $exception,
                    ]);

                    throw $exception;
                }
                $this->logger->info('Document {file} indexed.', ['file' => $file]);

                if (rename($this->datasetDirectory.'/'.$processingName, $this->datasetDirectory.'/'.($raggedName = self::RAGGED_PREFIX.$file))) {
                    $this->logger->info('File {processingName} moved to {raggedName}.', ['processingName' => $processingName, 'raggedName' => $raggedName]);
                }
            } catch (\Throwable $exception) {
                $this->logger->error('Index failed: {msg}', ['msg' => $exception->getMessage()]);

                if (rename($this->datasetDirectory.'/'.$processingName, $this->datasetDirectory.'/'.$file)) {
                    $this->logger->debug('Revert to rename {processingName} to {file}.', ['file' => $file, 'processingName' => $processingName]);
                    continue;
                }

                throw $exception;
            }
        }
    }

    private function recoverOrphanedProcessingFiles(): void
    {
        foreach (scandir($this->datasetDirectory) as $file) {
            if (!str_starts_with($file, self::PROCESSING_PREFIX)) {
                continue;
            }

            $originalFile = substr($file, \strlen(self::PROCESSING_PREFIX));
            $this->logger->warning('Recovering orphaned processing file {file}.', ['file' => $originalFile]);

            if (!rename($this->datasetDirectory.'/'.$file, $this->datasetDirectory.'/'.$originalFile)) {
                $this->logger->error('Failed to recover {file}.', ['file' => $file]);
            }
        }
    }
}
