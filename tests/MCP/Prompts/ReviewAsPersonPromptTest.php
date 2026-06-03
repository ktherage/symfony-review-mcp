<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\MCP\Prompts;

use Ktherage\SymfonyReviewMcp\MCP\Prompts\ReviewAsPersonPrompt;
use PHPUnit\Framework\TestCase;

final class ReviewAsPersonPromptTest extends TestCase
{
    public function testInvokeBuildsUserMessage(): void
    {
        $messages = new ReviewAsPersonPrompt()->__invoke('dunglas');

        self::assertCount(1, $messages);
        self::assertSame('user', $messages[0]['role']);
        self::assertStringContainsString('review_as_person', $messages[0]['content']);
        self::assertStringContainsString('`dunglas`', $messages[0]['content']);
    }
}
