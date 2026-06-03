<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\MCP\Prompts;

use Ktherage\SymfonyReviewMcp\MCP\Tools\ReviewAsPersonMatchingFileDiffTool;
use Mcp\Capability\Attribute\McpPrompt;

#[McpPrompt(
    name: 'review_as_person',
    description: 'Ask as review as if it was a review from `githubPseudonym`.'
)]
final class ReviewAsPersonPrompt
{
    /**
     * @return array<int, array{role: string, content: string}>
     */
    public function __invoke(string $githubPseudonym): array
    {
        return [
            ['role' => 'user', 'content' => 'Use mcp tool `'.ReviewAsPersonMatchingFileDiffTool::NAME.'` with pseudonym `'.$githubPseudonym.'` to review as if you were him.'],
        ];
    }
}
