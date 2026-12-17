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
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
            // the DOM of 256 nested elements (the depth libxml stops at), and
            // the thousands of nested emphasis, are walked recursively, deeper
            // than the Xdebug default limit
            $this->xdebugMaxNestingLevel = ini_set('xdebug.max_nesting_level', '100000');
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
        // libxml stops parsing at a maximum depth of nested elements, so the
        // text of the deeper ones is lost, as it already was. This depth
        // depends on the libxml version (256 spans kept by libxml 2.9, 255 by
        // more recent ones), so it is measured the way the fixer parses HTML
        yield 'unclosed inline tags' => [
            str_repeat('<span>a ', 8000),
            implode(' ', array_fill(0, self::countSpansKeptByLibxml(8000), 'a')) . "\n",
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

        // each node following an unclosed tag is replaced by a placeholder,
        // and all the placeholders used to be put back one at a time
        yield 'unclosed inline tag followed by line breaks' => [
            'a <span>' . str_repeat("b\n", 16000),
            'a ' . str_repeat("b\n", 16000),
        ];

        yield 'unclosed block tag followed by paragraphs' => [
            "<div>\n\n" . str_repeat("p\n\n", 12000),
            implode("\n\n", array_fill(0, 12000, 'p')) . "\n",
        ];

        yield 'unclosed inline tag followed by inline nodes, kept in order' => [
            'a <span>' . str_repeat("*e* `c` [l](/x)\n", 4000),
            'a ' . str_repeat("*e* `c` [l](/x)\n", 4000),
        ];

        // the text before each link is checked for a "!" or a "^"
        yield 'inline tag holding links preceded by text' => [
            '<span>' . str_repeat('x [l](/x) ', 10000) . '</span>',
            str_repeat('x [l](/x) ', 9999) . "x [l](/x)\n",
        ];

        // each tag holds an emphasis holding the next tag: the nodes built
        // for the deeper ones used to be visited again by each enclosing one
        yield 'unclosed inline tags in nested emphasis' => [
            str_repeat('*<em>a ', 2000) . str_repeat(' a*', 2000),
            str_repeat('**a ', 2000) . str_repeat(' a**', 2000) . "\n",
        ];

        yield 'unclosed spans in nested emphasis' => [
            str_repeat('*<span>a ', 2000) . str_repeat(' a*', 2000),
            str_repeat('*a ', 2000) . str_repeat(' a*', 2000) . "\n",
        ];
    }

    /**
     * The placeholders of thousands of markdown blocks between the tags of a
     * div used to be split with an alternation of all of them, which PCRE
     * refused to compile: the attributes of the div then moved to its first
     * paragraph.
     */
    public function testManyBlocksInADivAreFixedWithoutWarning(): void
    {
        $markdownFixer = new MarkdownFixer();
        $markdown = "<div class=\"x\">\n\n" . str_repeat("p\n\n", 4000);

        set_error_handler(static function (int $errno, string $message): never {
            throw new \ErrorException($message, 0, $errno);
        });

        try {
            $fixedMarkdown = $markdownFixer->fix($markdown);
        } finally {
            restore_error_handler();
        }

        static::assertStringStartsWith("<div class=\"x\">\n\np\n\n", $fixedMarkdown);
        static::assertStringEndsWith("p\n\n</div>\n", $fixedMarkdown);
    }

    /**
     * The regular expressions that trim spaces took a time quadratic in the
     * length of a run of spaces followed by another character, when PCRE runs
     * without its JIT: 40,000 spaces took from 10 to 30 seconds. The JIT is
     * disabled before any pattern is compiled, hence the separate process.
     */
    #[RunInSeparateProcess]
    public function testLongRunsOfSpacesAreFixedInLinearTimeWithoutJit(): void
    {
        ini_set('pcre.jit', '0');
        $markdownFixer = new MarkdownFixer();
        $spaces = str_repeat(' ', 40000);

        foreach ([
            'html paragraph' => "<p>a{$spaces}b</p>",
            'inline html' => "a <span>x{$spaces}y</span>",
            'text' => "a{$spaces}b",
        ] as $name => $markdown) {
            $start = microtime(true);
            $markdownFixer->fix($markdown);
            $duration = microtime(true) - $start;

            static::assertLessThan(self::MAX_DURATION, $duration, \sprintf('Fixing the %s took %.1f seconds', $name, $duration));
        }
    }

    /**
     * A text cannot pass for one of the placeholders that the html fixers put
     * in place of the nodes following an unclosed tag.
     */
    public function testTextLookingLikeAPlaceholderIsKept(): void
    {
        $markdownFixer = new MarkdownFixer();
        $markdown = 'a <span>jmp0000000000000000k1z *e* jmp0000000000000000k2z';

        static::assertSame("a jmp0000000000000000k1z *e* jmp0000000000000000k2z\n", $markdownFixer->fix($markdown));
    }

    /**
     * The number of nested spans that libxml keeps, out of $count, when it
     * parses them inside a div, in implied html and body elements, as
     * HtmlBlockFixer::fixAndReplace() does.
     */
    private static function countSpansKeptByLibxml(int $count): int
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div>' . str_repeat('<span>a ', $count) . '</div>', \LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $dom->getElementsByTagName('span')->length;
    }
}
