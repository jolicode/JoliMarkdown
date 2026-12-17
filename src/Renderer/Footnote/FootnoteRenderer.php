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
     * The data key of the link that the input defines with the label of the
     * footnote, where the footnote extension is not enabled, as definedLink()
     * gives it: set by the MarkdownFixer.
     */
    public const SOURCE_LINK = 'joli_markdown_source_link';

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
            // kept, so that its references still resolve; the blank line keeps
            // the next definition from becoming its destination
            return $definition . "\n";
        }

        // a first paragraph is written on the line of the label if it started
        // there in the input, and defines no other link than the input, where
        // the footnote extension is not enabled: elsewhere, it could have been
        // an indented code block there, or another link definition
        $firstLine = '';

        if ($blocks[0] instanceof Paragraph && null !== $node->getStartLine() && $blocks[0]->getStartLine() === $node->getStartLine()) {
            $firstLine = trim($childRenderer->renderNodes($blocks[0]->children()));

            if ($this->definesAnotherLink($node, $definition . ' ' . $firstLine)) {
                $firstLine = '';
            } else {
                array_shift($blocks);
            }
        }

        if ('' !== $firstLine) {
            $definition .= ' ' . $firstLine;
        }

        $otherBlocks = [] !== $blocks ? trim($childRenderer->renderNodes($blocks), "\n") : '';

        if ('' === trim($otherBlocks)) {
            return $definition;
        }

        // the following blocks are indented to stay in the footnote, after a
        // blank line: where the footnote extension is not enabled, they are an
        // indented code block, and the label defines no link
        $indented = implode("\n", array_map(
            static fn (string $line): string => '' === trim($line) ? '' : '    ' . $line,
            explode("\n", $otherBlocks),
        ));

        return $definition . "\n\n" . $indented . "\n";
    }

    /**
     * The link that the definition of the footnote defines where the footnote
     * extension is not enabled, as "destination\ntitle", if any.
     */
    public static function definedLink(string $markdown): ?string
    {
        $parser = new ReferenceParser();

        foreach (explode("\n", $markdown) as $line) {
            if ('' === trim($line)) {
                break;
            }

            $parser->parse($line);
        }

        foreach ($parser->getReferences() as $reference) {
            return $reference->getDestination() . "\n" . $reference->getTitle();
        }

        return null;
    }

    /**
     * Whether the markdown, where the footnote extension is not enabled,
     * defines a link that the input does not define (a footnote whose HTML is
     * stripped, for instance), or a link to an unsafe URL.
     */
    private function definesAnotherLink(Footnote $node, string $markdown): bool
    {
        $link = self::definedLink($markdown);

        if (null === $link) {
            return false;
        }

        return RegexHelper::isLinkPotentiallyUnsafe((string) strstr($link, "\n", true))
            || $link !== $node->data->get(self::SOURCE_LINK, null);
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
