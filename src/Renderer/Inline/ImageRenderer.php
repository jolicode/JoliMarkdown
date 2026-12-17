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

use JoliMarkdown\Node\Inline\CommonmarkContainer;
use JoliMarkdown\Renderer\AttributesTrait;
use JoliMarkdown\Renderer\MarkdownEscaper;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\RegexHelper;
use League\Config\ConfigurationAwareInterface;
use League\Config\ConfigurationInterface;

final class ImageRenderer implements NodeRendererInterface, ConfigurationAwareInterface
{
    use AttributesTrait;

    private ConfigurationInterface $config;

    /**
     * @param Image $node
     */
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Image::assertInstanceOf($node);

        $attrs = $node->data->get('attributes');

        $forbidUnsafeLinks = !$this->config->get('allow_unsafe_links');
        if ($forbidUnsafeLinks && RegexHelper::isLinkPotentiallyUnsafe($node->getUrl())) {
            $attrs['src'] = '';
        } else {
            $attrs['src'] = $node->getUrl();
        }

        $alt = MarkdownEscaper::linkLabel($this->renderDescription($node));
        $src = MarkdownEscaper::linkDestination($attrs['src']);

        if (($title = $this->getNativeTitle($node)) !== null) {
            $title = MarkdownEscaper::linkTitle($title);
            $src = '' !== $src ? $src : '<>';

            return $this->addAttributes($node, "![{$alt}]({$src} \"{$title}\")");
        }

        return $this->addAttributes($node, "![{$alt}]({$src})");
    }

    public function setConfiguration(ConfigurationInterface $configuration): void
    {
        $this->config = $configuration;
    }

    /**
     * Renders the description of an image as the plain text it is rendered
     * as in HTML (the alt attribute): its formatting, code span delimiters or
     * HTML could otherwise be left unbalanced, and pair with what follows.
     */
    private function renderDescription(Node $node): string
    {
        $description = '';

        foreach ($node->children() as $child) {
            $description .= match (true) {
                // its literal is already escaped by the TextFixer
                $child instanceof Text => $child->getLiteral(),
                $child instanceof Code => (string) preg_replace('/[!-\/:-@\[-`{-~]/', '\\\\$0', $child->getLiteral()),
                $child instanceof Newline => ' ',
                $child instanceof HtmlInline => '',
                $child instanceof CommonmarkContainer => self::htmlText($child->getLiteral()),
                default => $this->renderDescription($child),
            };
        }

        return (string) preg_replace('/\R/', ' ', $description);
    }

    /**
     * The text of HTML kept as is, without its tags: its character references
     * are kept, and the rest of its ASCII punctuation is escaped.
     */
    private static function htmlText(string $html): string
    {
        return (string) preg_replace_callback(
            '/&(?:#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6}|[a-zA-Z][a-zA-Z0-9]{1,31});|[!-\/:-@\[-`{-~]/',
            static fn (array $matches): string => '&' === $matches[0][0] && \strlen($matches[0]) > 1 ? $matches[0] : '\\' . $matches[0],
            strip_tags($html),
        );
    }
}
