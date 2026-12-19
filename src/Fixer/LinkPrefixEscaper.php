<?php

/*
 * This file is part of JoliCode's "markdown fixer" project.
 *
 * (c) JoliCode <coucou@jolicode.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JoliMarkdown\Fixer;

use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerInterface;

/**
 * A "!" or a "^" written right before a link or a footnote reference makes it
 * an image, loaded without any click, or an inline footnote; a "(" or a ":"
 * written right after a footnote reference ("[^1]") makes it a link or a
 * definition. Links are built by several fixers, from Markdown and from HTML:
 * their neighbours are checked once all the fixers ran, on the whole document.
 */
final class LinkPrefixEscaper
{
    public function escape(Document $document): void
    {
        foreach ($document->iterator() as $node) {
            if ($node instanceof FootnoteRef) {
                $this->escapeNeighbour($node, false, '/^[(:]/', ['(' => '&#40;', ':' => '&#58;']);
            } elseif (!$node instanceof Link) {
                continue;
            }

            $this->escapeNeighbour($node, true, '/[!^]$/', ['!' => '&#33;', '^' => '&#94;']);
        }
    }

    /**
     * @param array<string, string> $references
     */
    private function escapeNeighbour(Node $node, bool $before, string $pattern, array $references): void
    {
        $neighbour = $before ? $node->previous() : $node->next();

        // an empty text or code span renders nothing: what is next to it is
        // written next to the node
        while (($neighbour instanceof Text || $neighbour instanceof Code) && '' === $neighbour->getLiteral()) {
            $neighbour = $before ? $neighbour->previous() : $neighbour->next();
        }

        if (!$neighbour instanceof StringContainerInterface || $neighbour instanceof Code) {
            return;
        }

        $literal = $neighbour->getLiteral();

        if (1 !== preg_match($pattern, $literal, $matches, \PREG_OFFSET_CAPTURE)) {
            return;
        }

        [$character, $offset] = $matches[0];

        if ($neighbour instanceof Text) {
            // the backslashes of a fixed text are doubled: an even number of
            // them before the last character leaves it unescaped
            if (!$before || preg_match('/(?<!\\\\)(?:\\\\\\\\)*+.$/', $literal)) {
                $neighbour->setLiteral(substr($literal, 0, $offset) . '\\' . substr($literal, $offset));
            }
        } else {
            // HTML written as is: a character reference holds in HTML too
            $neighbour->setLiteral(substr($literal, 0, $offset) . $references[$character] . substr($literal, $offset + 1));
        }
    }
}
