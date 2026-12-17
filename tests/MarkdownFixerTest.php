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
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Attributes\AttributesExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\DefaultAttributes\DefaultAttributesExtension;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\Footnote\FootnoteExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;
use League\CommonMark\Util\HtmlFilter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing()]
final class MarkdownFixerTest extends TestCase
{
    private MarkdownFixer $markdownFixer;
    private MarkdownParser $docParser;
    private HtmlRenderer $htmlRenderer;

    protected function setUp(): void
    {
        $fixerEnvironment = new Environment([
            'joli_markdown' => [
                'internal_domains' => [
                    'internaldomain.com',
                    'www.internaldomain.com',
                ],
                'prefer_asterisk_over_underscore' => true,
                'unordered_list_marker' => '-', // or '*'
            ],
        ]);
        $this->markdownFixer = new MarkdownFixer(environment: $fixerEnvironment);

        $environment = new Environment([
            'html_input' => HtmlFilter::ALLOW,
            'allow_unsafe_links' => true,
            'max_nesting_level' => 1000,
            'renderer' => [
                'block_separator' => "\n",
                'inner_separator' => "\n",
                'soft_break' => "\n",
            ],
            'external_link' => [
                'internal_hosts' => ['internaldomain.com'],
                'nofollow' => 'external',
                'noopener' => 'external',
                'noreferrer' => 'external',
            ],
            'default_attributes' => [
                Image::class => [
                    'loading' => 'lazy',
                    'decoding' => 'async',
                ],
            ],
        ]);
        $environment->addExtension(new FootnoteExtension());
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addExtension(new ExternalLinkExtension());
        $environment->addExtension(new DefaultAttributesExtension());
        $environment->addExtension(new AttributesExtension());
        $this->docParser = new MarkdownParser($environment);
        $this->htmlRenderer = new HtmlRenderer($environment);
    }

    #[DataProvider('dataProvider')]
    public function testFixer(string $inputMarkdown, string $expectedMarkdown, string $convertedHtml, string $testName): void
    {
        $this->assertFixMarkdown($inputMarkdown, $expectedMarkdown, $testName);
    }

    #[DataProvider('dataProvider')]
    public function testRenderer(string $inputMarkdown, string $expectedMarkdown, string $expectedHtml, string $testName): void
    {
        $this->assertConvertToHtml($expectedMarkdown, $expectedHtml, $testName);
    }

    /**
     * Code contents containing backticks must not close their code block or
     * code span early, which would turn inert code into live markdown or HTML.
     */
    #[DataProvider('codeDelimitersProvider')]
    public function testCodeDelimitersKeepCodeInert(string $inputMarkdown, bool $sameHtml): void
    {
        $converter = new CommonMarkConverter();
        $fixedMarkdown = $this->markdownFixer->fix($inputMarkdown);

        static::assertSame($fixedMarkdown, $this->markdownFixer->fix($fixedMarkdown), 'The fixer must be idempotent');

        $inputHtml = $converter->convert($inputMarkdown)->getContent();
        $fixedHtml = $converter->convert($fixedMarkdown)->getContent();

        static::assertStringNotContainsString('<img', $inputHtml);
        static::assertStringNotContainsString('<img', $fixedHtml);

        if ($sameHtml) {
            static::assertSame($inputHtml, $fixedHtml);
        }
    }

    public static function codeDelimitersProvider(): iterable
    {
        yield 'fenced code containing a fence' => ["````\n```\n<img src=x onerror=alert(1)>\n```\n````\n", true];
        yield 'tilde fenced code containing a fence' => ["~~~\n````\n<img src=x onerror=alert(1)>\n````\n~~~\n", true];
        yield 'indented code containing a fence' => ["    ```\n    <img src=x onerror=alert(1)>\n    ```\n", true];
        yield 'fenced code in a blockquote' => ["> ````php\n> ```\n> <img src=x onerror=alert(1)>\n> ```\n> ````\n", true];
        yield 'code span containing backticks' => ["a `` x` <img src=x onerror=alert(1)> `y `` b\n", true];
        yield 'code span starting and ending with backticks' => ["a ``` ``<img src=x onerror=alert(1)>`` ``` b\n", true];
        yield 'code span padded with spaces' => ["a `  <img src=x onerror=alert(1)>  ` b\n", true];
        // the HTML converted to markdown differs by whitespace only (the line endings of the code)
        yield 'html code containing backticks' => ["<p><code>x` &lt;img src=x onerror=alert(1)&gt; `y</code></p>\n", false];
        yield 'html code containing a line ending' => ["<p><code>x\n&lt;div&gt;&lt;img src=x onerror=alert(1)&gt;</code></p>\n", false];
        yield 'html pre containing a fence' => ["<pre><code>```\n&lt;img src=x onerror=alert(1)&gt;\n```</code></pre>\n", false];
        yield 'html pre with a backtick in its language' => ["<pre><code class=\"language-a`b\">```\n&lt;img src=x onerror=alert(1)&gt;\n```</code></pre>\n", false];
    }

