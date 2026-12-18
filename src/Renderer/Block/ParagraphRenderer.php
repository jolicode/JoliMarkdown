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

namespace JoliMarkdown\Renderer\Block;

use JoliMarkdown\Node\Block\CommonmarkContainer as BlockCommonmarkContainer;
use JoliMarkdown\Node\Inline\CommonmarkContainer;
use JoliMarkdown\Renderer\AttributesTrait;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Block\TightBlockInterface;
use League\CommonMark\Node\Inline\AbstractInline;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\RegexHelper;

final class ParagraphRenderer implements NodeRendererInterface
{
    use AttributesTrait;

    /**
     * @param Paragraph $node
     */
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Paragraph::assertInstanceOf($node);

        $content = $this->holdsOnlyInlines($node)
            ? self::keepLinesInParagraph($childRenderer->renderNodes($node->children()), self::isOnlyHtml([...$node->children()]))
            : $this->renderWithBlocks($node, $childRenderer);

        if ($this->inTightList($node)) {
            return $content;
        }

        return $this->addAttributes($node, $content . "\n");
    }

    /**
     * Keeps each line of the content in the paragraph: a line could start a
     * block once a node before it is written as nothing (an empty code span or
     * span) or as spaces, or once its text is unescaped (an entity). The spaces
     * around a line are dropped (the hard breaks are written as backslashes,
     * trailing spaces could only add one), an empty line is dropped, a line that would start an HTML block is preceded by
     * a space reference, unless the content is only HTML, and the character
     * that would start another block is escaped.
     */
    public static function keepLinesInParagraph(string $content, bool $isOnlyHtml = false): string
    {
        if (!preg_match('/(?:^|\n)(?:[ \t<#>+*=_~-]|\d|\n|$)|[ \t](?:\n|$)/', $content)) {
            return $content;
        }

        $lines = [];

        foreach (explode("\n", $content) as $line) {
            $line = trim($line, " \t");

            if ('' === $line) {
                continue;
            }

            if (!$isOnlyHtml && self::startsHtmlBlock($line, [] === $lines)) {
                $line = '&#32;' . $line;
            } elseif (preg_match('/^(?:#{1,6}(?:[ \t]|$)|>|[-+*](?:[ \t]|$)|(?:\*[ \t]*){3,}$|(?:_[ \t]*){3,}$|(?:-[ \t]*)+$|=+[ \t]*$|~{3,})/', $line)) {
                $line = '\\' . $line;
            } elseif (preg_match('/^(\d{1,9})([.)])(?=[ \t]|$)/', $line, $matches)) {
                $line = $matches[1] . '\\' . substr($line, \strlen($matches[1]));
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * Whether the line starts an HTML block: only the first line of a
     * paragraph can start one of the 7th kind (a lone tag).
     */
    private static function startsHtmlBlock(string $line, bool $isFirstLine): bool
    {
        if ('<' !== $line[0]) {
            return false;
        }

        for ($type = HtmlBlock::TYPE_1_CODE_CONTAINER; $type <= HtmlBlock::TYPE_7_MISC_ELEMENT; ++$type) {
            if ((HtmlBlock::TYPE_7_MISC_ELEMENT !== $type || $isFirstLine) && preg_match(RegexHelper::getHtmlBlockOpenRegex($type), $line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Writes the blocks that the fixers put in the paragraph, and the inline
     * nodes between them, apart with blank lines: a lone tag before a block
     * would start an HTML block that holds it, and a line after a list would
     * continue its last item. Inline nodes made only of HTML are kept as is,
     * the others are kept in a paragraph.
     */
    private function renderWithBlocks(Paragraph $node, ChildNodeRendererInterface $childRenderer): string
    {
        $parts = [];
        $inlines = [];
        $flush = static function () use (&$parts, &$inlines, $childRenderer): void {
            $text = trim($childRenderer->renderNodes($inlines), "\n");
            $onlyHtml = self::isOnlyHtml($inlines);
            $inlines = [];

            if ('' !== trim($text)) {
                $parts[] = self::keepLinesInParagraph($text, $onlyHtml);
            }
        };

        foreach ($node->children() as $child) {
            // the fixers also write inline HTML as a block container
            if ($child instanceof AbstractInline || $child instanceof BlockCommonmarkContainer) {
                $inlines[] = $child;

                continue;
            }

            $flush();
            $block = trim($childRenderer->renderNodes([$child]), "\n");

            if ('' !== trim($block)) {
                if ($child instanceof ThematicBreak && [] !== $parts && $this->isInListItem($node)) {
                    // a list item drops the blank lines of its blocks: right under
                    // a text, the break would be the underline of a setext heading
                    $block = ListItemRenderer::BLANK_LINE . "\n" . $block;
                }

                $parts[] = $block;
            }
        }

        $flush();

        return implode("\n\n", $parts);
    }

    /**
     * Whether the nodes are only HTML, written as is: whether they start an
     * HTML block or not, they are HTML.
     *
     * @param list<Node> $nodes
     */
    private static function isOnlyHtml(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!$node instanceof CommonmarkContainer && !$node instanceof BlockCommonmarkContainer) {
                return false;
            }
        }

        return [] !== $nodes;
    }

    /**
     * Whether the paragraph holds only inline nodes: the fixers also put
     * blocks in paragraphs, written on lines of their own.
     */
    private function holdsOnlyInlines(Paragraph $node): bool
    {
        foreach ($node->children() as $child) {
            if (!$child instanceof AbstractInline) {
                return false;
            }
        }

        return true;
    }

    private function isInListItem(Paragraph $node): bool
    {
        for ($parent = $node->parent(); null !== $parent; $parent = $parent->parent()) {
            if ($parent instanceof ListItem) {
                return true;
            }
        }

        return false;
    }

    private function inTightList(Paragraph $node): bool
    {
        // Only check up to two (2) levels above this for tightness
        $i = 2;
        while (($node = $node->parent()) && $i--) {
            if ($node instanceof TightBlockInterface) {
                return $node->isTight();
            }
        }

        return false;
    }
}
