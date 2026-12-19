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
use JoliMarkdown\Renderer\MarkdownEscaper;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\RegexHelper;
use League\Config\ConfigurationAwareInterface;
use League\Config\ConfigurationInterface;

final class LinkRenderer implements NodeRendererInterface, ConfigurationAwareInterface
{
    use AttributesTrait;

    private ConfigurationInterface $config;

    /**
     * @param Link $node
     */
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Link::assertInstanceOf($node);

        $forbidUnsafeLinks = !$this->config->get('allow_unsafe_links');
        $alt = $childRenderer->renderNodes($node->children());

        if (str_starts_with($alt, '^') && !$node->firstChild() instanceof FootnoteRef) {
            // "[^text]" is a footnote reference, when it is defined (an
            // inline footnote, "^[text]", must keep its caret)
            $alt = '\\' . $alt;
        }

        // never fall back to the raw "href" attribute of a link that came from
        // HTML: it is the unsafe URL itself
        $url = $forbidUnsafeLinks && RegexHelper::isLinkPotentiallyUnsafe($node->getUrl()) ? '' : $node->getUrl();
        $href = MarkdownEscaper::linkDestination($url);

        if (($title = $this->getNativeTitle($node)) !== null) {
            $title = MarkdownEscaper::linkTitle($title);
            $href = '' !== $href ? $href : '<>';
            $content = "[$alt]({$href} \"{$title}\")";
        } else {
            $content = "[$alt]({$href})";
        }

        return $this->addAttributes($node, $content);
    }

    public function setConfiguration(ConfigurationInterface $configuration): void
    {
        $this->config = $configuration;
    }
}
