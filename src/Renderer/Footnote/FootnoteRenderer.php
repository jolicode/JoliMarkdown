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
use League\CommonMark\Reference\ReferenceParser;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\RegexHelper;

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

        if ('' !== $firstLine && $this->definesUnsafeLink($definition . ' ' . $firstLine)) {
            // without the footnote extension, it would define a link to an
            // unsafe URL: it is written on the next lines, after a blank line
            $otherBlocks = $firstLine . ('' !== trim($otherBlocks) ? "\n\n" . $otherBlocks : '');
            $firstLine = '';
        }

        if ('' !== $firstLine) {
            $definition .= ' ' . $firstLine;
        }

        if ('' !== trim($otherBlocks)) {
            // the following blocks are indented to stay in the footnote
            $indented = implode("\n", array_map(
                static fn (string $line): string => '' === trim($line) ? '' : '    ' . $line,
                explode("\n", $otherBlocks),
            ));

            // a blank line separates it from the next definition, and from
            // the label when the following lines would define a link with it
            $separator = '' !== $firstLine || $this->definesUnsafeLink($definition . "\n" . $indented) ? "\n\n" : "\n";

            return $definition . $separator . $indented . "\n";
        }

        // an emptied footnote is kept, so that its references still resolve
        return $definition;
    }

    /**
     * Whether the paragraph starting the markdown is read as the definition
     * of a link to an unsafe URL, where the footnote extension is not enabled.
     */
    private function definesUnsafeLink(string $markdown): bool
    {
        $parser = new ReferenceParser();

        foreach (explode("\n", $markdown) as $line) {
            if ('' === trim($line)) {
                break;
            }

            $parser->parse(ltrim($line));
        }

        foreach ($parser->getReferences() as $reference) {
            if (RegexHelper::isLinkPotentiallyUnsafe($reference->getDestination())) {
                return true;
            }
        }

        return false;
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
