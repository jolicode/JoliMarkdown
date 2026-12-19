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

namespace JoliMarkdown\Renderer\Inline;

use JoliMarkdown\Renderer\AttributesTrait;
use JoliMarkdown\Renderer\CodeDelimiter;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

final class CodeRenderer implements NodeRendererInterface
{
    use AttributesTrait;

    /**
     * @param Code $node
     */
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Code::assertInstanceOf($node);

        // the backtick strings of adjacent code spans would make one: these
        // are rendered as a single code span, up to one with attributes
        $previous = $node->previous();

        if ($previous instanceof Code && '' === $this->renderAttributes($previous)) {
            return '';
        }

        $literal = $node->getLiteral();
        $last = $node;

        while ('' === $this->renderAttributes($last) && ($next = $last->next()) instanceof Code) {
            $literal .= $next->getLiteral();
            $last = $next;
        }

        if ('' === $literal) {
            // an empty code span can not be written: its backticks would be
            // left unmatched, and could match a following code span
            return $this->addAttributes($last, '' === $this->renderAttributes($last) ? '' : '` `');
        }

        return $this->addAttributes($last, CodeDelimiter::span($literal));
    }
}
