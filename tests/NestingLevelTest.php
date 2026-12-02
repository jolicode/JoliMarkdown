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

namespace JoliMarkdown\Tests;

use JoliMarkdown\Bridge\Symfony\DependencyInjection\JoliMarkdownExtension;
use JoliMarkdown\MarkdownFixer;
use League\CommonMark\Environment\Environment;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
#[CoversNothing()]
final class NestingLevelTest extends TestCase
{
    public function testDefaultFixerBoundsNestingDepth(): void
    {
        // Without a nesting limit, this input makes the fixer recurse
        // 30,000 levels deep and crashes the PHP process.
        $fixed = (new MarkdownFixer())->fix(str_repeat('>', 30000) . " x\n");

        static::assertStringStartsWith(str_repeat('> ', 100), $fixed);
    }

    public function testBundleSetsDefaultMaxNestingLevel(): void
    {
        $arguments = $this->loadEnvironmentArguments([[]]);

        static::assertSame(MarkdownFixer::DEFAULT_MAX_NESTING_LEVEL, $arguments['max_nesting_level']);
        static::assertArrayNotHasKey('max_nesting_level', $arguments['joli_markdown']);
    }

    public function testBundlePassesConfiguredMaxNestingLevel(): void
    {
        $arguments = $this->loadEnvironmentArguments([[
            'max_nesting_level' => 20,
            'internal_domains' => ['example.com'],
        ]]);

        static::assertSame(20, $arguments['max_nesting_level']);
        static::assertSame(['example.com'], $arguments['joli_markdown']['internal_domains']);

        // The resulting configuration must be accepted by the environment.
        $fixer = new MarkdownFixer(new Environment($arguments));
        static::assertStringStartsWith(str_repeat('> ', 20), $fixer->fix(str_repeat('>', 30000) . " x\n"));
    }

    /**
     * @param list<array<string, mixed>> $configs
     *
     * @return array<string, mixed>
     */
    private function loadEnvironmentArguments(array $configs): array
    {
        $container = new ContainerBuilder();
        (new JoliMarkdownExtension())->load($configs, $container);

        return $container->getDefinition('joli_markdown.environment')->getArgument(0);
    }
}
