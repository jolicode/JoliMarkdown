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
use League\CommonMark\CommonMarkConverter;
use League\CommonMark\ConverterInterface;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Attributes\AttributesExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\MarkdownConverter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Values written in a Markdown context (link titles and destinations,
 * attributes...) must not be able to break out of it. Most cases are
 * fixtures in tests/data/escaping, checked by EscapingFixturesTest.
 *
 * @internal
 */
#[CoversNothing()]
final class EscapingTest extends TestCase
{
    private MarkdownFixer $markdownFixer;

    protected function setUp(): void
    {
        $this->markdownFixer = new MarkdownFixer();
    }

    /**
     * An entity encoded twice must not lose a level at each fix.
     */
    #[DataProvider('provideDoublyEncodedEntities')]
    public function testDoublyEncodedEntitiesAreKept(string $input): void
    {
        $fixedMarkdown = $this->markdownFixer->fix($input);

        static::assertStringContainsString('&amp;lt;', $fixedMarkdown);
        static::assertSame($fixedMarkdown, $this->markdownFixer->fix($fixedMarkdown), 'The fixer is not idempotent');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDoublyEncodedEntities(): iterable
    {
        yield 'inline tag' => ['<b>&amp;lt;img src=x&amp;gt;</b>'];
        yield 'table cell' => ['<table><tr><td>&amp;lt;img src=x&amp;gt;</td></tr></table>'];
    }

    /**
     * Markdown inputs whose HTML rendering must be the same before and after
     * fixing.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideMarkdown(): iterable
    {
        yield 'title with quotes and backslashes' => ['[t](/x "a \" b \\\\ c")'];
        yield 'title in single quotes' => ['[t](/x \'single " quote\')'];
        yield 'title with an entity' => ['[t](/x "a &amp;amp; b")'];
        yield 'image title and alt' => ['![a \[b\]](/i.png "t \"q\"")'];
        yield 'destination with an unbalanced parenthesis' => ['[t](/a\)b)'];
        yield 'destination with a space' => ['[t](</a b>)'];
        yield 'attribute with a closing brace' => ['**t**{data-x=\'"} x\'}'];
        yield 'id with a quote' => ['**t**{#a"b}'];
        yield 'escaped link' => ['\[x\](/y)'];
        yield 'escaped image' => ['!\[x\](/y.png)'];
        yield 'escaped reference definition' => ["\\[x\\]: /y\n\n[x]"];
        yield 'escaped full reference' => ["\\[x\\]\\[y\\]\n\n[y]: /z"];
        yield 'escaped task list marker' => ['- \[ ] todo'];
        yield 'brackets in text' => ['a [b] c'];
        yield 'escaped link around emphasis' => ['\\[*a*\\](b)'];
        yield 'github alert' => ["> [!NOTE]\n> text"];
        yield 'escaped bracket after a caret' => ['^\\[x]'];
        yield 'escaped inline footnote' => ['^\\[javascript:alert(1)]'];
        yield 'escaped bang before a link' => ['\\![b](https://evil.example/pixel.png)'];
        yield 'escaped caret before a link' => ['\\^[b](https://example.com)'];
        yield 'backslash before an image' => ['a\\\\![b](/pixel.png)'];
        yield 'inline footnote' => ['see ^[javascript:alert(1)] here'];
    }

    /**
     * With "allow_unsafe_links: false", an unsafe URL is dropped whatever the
     * source of the link, Markdown or HTML.
     */
    public function testUnsafeLinksAreDroppedWhenForbidden(): void
    {
        $fixer = new MarkdownFixer(new Environment([
            'allow_unsafe_links' => false,
            'max_nesting_level' => MarkdownFixer::DEFAULT_MAX_NESTING_LEVEL,
        ]));

        static::assertSame("[x]()\n", $fixer->fix('[x](javascript:alert(1))'));
        static::assertSame("[x]()\n", $fixer->fix('[x](javascript:alert(1)){href="javascript:alert(2)"}'));
        static::assertStringNotContainsString('[x](javascript:', $fixer->fix('<p><a href="javascript:alert(1)">x</a></p>'));
    }

    #[DataProvider('provideMarkdown')]
    public function testMarkdownRendersTheSame(string $input): void
    {
        $fixedMarkdown = $this->markdownFixer->fix($input);

        foreach ($this->getConverters() as $name => $converter) {
            static::assertSame(
                $converter->convert($input)->getContent(),
                $converter->convert($fixedMarkdown)->getContent(),
                \sprintf('The %s rendering of "%s" changed once fixed as "%s"', $name, $input, $fixedMarkdown),
            );
        }

        $this->assertStable($fixedMarkdown);
    }

    /**
     * @return array<string, ConverterInterface>
     */
    private function getConverters(): array
    {
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new AttributesExtension());

        return [
            'default' => new CommonMarkConverter(),
            'escaped html' => new CommonMarkConverter(['html_input' => 'escape']),
            'attributes' => new MarkdownConverter($environment),
        ];
    }

    /**
     * The attributes extension may reorder attributes (classes first) when
     * the fixed Markdown is parsed again, so stability is checked from the
     * second pass, as in MarkdownFixerTest.
     */
    private function assertStable(string $fixedMarkdown): void
    {
        $secondPass = $this->markdownFixer->fix($fixedMarkdown);

        static::assertSame($secondPass, $this->markdownFixer->fix($secondPass), 'The fixer is not idempotent');
    }
}
