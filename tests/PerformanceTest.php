<?php

declare(strict_types=1);

/*
 * This file is part of JoliCode's "markdown fixer" project.
 *
 * (c) JoliCode <coucou@jolicode.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JoliMarkdown\Tests;

use JoliMarkdown\MarkdownFixer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * HTML tags left open used to make the fixing time quadratic in the size of
 * the document, as each following node was appended to the HTML and the
 * whole HTML parsed again.
 *
 * @internal
 */
#[CoversNothing()]
final class PerformanceTest extends TestCase
{
    /**
     * Fixing each of these documents took from 10 to 30 seconds before, and
     * less than 0.6 second now on a laptop (1.5 second with Xdebug): the
     * margin is for slower CI runners.
     */
    private const MAX_DURATION = 4.0;

    private string|false $xdebugMaxNestingLevel = false;

    protected function setUp(): void
    {
        if (\extension_loaded('xdebug')) {
            // the DOM of 256 nested elements (the depth libxml stops at) is
            // converted recursively, deeper than the Xdebug default limit
            $this->xdebugMaxNestingLevel = ini_set('xdebug.max_nesting_level', '2048');
        }
    }

    protected function tearDown(): void
    {
        if (false !== $this->xdebugMaxNestingLevel) {
            ini_set('xdebug.max_nesting_level', $this->xdebugMaxNestingLevel);
        }
    }

    #[DataProvider('provideUnclosedTags')]
    public function testUnclosedTagsAreFixedInLinearTime(string $markdown, string $expectedMarkdown): void
    {
        $markdownFixer = new MarkdownFixer();

        $start = microtime(true);
        $fixedMarkdown = $markdownFixer->fix($markdown);
        $duration = microtime(true) - $start;

        static::assertSame($expectedMarkdown, $fixedMarkdown);
        static::assertLessThan(self::MAX_DURATION, $duration, \sprintf('Fixing took %.2f seconds', $duration));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideUnclosedTags(): iterable
    {
        // libxml stops parsing at 256 nested elements, so the text of the
        // deeper ones is lost, as it already was
        yield 'unclosed inline tags' => [
            str_repeat('<span>a ', 8000),
            implode(' ', array_fill(0, 256, 'a')) . "\n",
        ];

        // the nested divs are empty, so nothing is left of them
        yield 'unclosed block tags' => [
            str_repeat("<div>\n\n", 8000),
            "\n",
        ];

        yield 'unclosed block tags closed at the end' => [
            str_repeat("<div>\n\n", 8000) . "</div>\n",
            "\n",
        ];

        yield 'unclosed block tags around paragraphs' => [
            str_repeat("<div>\n\na\n\n", 4000),
            implode("\n\n", array_fill(0, 4000, 'a')) . "\n",
        ];

        // these tags are closed, but never identical to the HTML libxml
        // outputs, so the fixer looks for their closing up to the end
        yield 'closed tags with unquoted attributes' => [
            str_repeat('<b class=x>a</b> ', 2000),
            str_repeat('<b class="x">a</b> ', 1999) . '<b class="x">a</b>' . "\n",
        ];
    }
}
