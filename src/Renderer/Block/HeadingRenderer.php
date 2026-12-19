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
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

final class HeadingRenderer implements NodeRendererInterface
{
    use AttributesTrait;

    /**
     * @param Heading $node
     */
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Heading::assertInstanceOf($node);

        $level = str_repeat('#', $node->getLevel());

        // the lines of a setext heading: an ATX heading ends at the end of its line
        $content = rtrim((string) preg_replace('/[ \t]*\\\\?\n[ \t]*/', ' ', $childRenderer->renderNodes($node->children())), ' ');

        return $this->addAttributes($node, "$level $content\n");
    }
}
