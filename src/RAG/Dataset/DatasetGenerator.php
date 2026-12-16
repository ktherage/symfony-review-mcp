<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\RAG\Dataset;

use Ktherage\SymfonyReviewMcp\RAG\Builder;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\PullsFetcher;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\ReviewsFetcher;
use Psr\Log\LoggerInterface;

final readonly class DatasetGenerator
{
    private const string TAB = '    ';

    public function __construct(
        private PullsFetcher $pullsFetcher,
        private ReviewsFetcher $reviewsFetcher,
        private LoggerInterface $logger,
        private string $datasetDirectory,
    ) {
    }

    public function generate(): void
    {
        $pulls = $this->pullsFetcher->fetch();
        foreach ($pulls as $pullId => $pull) {
            $this->logger->info('Handling {pull}', ['pull' => $pullId]);
            $file = 'pull-'.$pullId.'.txt';
            if (file_exists($this->datasetDirectory.'/'.$file)) {
                $this->logger->info('File {file} already exists.', ['file' => $file]);
                continue;
            }

            if (file_exists($this->datasetDirectory.'/'.Builder::RAGGED_PREFIX.$file)) {
                $this->logger->info('File {file} exists and flagged as already RAGed.', ['file' => Builder::RAGGED_PREFIX.$file]);
                continue;
            }

            $pullRequestContext = $this->buildPullRequestContext($pull);

            $reviews = $this->reviewsFetcher->fetch($pullId);
            $reviewsContext = $this->buildReviewsContext($reviews);
            if (str_contains($reviewsContext, '[REVIEW_')) {
                $this->logger->debug('Writing review to {file}', ['file' => $file]);

                file_put_contents(
                    $this->datasetDirectory.'/'.$file,
                    <<<TXT
                    {$pullRequestContext}

                    {$reviewsContext}
                    TXT,
                );

                $this->logger->debug('File {file} created.', ['file' => $file]);
            } else {
                $this->logger->debug('Skipped, no reviews.');
            }
        }
    }

    /**
     * @param array{"id": int|string, "author": string, "authorAssociation": string, "description": string} $pull
     */
    private function buildPullRequestContext(array $pull, string $prefix = ''): string
    {
        ['id' => $id, 'author' => $author, 'authorAssociation' => $authorAssociation, 'description' => $description] = $pull;
        $description = $prefix.self::TAB.preg_replace("/\n\s*/", "\n".$prefix.self::TAB.self::TAB, $description);

        return <<<TXT
        {$prefix}[PULL_REQUEST]
        {$prefix}    id: {$id}
        {$prefix}    author: {$author}
        {$prefix}    author_association: {$authorAssociation}
        {$prefix}    description: 
        {$prefix}    {$description}
        TXT;
    }

    /**
     * @param iterable<int|string, array<string, mixed>> $reviews
     */
    private function buildReviewsContext(iterable $reviews, string $prefix = ''): string
    {
        $reviewsContext = '';
        foreach ($reviews as $review) {
            $reviewsContext .= $this->buildReview($review, $prefix.self::TAB);

            /** @var array<int, array<string, mixed>> $replies */
            $replies = $review['replies'] ?? [];
            foreach ($replies as $reply) {
                $reviewsContext .= \PHP_EOL.\PHP_EOL.$this->buildReview($reply, $prefix.self::TAB.self::TAB);
            }

            $reviewsContext .= \PHP_EOL.\PHP_EOL;
        }

        return <<<TXT
        {$prefix}[REVIEWS]
        {$prefix}{$reviewsContext}
        TXT;
    }

    /**
     * @param array<string, mixed> $review
     */
    private function buildReview(array $review, string $prefix): string
    {
        /** @var string $id */
        $id = $review['id'] ?? '';
        /** @var string $reviewer */
        $reviewer = $review['reviewer'] ?? '';
        /** @var string $reviewerAssociation */
        $reviewerAssociation = $review['reviewerAssociation'] ?? '';
        /** @var string $file */
        $file = $review['file'] ?? '';
        /** @var string $diff */
        $diff = $review['diff'] ?? '';
        /** @var string $comment */
        $comment = $review['comment'] ?? '';
        /** @var string $replyTo */
        $replyTo = $review['replyTo'] ?? '';

        /** @var array<string, int> $reactions */
        $reactions = $review['reactions'] ?? [];

        $formattedDiff = ('' !== $replyTo ? self::TAB : $prefix).preg_replace("/\n\s*/", "\n".$prefix.self::TAB.self::TAB, $diff);
        $formattedComment = ('' !== $replyTo ? self::TAB : $prefix).preg_replace("/\n\s*/", "\n".$prefix.self::TAB.self::TAB, $comment);
        $formattedReactions = ('' !== $replyTo ? self::TAB : $prefix).
            preg_replace(
                "/\n\s*/",
                "\n".$prefix.self::TAB.self::TAB,
                implode(
                    "\n",
                    array_map(
                        static fn (int|string $reaction, int $count): string => "$reaction: $count",
                        array_keys($reactions),
                        array_values($reactions)
                    )
                )
            )
        ;
        $formattedReplyTo = '' !== $replyTo ? "[REVIEW_$replyTo]" : '';

        return <<<TXT
        {$prefix}[REVIEW_{$id}]
        {$prefix}    replyTo: {$formattedReplyTo}
        {$prefix}    reviewer: {$reviewer}
        {$prefix}    reviewer_association: {$reviewerAssociation}
        {$prefix}    file: {$file}
        {$prefix}    diff:
        {$prefix}    {$formattedDiff}
        {$prefix}    comment:
        {$prefix}    {$formattedComment}
        {$prefix}    reactions:
        {$prefix}    {$formattedReactions}
        TXT;
    }
}
