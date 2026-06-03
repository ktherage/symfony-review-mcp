<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\MCP\Prompts;

use Ktherage\SymfonyReviewMcp\MCP\Prompts\HQReviewPrompt;
use PHPUnit\Framework\TestCase;

final class HQReviewPromptTest extends TestCase
{
    public function testInvokeBuildsMessagesForEveryTopReviewerPlusFormatter(): void
    {
        $messages = new HQReviewPrompt()->__invoke();

        self::assertCount(15, $messages);

        $expectedReviewers = ['GromNaN', 'dunglas', 'welcoMattic', 'nicolas-grekas', 'chalasr', 'stof', 'yceruto', 'mtarld', 'OskarStark', 'xabbuh', 'lyrixx', 'kbond', 'jderusse', 'alexandre-daubois'];

        foreach ($expectedReviewers as $index => $reviewer) {
            self::assertSame('user', $messages[$index]['role']);
            self::assertStringContainsString('review_as_person', $messages[$index]['content']);
            self::assertStringContainsString('`'.$reviewer.'`', $messages[$index]['content']);
        }

        $last = $messages[14];
        self::assertSame('user', $last['role']);
        self::assertStringContainsString('Finally format reviews this way:', $last['content']);
        self::assertStringContainsString('fabpot (coding standards, naming, DX)', $last['content']);
    }
}
