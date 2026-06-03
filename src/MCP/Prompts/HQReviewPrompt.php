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
        fabpot (coding standards, naming, DX)
            1. BuildCommand.php — The command class does not extend Command but uses #[AsCommand] with __invoke. While modern, it's not yet standard in Symfony 8.x internals. Also, you're missing the setName() / configure() approach; the attribute is fine but you should ensure the command description/help are rendered consistently. The class is final which is good.
            2. DatasetGenerator.php:62-72 — The buildPullRequestContext method has inconsistent indentation in the heredoc. The $description aligning is fragile — if the description contains multiple newlines, the prefix logic becomes messy.
            3. LoggedHttpClient.php — The withOptions() method returns static but creates a new self(...). That's correct, but you're re-setting $newClient->client after construction which bypasses immutability. Better to clone the inner client's options instead.
            4. composer.json — The "minimum-stability": "dev" will cause issues for production installs. Better to pin specific versions or use branch aliases.

        nicolas-grekas (performance, BC, type safety, DX)
            1. Kernel.php — You're using $_SERVER['QDRANT_DSN'] and $_SERVER['OLLAMA_DSN'] directly in the container configurator instead of using env() placeholders or parameter bindings. This makes the container less testable and breaks when these are not set. Use env(string) resolution instead.
            2. LoggedHttpClient.php:47-48 — You log $response->getInfo() after the request completes, but getInfo() returns the info at that point, which may include the response content already downloaded. That's fine but you should know it adds memory overhead.
            3. ReviewMatchingReviewerTool.php:57-59 — The score multiplication by 100_000_000 as a sorting hack is brittle. The score is a float; casting to int after multiplication loses precision and could overflow on very high scores. Use usort() or SORT_NUMERIC with ksort() directly on the original float scores instead.
            4. Store.php — This file has the Symfony license header but it's your own code. You've copied the @author Guillaume Loulier annotation from the upstream — that's misleading if you've modified it. Either keep it as a modified version and mention it, or remove the author tag.
            5. BuildCommand.php — The command returns Command::SUCCESS but never handles failures. If DatasetGenerator::generate() or Builder::build() throws, the exception propagates and the process exits with code 1 anyway, but catching and returning FAILURE would be more explicit.
            6. .env — The GitHub token is committed to the repository (even if .env is in .gitignore, it was shown in the output). Please rotate it immediately and use a secrets manager. Never commit tokens.
        ```
        TXT];

        return $return;
    }
}
