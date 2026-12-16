<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\MCP\Prompts;

use Ktherage\SymfonyReviewMcp\MCP\Tools\ReviewAsPersonMatchingFileDiffTool;
use Mcp\Capability\Attribute\McpPrompt;

#[McpPrompt(
    name: 'hq_review',
    description: 'Ask a review "high quality" review based on a corr-um of "highly pertinent" reviewer.'
)]
final class HQReviewPrompt
{
    private const array TOP_REVIEWERS = [
        'GromNaN',
        'dunglas',
        'welcoMattic',
        'nicolas-grekas',
        'chalasr',
        'stof',
        'yceruto',
        'mtarld',
        'OskarStark',
        'xabbuh',
        'lyrixx',
        'kbond',
        'jderusse',
        'alexandre-daubois',
    ];

    /**
     * @return array<int, array{role: string, content: string}>
     */
    public function __invoke(): array
    {
        $return = [];
        foreach (self::TOP_REVIEWERS as $reviewer) {
            $return[] = ['role' => 'user', 'content' => 'Use mcp tool `'.ReviewAsPersonMatchingFileDiffTool::NAME.'` with pseudonym `'.$reviewer.'` to review as if you were him.'];
        }

        $return[] = ['role' => 'user', 'content' => <<<'TXT'
        Finally format reviews this way:
        ```markdown
        # [pseudonym] ([quick summary of his review style in 3 point comma separated])
            1. [file name/file path] — [Review]
            2. [file name/file path] — [Review]
        ...
        ```

        Example:
        ```markdown
        # alice (naming, readability, tests)
            1. src/Invoice/InvoiceExporter.php:42 — `$data` holds invoices: rename it to `$invoices`.
            2. tests/Invoice/InvoiceExporterTest.php — The empty list case is not covered.

        # bob (performance, BC, type safety)
            1. src/Invoice/InvoiceRepository.php:18 — This runs one query per invoice. Load them in a single query.
            2. src/Invoice/InvoiceExporter.php:27 — Adding a required argument to a public method is a BC break. Give it a default value.
        ```
        TXT];

        return $return;
    }
}
