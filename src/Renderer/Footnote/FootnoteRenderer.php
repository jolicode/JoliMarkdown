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

namespace JoliMarkdown\Renderer\Footnote;

use JoliMarkdown\Node\Block\CommonmarkContainer;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\Footnote\Node\Footnote;
use League\CommonMark\Extension\Footnote\Node\FootnoteBackref;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

final class FootnoteRenderer implements NodeRendererInterface
{
    /**
     * The labels of the inline footnotes ("^[text]") of each document.
     *
     * @var \WeakMap<Document, array<string, true>>
     */
    private \WeakMap $anonymousLabels;

    public function __construct()
    {
        $this->anonymousLabels = new \WeakMap();
    }

    /**
     * @param Footnote $node
     */
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): ?string
    {
        Footnote::assertInstanceOf($node);

        // written back inline by the FootnoteRefRenderer
        if ($this->isAnonymous($node)) {
            return '';
        }

        // the backrefs commonmark appends to the last block (or to the footnote
        // itself, when it is empty) are not content
        foreach ([...$node->iterator()] as $descendant) {
            if ($descendant instanceof FootnoteBackref) {
                $descendant->detach();
            }
        }

        $definition = "[^{$node->getReference()->getLabel()}]:";
        $blocks = [...$node->children()];

        if ([] === $blocks) {
            // kept, so that its references still resolve
            return $definition;
        }

        // a first paragraph is written on the line of the label
        $firstLine = '';

        if ($blocks[0] instanceof Paragraph) {
            $firstLine = trim($childRenderer->renderNodes($blocks[0]->children()));
            array_shift($blocks);
        } elseif ($blocks[0] instanceof HtmlBlock || $blocks[0] instanceof CommonmarkContainer) {
            // indented on the next line, it would be read as a paragraph the next time
            $html = trim($childRenderer->renderNodes([$blocks[0]]));

            if (!str_contains($html, "\n")) {
                $firstLine = $html;
                array_shift($blocks);
            }
        }

        $otherBlocks = [] !== $blocks ? trim($childRenderer->renderNodes($blocks), "\n") : '';

        if ('' !== $firstLine) {
            $definition .= ' ' . $firstLine;
        }

        if ('' !== trim($otherBlocks)) {
            // the following blocks are indented to stay in the footnote
            $indented = implode("\n", array_map(
                static fn (string $line): string => '' === trim($line) ? '' : '    ' . $line,
                explode("\n", $otherBlocks),
            ));

            // a blank line separates it from the next definition
            return $definition . ('' !== $firstLine ? "\n\n" : "\n") . $indented . "\n";
        }

        // an emptied footnote is kept, so that its references still resolve
        return $definition;
    }

    private function isAnonymous(Footnote $node): bool
    {
        $document = $node;

        while (null !== $document->parent()) {
            $document = $document->parent();
        }

        if (!$document instanceof Document) {
            return false;
        }

        if (!isset($this->anonymousLabels[$document])) {
            $labels = [];

            foreach ($document->iterator() as $child) {
                if ($child instanceof FootnoteRef && null !== $child->getContent()) {
                    $labels[$child->getReference()->getLabel()] = true;
                }
            }

            $this->anonymousLabels[$document] = $labels;
        }

        return isset($this->anonymousLabels[$document][$node->getReference()->getLabel()]);
    }
}
