<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\MCP\Prompts;

use Ktherage\SymfonyReviewMcp\MCP\Tools\ReviewAsPersonMatchingFileDiffTool;
use Mcp\Capability\Attribute\McpPrompt;

#[McpPrompt(
    name: 'get_stofed',
    description: 'Ask a review from `stof`.'
)]
final class GetStofedPrompt
{
    /**
     * @return array<int, array{role: string, content: string}>
     */
    public function __invoke(): array
    {
        return [
            ['role' => 'user', 'content' => 'Use mcp tool `'.ReviewAsPersonMatchingFileDiffTool::NAME.'` with pseudonym `stof` to review as if you were him.'],
        ];
    }
}
