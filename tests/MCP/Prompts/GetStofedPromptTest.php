<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\MCP\Prompts;

use Ktherage\SymfonyReviewMcp\MCP\Prompts\GetStofedPrompt;
use PHPUnit\Framework\TestCase;

final class GetStofedPromptTest extends TestCase
{
    public function testInvokeBuildsUserMessageForStof(): void
    {
        $messages = new GetStofedPrompt()->__invoke();

        self::assertCount(1, $messages);
        self::assertSame('user', $messages[0]['role']);
        self::assertStringContainsString('review_as_person', $messages[0]['content']);
        self::assertStringContainsString('`stof`', $messages[0]['content']);
    }
}
