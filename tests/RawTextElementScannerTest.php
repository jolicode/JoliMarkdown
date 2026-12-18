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

use JoliMarkdown\Fixer\RawTextElementScanner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The HTML is read as browsers tokenize it: the fixtures of
 * tests/data/escaping/raw-text-elements check what the fixers do with it.
 *
 * @internal
 */
#[CoversClass(RawTextElementScanner::class)]
final class RawTextElementScannerTest extends TestCase
{
    #[DataProvider('provideHtmlLeavingAnElementOpen')]
    public function testLeavesOpen(string $html): void
    {
        static::assertTrue(RawTextElementScanner::leavesOpen($html));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideHtmlLeavingAnElementOpen(): iterable
    {
        yield 'self-closed script' => ['<script/>'];
        yield 'self-closed script with a space' => ['<script />'];
        yield 'self-closed script with attributes' => ['<script src="/a.js" async/>'];
        yield 'self-closed textarea in a div' => ['<div><textarea/><b>y</b></div>'];
        yield 'uppercase self-closed title' => ['<TITLE/>'];
        yield 'self-closed template' => ['<template/>'];
        yield 'unclosed style' => ['<style>a { color: red }'];
        yield 'unclosed iframe' => ['<p><iframe src="/f"><b>y</b></p>'];
        yield 'unclosed template' => ['<div><template><b>y</b></div>'];
        yield 'template closed once, opened twice' => ['<template><template></template><b>y</b>'];
        yield 'end tag without its end' => ['<textarea>a</textarea'];
        yield 'end tag of another name' => ['<textarea>a</textareas>'];
        yield 'plaintext, which has no end tag' => ['<plaintext>a</plaintext>'];
        yield 'unquoted value ending with a slash' => ['<textarea a=b/>c'];
        yield 'slash that does not end the tag' => ['<xmp / a>b'];
        yield 'end tag in a script comment holding a script start tag' => ['<script><!-- <script> </script> <b>y</b>'];
        yield 'after a comment holding a start tag' => ['<!-- <textarea> --><script/></textarea>'];
        yield 'after an empty comment' => ['<!--><script/>-->'];
        yield 'after a comment closed by "--!>"' => ['<!-- a --!><script/>-->'];
        yield 'after an attribute holding a start tag' => ['<a title="<textarea>"></a><script/></textarea>'];
        yield 'after a quote in an unquoted value' => ['<a title=b"><script/>"></a>'];
        yield 'after a quote out of a value' => ['<a "><script/>"></a>'];
        yield 'after an end tag with attributes' => ['</a title=">"><script/>'];
        yield 'after a doctype' => ['<!DOCTYPE html><title/>'];
        yield 'after a processing instruction' => ['<?php echo ">" ?><title/>'];
        yield 'after a "<" that starts no tag' => ['a < b <noembed/>'];
        yield 'in the text of another closed element' => ['<textarea></textarea><noframes/>'];
        yield 'in a noscript, which holds markup without scripting' => ['<noscript><textarea/></noscript>'];
        yield 'after a noscript closed in a comment, with scripting' => ['<noscript><!-- </noscript> <script/> -->'];
        yield 'in an svg title, which holds markup' => ['<svg><title><textarea></title></svg>'];
        yield 'after an svg script, which holds markup' => ['<svg><script></svg><iframe></script>'];
    }

    #[DataProvider('provideHtmlLeavingNoElementOpen')]
    public function testLeavesNothingOpen(string $html): void
    {
        static::assertFalse(RawTextElementScanner::leavesOpen($html));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideHtmlLeavingNoElementOpen(): iterable
    {
        yield 'no such element' => ['<div><b>y</b><br/></div>'];
        yield 'closed script' => ['<script src="/a.js" async></script>'];
        yield 'closed script holding a comment' => ["<script><!--\nvar a = 1;\n//--></script>"];
        yield 'end tag with spaces and uppercase' => ['<textarea>a</TEXTAREA >'];
        yield 'start tag in the text of a closed element' => ['<textarea><script/></textarea>'];
        yield 'closed templates' => ['<template><template><b>y</b></template></template>'];
        yield 'closed title in an svg' => ['<svg><title>Icon</title><path d="M0 0"/></svg>'];
        yield 'closed style in an svg' => ['<svg><style>.a { fill: red }</style><path class="a" d="M0 0"/></svg>'];
        yield 'closed noscript' => ['<noscript><img src="/pixel.png" alt=""></noscript>'];
        yield 'start tag in a comment' => ['<!-- <script/> -->'];
        yield 'start tag in an unclosed comment' => ['<!-- <script/>'];
        yield 'start tag in an attribute value' => ['<a title="<script/>">b</a>'];
        yield 'start tag in an unclosed attribute value' => ['<a title="<script/>'];
        yield 'other element starting with the same name' => ['<scripts/><titles>'];
        yield 'name that the HTML ends in' => ['<script'];
        yield 'self-closed void element' => ['<input/><img src="/i.png" />'];
        yield 'text' => ['script/> and <'];
    }
}
