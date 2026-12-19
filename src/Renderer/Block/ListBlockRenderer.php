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
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\Config\ConfigurationAwareInterface;
use League\Config\ConfigurationInterface;

final class ListBlockRenderer implements NodeRendererInterface, ConfigurationAwareInterface
{
    use AttributesTrait;

    private ConfigurationInterface $config;

    public function setConfiguration(ConfigurationInterface $configuration): void
    {
        $this->config = $configuration;
    }

    /**
     * @param ListBlock $node
     */
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        ListBlock::assertInstanceOf($node);

        $listData = $node->getListData();
        $content = $childRenderer->renderNodes($node->children());
        // a line "0" is content too
        $content = array_filter(explode("\n", $content), static fn (string $line): bool => '' !== $line);

        if (ListBlock::TYPE_BULLET === $listData->type) {
            $content = array_map(function (string $item): string {
                if (preg_match('/^LIST_BULLET_POINT/', $item)) {
                    // this is an item
                    return \sprintf('%s %s',
                        $this->config->get('joli_markdown/unordered_list_marker'),
                        mb_substr($item, 17),
                    );
                }

                return "  {$item}";
            }, $content);
        }

        if (ListBlock::TYPE_ORDERED === $listData->type) {
            $key = 0;

            $content = array_map(function (string $item) use (&$key): string {
                if (preg_match('/^LIST_BULLET_POINT/', $item)) {
                    // this is an item
                    ++$key;

                    return "{$key}. " . mb_substr($item, 17);
                }

                // the following lines are indented as much as the content of the
                // item: more would add spaces to its code, less would end it
                return str_repeat(' ', \strlen("{$key}. ")) . $item;
            }, $content);
        }

        if (!$this->isInListItem($node)) {
            // the blank lines kept in the items, indented or quoted like their item
            $content = array_map(
                static fn (string $line): string => str_ends_with($line, ListItemRenderer::BLANK_LINE)
                    ? rtrim(substr($line, 0, -\strlen(ListItemRenderer::BLANK_LINE)))
                    : $line,
                $content,
            );
        }

        return $this->addAttributes($node, implode("\n", $content)) . "\n";
    }

    private function isInListItem(Node $node): bool
    {
        for ($parent = $node->parent(); null !== $parent; $parent = $parent->parent()) {
            if ($parent instanceof ListItem) {
                return true;
            }
        }

        return false;
    }
}