    /**
     * Only URLs whose host is exactly an internal domain are made relative,
     * and only when the result is a path of the site.
     */
    #[DataProvider('internalUrlProvider')]
    public function testInternalDomainsOnlyMakeSitePathsRelative(string $url, string $expectedUrl): void
    {
        $markdownFixer = new MarkdownFixer(environment: new Environment([
            'joli_markdown' => ['internal_domains' => ['example.com']],
        ]));

        static::assertSame(\sprintf("[a](%s)\n", $expectedUrl), $markdownFixer->fix(\sprintf('[a](%s)', $url)));
        static::assertSame(\sprintf("![a](%s)\n", $expectedUrl), $markdownFixer->fix(\sprintf('![a](%s)', $url)));
    }

    public static function internalUrlProvider(): iterable
    {
        yield 'path' => ['https://example.com/a', '/a'];
        yield 'http' => ['http://example.com/a', '/a'];
        yield 'protocol-relative' => ['//example.com/a', '/a'];
        yield 'uppercase' => ['HTTPS://EXAMPLE.COM/a', '/a'];
        yield 'domain only' => ['https://example.com', '/'];
        yield 'domain and query' => ['https://example.com?q', '/?q'];
        yield 'domain and fragment' => ['https://example.com#f', '/#f'];
        yield 'javascript in the path' => ['https://example.com/javascript:alert(1)', '/javascript:alert(1)'];
        yield 'data in the path' => ['https://example.com/data:text/html;base64,PHNjcmlwdD4=', '/data:text/html;base64,PHNjcmlwdD4='];
        yield 'domain glued to a scheme' => ['https://example.comjavascript:alert(1)', 'https://example.comjavascript:alert(1)'];
        yield 'subdomain of another host' => ['https://example.com.evil.net/x', 'https://example.com.evil.net/x'];
        yield 'path starting with slashes' => ['https://example.com///evil.net/x', 'https://example.com///evil.net/x'];
        yield 'path starting with a backslash, percent-encoded by the parser' => ['https://example.com/\evil.net/x', '/%5Cevil.net/x'];
        yield 'other domain' => ['https://exampleXcom/a', 'https://exampleXcom/a'];
    }

    /**
     * Small inputs that used to throw: the fixer must return Markdown, and
     * fixing it again must not change it.
     */
    #[DataProvider('unexpectedInputProvider')]
    public function testUnexpectedInputDoesNotThrow(string $input, string $expectedMarkdown): void
    {
        $fixedMarkdown = $this->markdownFixer->fix($input);

        static::assertSame($expectedMarkdown, $fixedMarkdown);
        static::assertSame($fixedMarkdown, $this->markdownFixer->fix($fixedMarkdown));
    }

    public static function unexpectedInputProvider(): iterable
    {
        yield 'block tag in emphasis' => ['*<h1>*', "*<h1>*\n"];
        yield 'block tag in a link text' => ['[<h1>](x)', "[<h1>](/x)\n"];
        yield 'block tag with markdown in emphasis' => ['*a <h2>**x**</h2> c*', "*a <h2>**x**</h2> c*\n"];
        yield 'footnote made only of HTML' => ["[^1]: <x>\n\n[^1]", "[^1]\n\n[^1]: <x></x>\n"];
        yield 'invalid UTF-8' => ["a\xFF b", "a? b\n"];
    }

    public static function dataProvider(): iterable
    {
        foreach (glob(__DIR__ . '/data/*-in.md') as $markdownFile) {
            $testName = basename((string) $markdownFile, '-in.md');
            $inputMarkdown = file_get_contents($markdownFile);
            $expectedMarkdown = file_get_contents(__DIR__ . '/data/' . $testName . '-out.md');
            $expectedHtml = file_get_contents(__DIR__ . '/data/' . $testName . '-out.html');

            yield [$inputMarkdown, $expectedMarkdown, $expectedHtml, $testName];
        }
    }

    protected function assertFixMarkdown(string $inputMarkdown, string $expectedMarkdown, string $testName): void
    {
        $fixedMarkdown = $this->markdownFixer->fix($inputMarkdown);

        static::assertSame($expectedMarkdown, $fixedMarkdown, \sprintf('Unexpected result for "%s" test', $testName));

        $lastMarkdown = $fixedMarkdown;
        $i = 0;

        while ($i < 3) {
            $previousMarkdown = $lastMarkdown;
            $lastMarkdown = $this->markdownFixer->fix($previousMarkdown);

            ++$i;
        }
        static::assertSame($lastMarkdown, $previousMarkdown, \sprintf('Unexpected multi-pass result for "%s" test', $testName));
    }

    protected function assertConvertToHtml(string $markdown, string $expectedHtml, string $testName): void
    {
        $document = $this->docParser->parse($markdown);
        $actualHtml = $this->htmlRenderer->renderDocument($document)->getContent();

        $failureMessage = \sprintf('Unexpected result for "%s" test', $testName);
        $failureMessage .= "\n=== markdown ===============\n" . $markdown;
        $failureMessage .= "\n=== expected ===============\n" . $expectedHtml . '(strlen=' . mb_strlen($expectedHtml) . ')';
        $failureMessage .= "\n=== got ====================\n" . $actualHtml . '(strlen=' . mb_strlen($actualHtml) . ')';

        static::assertSame($expectedHtml, $actualHtml, $failureMessage);
    }
}
