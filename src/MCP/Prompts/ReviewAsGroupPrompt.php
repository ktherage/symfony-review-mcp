<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\MCP\Prompts;

use Ktherage\SymfonyReviewMcp\MCP\Tools\ReviewAsGroupMatchingFileDiffTool;
use Mcp\Capability\Attribute\CompletionProvider;
use Mcp\Capability\Attribute\McpPrompt;

#[McpPrompt(
    name: 'review_as_group',
    description: 'Ask a review as if it\'s a "MEMBER": core team member, "CONTRIBUTOR": contributor, "NONE": new to Symfony contributions.'
)]
final class ReviewAsGroupPrompt
{
    /**
     * @return array<int, array{role: string, content: string}>
     */
    public function __invoke(
        #[CompletionProvider(values: ['MEMBER', 'CONTRIBUTOR', 'NONE'])]
        string $group,
    ): array {
        return [
            ['role' => 'user', 'content' => 'Use mcp tool `'.ReviewAsGroupMatchingFileDiffTool::NAME.'` with group `'.$group.'` to review as if you were member of that reviewer group.'],
        ];
    }
}
