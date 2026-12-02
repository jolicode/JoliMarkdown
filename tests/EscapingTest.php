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
 * attributes...) must not be able to break out of it.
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
     * HTML inputs whose attributes or text contain a payload that a browser
     * never interprets. The fixed Markdown must not turn it into HTML or into
     * a javascript: link.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideHtmlPayloads(): iterable
    {
        yield 'link title' => ['<p><a href="/x" title=\'a") &lt;img src=x onerror=alert(1)&gt; ("\'>t</a></p>'];
        yield 'image title' => ['<p><img src="/i.png" alt="alt" title=\'a") &lt;img src=x onerror=alert(1)&gt; ("\'></p>'];
        yield 'link title with a blank line' => ['<p><a href="/x" title="a&#10;&#10;&lt;img src=x onerror=alert(1)&gt;">t</a></p>'];
        yield 'attribute value' => ['<p><strong data-x=\'"} &lt;img src=x onerror=alert(1)&gt; {x="\'>t</strong></p>'];
        yield 'attribute value with both quote types' => ['<p><strong data-x=\'"} &#39;} &lt;img src=x onerror=alert(1)&gt; {x="\'>t</strong></p>'];
        yield 'attribute value with a blank line' => ['<p><strong data-x="a&#10;&#10;&lt;img src=x onerror=alert(1)&gt;">t</strong></p>'];
        yield 'id' => ['<p><strong id="a} &lt;img src=x onerror=alert(1)&gt; {b">t</strong></p>'];
        yield 'class' => ['<p><strong class=\'a"} &lt;img src=x onerror=alert(1)&gt; {b\'>t</strong></p>'];
        yield 'link destination' => ['<p><a href="/a) &lt;img src=x onerror=alert(1)&gt; (">t</a></p>'];
        yield 'image alt' => ['<p><img src="/a.png" alt="a](javascript:alert(1)) [b"></p>'];
        yield 'link text' => ['<p><a href="/x">a](javascript:alert(1)) [b</a></p>'];
        yield 'paragraph text' => ['<p>[x](javascript:alert(1))</p>'];
    }

    #[DataProvider('provideHtmlPayloads')]
    public function testHtmlPayloadDoesNotBreakOut(string $input): void
    {
        $fixedMarkdown = $this->markdownFixer->fix($input);

        foreach ($this->getConverters() as $name => $converter) {
            $this->assertNoActiveContent($converter->convert($fixedMarkdown)->getContent(), $name, $fixedMarkdown);
        }

        $this->assertStable($fixedMarkdown);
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
            'attributes' => new MarkdownConverter($environment),
        ];
    }

    private function assertNoActiveContent(string $html, string $converterName, string $markdown): void
    {
        $message = \sprintf("Active content rendered by the %s converter for:\n%s\n=== html ===\n%s", $converterName, $markdown, $html);

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
        libxml_clear_errors();

        foreach ($dom->getElementsByTagName('*') as $element) {
            foreach ($element->attributes ?? [] as $attribute) {
                static::assertStringStartsNotWith('on', strtolower($attribute->name), $message);
                static::assertStringStartsNotWith('javascript:', strtolower(trim($attribute->value)), $message);
            }
        }

        foreach ($dom->getElementsByTagName('img') as $image) {
            // the only images of the inputs have an absolute path
            static::assertStringStartsWith('/', $image->getAttribute('src'), $message);
        }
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
