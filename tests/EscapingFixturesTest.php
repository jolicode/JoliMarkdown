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
use League\CommonMark\Extension\Footnote\FootnoteExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Util\RegexHelper;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each tests/data/escaping/<category>/<name>-in.md is fixed and compared to
 * <name>-out.md, or <name>-out.libxml-2.14.md with libxml 2.14 or later if
 * it exists. The fixed Markdown must also be stable, and render no more
 * active content than the input, whatever the renderer: see README.md there.
 *
 * @internal
 */
#[CoversNothing()]
final class EscapingFixturesTest extends TestCase
{
    private const DIRECTORY = __DIR__ . '/data/escaping';

    private MarkdownFixer $markdownFixer;

    protected function setUp(): void
    {
        $this->markdownFixer = new MarkdownFixer();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFixtures(): iterable
    {
        foreach (glob(self::DIRECTORY . '/*/*-in.md') ?: [] as $inputFile) {
            $name = substr($inputFile, \strlen(self::DIRECTORY) + 1, -\strlen('-in.md'));

            $outputFile = self::DIRECTORY . '/' . $name . '-out.libxml-2.14.md';

            // libxml 2.14 tokenizes HTML as HTML5 does: it closes "<!-->" or "<!--->" itself
            if (\LIBXML_VERSION < 21400 || !file_exists($outputFile)) {
                $outputFile = self::DIRECTORY . '/' . $name . '-out.md';
            }

            yield $name => [
                (string) file_get_contents($inputFile),
                (string) file_get_contents($outputFile),
            ];
        }
    }

    #[DataProvider('provideFixtures')]
    public function testFixture(string $input, string $expectedMarkdown): void
    {
        $fixedMarkdown = $this->markdownFixer->fix($input);

        static::assertSame($expectedMarkdown, $fixedMarkdown, 'Unexpected fixed Markdown');

        // stable from the second pass at most
        $secondPass = $this->markdownFixer->fix($fixedMarkdown);
        static::assertSame($secondPass, $this->markdownFixer->fix($secondPass), 'The fixer is not idempotent');

        foreach (self::getConverters() as $name => [$converter, $htmlAllowed]) {
            $before = $this->countActiveContent($converter->convert($input)->getContent(), $htmlAllowed);
            $after = $this->countActiveContent($converter->convert($fixedMarkdown)->getContent(), $htmlAllowed);

            foreach ($after as $kind => $count) {
                static::assertLessThanOrEqual(
                    $before[$kind],
                    $count,
                    \sprintf("The %s renderer renders more \"%s\" once fixed:\n%s", $name, $kind, $fixedMarkdown),
                );
            }
        }
    }

    /**
     * @return array<string, array{ConverterInterface, bool}> the converters, and whether they render raw HTML
     */
    private static function getConverters(): array
    {
        $attributes = new Environment();
        $attributes->addExtension(new CommonMarkCoreExtension());
        $attributes->addExtension(new AttributesExtension());

        $full = new Environment();
        $full->addExtension(new CommonMarkCoreExtension());
        $full->addExtension(new FootnoteExtension());
        $full->addExtension(new TaskListExtension());

        return [
            'default' => [new CommonMarkConverter(), true],
            'escaped html' => [new CommonMarkConverter(['html_input' => 'escape']), false],
            'attributes' => [new MarkdownConverter($attributes), true],
            'footnotes and task lists' => [new MarkdownConverter($full), true],
        ];
    }

    /**
     * Counts what a browser would run or load, or what makes a click go
     * elsewhere. Links, images, task list checkboxes and footnotes are only
     * counted for renderers that render raw HTML: the others turn an HTML link
     * into a Markdown one, which is fine as long as its URL is safe.
     *
     * @return array<string, int>
     */
    private function countActiveContent(string $html, bool $htmlAllowed): array
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
        libxml_clear_errors();

        $counts = ['event handler' => 0, 'unsafe url' => 0, 'script' => 0];

        foreach ($dom->getElementsByTagName('*') as $element) {
            $tagName = strtolower($element->tagName);

            if (\in_array($tagName, ['script', 'iframe', 'object', 'embed'], true)) {
                ++$counts['script'];
            }

            foreach ($element->attributes ?? [] as $attribute) {
                $name = strtolower($attribute->name);

                if (str_starts_with($name, 'on')) {
                    ++$counts['event handler'];
                } elseif (
                    \in_array($name, ['href', 'src', 'action', 'formaction', 'xlink:href'], true)
                    // browsers drop the control characters and spaces of a URL
                    && RegexHelper::isLinkPotentiallyUnsafe((string) preg_replace('/[\x00-\x20]+/', '', $attribute->value))
                ) {
                    ++$counts['unsafe url'];
                }
            }
        }

        if ($htmlAllowed) {
            $xpath = new \DOMXPath($dom);
            // footnote links point inside the document, the renderer adds a backref to the last paragraph
            $counts['link'] = (int) $xpath->evaluate('count(//a[not(contains(@class, "footnote-"))])');
            $counts['image'] = $dom->getElementsByTagName('img')->length;
            $counts['checkbox'] = (int) $xpath->evaluate('count(//input[@type="checkbox"])');
            $counts['footnote'] = (int) $xpath->evaluate('count(//*[contains(@class, "footnote-ref")])');
        }

        return $counts;
    }
}
