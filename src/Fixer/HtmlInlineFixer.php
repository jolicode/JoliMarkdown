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

use JoliMarkdown\Node\Inline\CommonmarkContainer;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Node\Inline\AbstractInline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;

class HtmlInlineFixer extends HtmlBlockFixer
{
    public function getName(): string
    {
        return 'HtmlInline';
    }

    public function supports(Node $node): bool
    {
        return $node instanceof HtmlInline;
    }

    public function fix(Node $node): ?iterable
    {
        if ($node instanceof HtmlInline) {
            return $this->fixHtmlInline($node);
        }

        return null;
    }

    protected function buildCommonMarkContainer(string $literal, array $attributes = []): Node
    {
        $node = new CommonmarkContainer($literal);
        $node->data['attributes'] = $attributes;

        return $node;
    }

    protected function createCommentNode(string $text): Node
    {
        return new HtmlInline('<!--' . $this->inertCommentData($text) . '-->');
    }

    /**
     * @return iterable<Node>|null
     */
    private function fixHtmlInline(HtmlInline $node): ?iterable
    {
        if (null === $node->parent() || $this->isKeptAsIs($node)) {
            // the node has been removed, or belongs to HTML kept as is
            return null;
        }

        // search for adjacent HtmlBlock nodes
        $literal = [$node->getLiteral()];

        if ($this->closes($literal)) {
            // self-closing html block
            return $this->fixAndReplace($literal, $node);
        }

        // search for the tag name
        preg_match('/^<([^\s>]+).*>$/', $node->getLiteral(), $matches);

        if (!isset($matches[1])) {
            // this is a tag not a tag
            return $this->fixAndReplace($literal, $node);
        }

        $closingNodes = [$node];
        $nodesReplacements = [];
        $currentNode = $node;
        $isClosed = false;
        $tracker = new HtmlTagTracker();
        $tracker->append($this->normalizeTagSpaces($literal[0]));
        $attempts = 0;

        while (!$isClosed && ($currentNode = $currentNode->next())) {
            if ($currentNode instanceof AbstractInline) {
                if ($currentNode instanceof HtmlInline) {
                    $this->appendToLiteral($literal, $currentNode->getLiteral(), $tracker);
                    $closingNodes[] = $currentNode;

                    if ($this->closesTracked($literal, $tracker, $attempts)) {
                        $isClosed = true;
                    }
                } elseif ($currentNode instanceof Text) {
                    // the literal may be kept as is (see fixAndReplace())
                    $this->appendToLiteral($literal, $this->encodeInertText($currentNode->getLiteral()), $tracker);
                    $closingNodes[] = $currentNode;
                } else {
                    $key = $this->newPlaceholderKey();
                    $nodesReplacements[$key] = $currentNode;
                    $this->appendToLiteral($literal, $key, $tracker);
                }
            }
        }

        if (!$isClosed) {
            $this->logger->info(\sprintf('<%s> tag is NOT closed', $matches[1]));
        }

        $this->nodesReplacements = $nodesReplacements;

        try {
            $fixedNodes = $this->fixAndReplace(
                $literal,
                nodes: $closingNodes,
                separator: ''
            );
        } finally {
            $this->nodesReplacements = [];
        }

        if (null !== $fixedNodes) {
            // the parts of the split nodes go through the fixers that follow
            $fixedNodes = $this->applyReplacementNodes($fixedNodes, $nodesReplacements);
        }

        return $fixedNodes;
    }
}
