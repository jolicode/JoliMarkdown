<?php

/*
 * This file is part of JoliCode's "markdown fixer" project.
 *
 * (c) JoliCode <coucou@jolicode.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JoliMarkdown\Bridge\Symfony\DependencyInjection;

use JoliMarkdown\MarkdownFixer;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    /**
     * @return TreeBuilder<'array'>
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('joli_markdown');

        /* @phpstan-ignore class.notFound */
        $treeBuilder->getRootNode()
            ->children()
                ->booleanNode('prefer_asterisk_over_underscore')
                    ->defaultTrue()
                ->end()
                ->scalarNode('unordered_list_marker')
                    ->defaultValue('-')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('internal_domains')
                    ->scalarPrototype()->end()
                ->end()
                ->integerNode('max_nesting_level')
                    ->info('Maximum nesting depth of Markdown blocks and inlines, passed to League CommonMark. Bounds the recursion on deeply nested input.')
                    ->defaultValue(MarkdownFixer::DEFAULT_MAX_NESTING_LEVEL)
                    ->min(1)
                ->end()
        ;

        return $treeBuilder;
    }
}
