<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\MCP\Prompts;

use Ktherage\SymfonyReviewMcp\MCP\Prompts\ReviewAsGroupPrompt;
use PHPUnit\Framework\TestCase;

final class ReviewAsGroupPromptTest extends TestCase
{
    public function testInvokeBuildsUserMessage(): void
    {
        $messages = new ReviewAsGroupPrompt()->__invoke('MEMBER');

        self::assertCount(1, $messages);
        self::assertSame('user', $messages[0]['role']);
        self::assertStringContainsString('review_as_group', $messages[0]['content']);
        self::assertStringContainsString('`MEMBER`', $messages[0]['content']);
    }
}
