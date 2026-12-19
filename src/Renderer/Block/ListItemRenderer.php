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

use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Util\RegexHelper;

final class ListItemRenderer implements \League\CommonMark\Renderer\NodeRendererInterface
{
    /**
     * A blank line kept in a list item, written by the outermost list: the
     * blank lines of the rendered blocks are dropped, to keep the list tight.
     * Commonmark replaces the NUL characters of its input, so the marker can
     * not come from it.
     */
    public const BLANK_LINE = "\0LIST_BLANK_LINE";

    /**
     * @param ListItem $node
     */
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        ListItem::assertInstanceOf($node);

        $content = [];
        $endsAtBlankLine = false;
        $previous = null;

        foreach ($node->children() as $child) {
            $lines = array_values(array_filter(
                array_map(rtrim(...), explode("\n", $childRenderer->renderNodes([$child]))),
                static fn (string $line): bool => '' !== trim($line),
            ));

            if ([] === $lines) {
                continue;
            }

            if ($endsAtBlankLine) {
                // only a blank line ends this HTML block, which would hold the next block otherwise
                $content[] = self::BLANK_LINE;
            } elseif ($previous instanceof Paragraph && $child instanceof ThematicBreak) {
                // right under a paragraph, it would be the underline of a setext heading
                $content[] = self::BLANK_LINE;
            }

            if ([] === $content && $child instanceof ThematicBreak && '---' === $lines[0]) {
                // "- ---" is a thematic break, not an item that holds one
                $lines[0] = '***';
            }

            $previous = $child;
            $content = [...$content, ...$lines];
            $endsAtBlankLine = 1 === preg_match(RegexHelper::getHtmlBlockOpenRegex(HtmlBlock::TYPE_6_BLOCK_ELEMENT), $lines[0])
                || 1 === preg_match(RegexHelper::getHtmlBlockOpenRegex(HtmlBlock::TYPE_7_MISC_ELEMENT), $lines[0]);
        }

        if (\array_key_exists(0, $content)) {
            $content[0] = 'LIST_BULLET_POINT' . $content[0];
        }

        return implode("\n", $content);
    }
}
