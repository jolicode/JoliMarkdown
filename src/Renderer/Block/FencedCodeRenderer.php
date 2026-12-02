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

use JoliMarkdown\Renderer\AttributesTrait;
use JoliMarkdown\Renderer\CodeDelimiter;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

final class FencedCodeRenderer implements NodeRendererInterface
{
    use AttributesTrait;

    /**
     * @param FencedCode $node
     */
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        FencedCode::assertInstanceOf($node);

        $attrs = $node->data->getData('attributes');

        $infoWords = $node->getInfoWords();
        $language = '';
        if (0 !== \count($infoWords) && '' !== $infoWords[0]) {
            $attrs->append('class', 'language-' . $infoWords[0]);
            $language = $infoWords[0];
        }

        return $this->addAttributes($node, CodeDelimiter::fencedBlock($node->getLiteral(), $language));
    }
}
