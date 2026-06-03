<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\MCP\Tools;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Psr\Log\LoggerInterface;
use Symfony\AI\Store\RetrieverInterface;

#[McpTool(
    name: self::NAME,
    description: 'Tool retrieving a `limit` amount of reviews from `pseudonym` github user based on a given git a complete `file` path and `diff`. Results are separated by `\n\n---\n\n`.',
    annotations: new ToolAnnotations('Review matching file diff as github user', true, false, true, false)
)]
final readonly class ReviewAsPersonMatchingFileDiffTool
{
    public const string NAME = 'review_as_person';

    public function __construct(
        private RetrieverInterface $retriever,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(string $pseudonym, string $file, string $diff, int $limit): string
    {
        $this->logger->debug(self::class, [
            'file' => $file,
            'diff' => $diff,
            'limit' => $limit,
        ]);

        $query = <<<TXT
        reviewer: $pseudonym
        file: $file
        diff:
        {$diff}
        TXT;

        try {
            $this->logger->debug(self::class.' Querying.', [
                'query' => $query,
                'limit' => $limit,
            ]);
            $retrieved = $this->retriever->retrieve($query, ['limit' => $limit]);
            $this->logger->debug(self::class.' Query succeeded.', [
                'query' => $query,
                'limit' => $limit,
            ]);

            $return = [];
            foreach ($retrieved as $document) {
                $content = $document->getMetadata()['content'] ?? null;
                if (null === $content) {
                    $this->logger->warning(self::class.' Document missing content metadata.', ['id' => $document->getId()]);
                    continue;
                }

                if (!\is_string($content)) {
                    $this->logger->warning(self::class.' Document content is not a string.', ['id' => $document->getId()]);
                    continue;
                }

                $return[] = $content;
            }
        } catch (\Throwable $throwable) {
            $this->logger->error(self::class.' Query failed.', [
                'query' => $query,
                'limit' => $limit,
                'exception' => $throwable->getMessage(),
            ]);

            return 'Error retrieving reviews: '.$throwable->getMessage();
        }

        if (0 === \count($return)) {
            return 'No reviews found.';
        }

        return implode("\n\n---\n\n", $return);
    }
}
