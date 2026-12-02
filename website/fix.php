<?php

/*
 * This file is part of JoliCode's "markdown fixer" project.
 *
 * (c) JoliCode <coucou@jolicode.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Runs in the browser (WASM): reads the Markdown and the options as JSON on
// stdin, prints as JSON the fixed Markdown, and the HTML of the Markdown
// before and after the fix.

use JoliMarkdown\MarkdownFixer;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Attributes\AttributesExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Footnote\FootnoteExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\MarkdownConverter;

require __DIR__ . '/vendor/autoload.php';

// Warnings on stderr, not in the fixed Markdown: the embed SAPI ignores display_errors=stderr
ini_set('display_errors', '0');
ini_set('log_errors', '1');

try {
    $input = json_decode(file_get_contents('php://stdin'), true, flags: \JSON_THROW_ON_ERROR);

    $markdownFixer = new MarkdownFixer(new Environment([
        'joli_markdown' => [
            'unordered_list_marker' => $input['options']['unorderedListMarker'],
            'prefer_asterisk_over_underscore' => $input['options']['preferAsteriskOverUnderscore'],
            'internal_domains' => array_values(array_filter($input['options']['internalDomains'])),
        ],
    ]));

    $fixed = $markdownFixer->fix($input['markdown']);

    // The same extensions for both, so the HTML diff shows only what the fix changes
    $htmlEnvironment = new Environment();
    $htmlEnvironment->addExtension(new CommonMarkCoreExtension());
    $htmlEnvironment->addExtension(new AttributesExtension());
    $htmlEnvironment->addExtension(new FootnoteExtension());
    $htmlEnvironment->addExtension(new StrikethroughExtension());
    $htmlEnvironment->addExtension(new TableExtension());
    $htmlEnvironment->addExtension(new TaskListExtension());
    $htmlConverter = new MarkdownConverter($htmlEnvironment);

    echo json_encode([
        'markdown' => $fixed,
        'htmlBefore' => $htmlConverter->convert($input['markdown'])->getContent(),
        'htmlAfter' => $htmlConverter->convert($fixed)->getContent(),
    ], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    file_put_contents('php://stderr', $e->getMessage());
    exit(1);
}
