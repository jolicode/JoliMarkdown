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

use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\Config\ConfigurationAwareInterface;
use League\Config\ConfigurationInterface;

final class FootnoteRefRenderer implements NodeRendererInterface, ConfigurationAwareInterface
{
    private ConfigurationInterface $config;

    /**
     * @param FootnoteRef $node
     */
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        FootnoteRef::assertInstanceOf($node);

        // an inline footnote ("^[text]") stays inline: its text, written as a
        // footnote definition, could otherwise become a link reference definition
        if (null !== $node->getContent()) {
            return "^[{$node->getContent()}]";
        }

        return "[^{$this->getLabel($node)}]";
    }

    public function setConfiguration(ConfigurationInterface $configuration): void
    {
        $this->config = $configuration;
    }

    /**
     * commonmark renames a second reference "label__2": the destination keeps the label.
     */
    private function getLabel(FootnoteRef $node): string
    {
        $reference = $node->getReference();
        $prefix = '#' . $this->config->get('footnote/footnote_id_prefix');

        if (str_starts_with($reference->getDestination(), $prefix) && \strlen($reference->getDestination()) > \strlen($prefix)) {
            return substr($reference->getDestination(), \strlen($prefix));
        }

        return $reference->getLabel();
    }
}
