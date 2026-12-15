<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp\Tests\HTTP;

use Ktherage\SymfonyReviewMcp\HTTP\CacheTtlResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CacheTtlResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, ?int}>
     */
    public static function provideRequests(): iterable
    {
        yield 'page count HEAD is never cached' => ['HEAD', 'https://api.github.com/repos/symfony/symfony/pulls?state=all&per_page=100', 0];
        yield 'PR list page is cached one day' => ['GET', 'https://api.github.com/repos/symfony/symfony/pulls?state=all&page=3&per_page=100', 86400];
        yield 'merged PR comments fall back to the default' => ['GET', 'https://api.github.com/repos/symfony/symfony/pulls/123/comments', null];
    }

    #[DataProvider('provideRequests')]
    public function testResolvesTheTtlOfTheFirstMatchingRule(string $method, string $url, ?int $expected): void
    {
        $resolver = new CacheTtlResolver([
            '#^HEAD https://api\.github\.com/repos/symfony/symfony/pulls\?#' => 0,
            '#^GET https://api\.github\.com/repos/symfony/symfony/pulls\?#' => 86400,
        ]);

        self::assertSame($expected, $resolver->resolve($method, $url));
    }

    public function testFirstMatchingRuleWinsOverLaterOnes(): void
    {
        $resolver = new CacheTtlResolver(['#/pulls\?#' => 0, '#/pulls#' => 3600]);

        self::assertSame(0, $resolver->resolve('GET', 'https://example.com/pulls?page=1'));
        self::assertSame(3600, $resolver->resolve('GET', 'https://example.com/pulls/1/comments'));
    }

    public function testNoRulesMeansDefaultLifetime(): void
    {
        self::assertNull(new CacheTtlResolver()->resolve('GET', 'https://example.com/pulls'));
    }
}
