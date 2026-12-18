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

namespace JoliMarkdown\Fixer;

/**
 * Tells whether some HTML leaves open an element whose content browsers do
 * not read as markup: a script, a textarea or a title, for instance, whose
 * content is text up to their end tag, or a template, whose content is not
 * rendered.
 *
 * Browsers ignore the "/" of "<script/>" or "<textarea/>": the element stays
 * open, and what follows it is its content. libxml reads these as empty
 * elements, and closes at the end of the HTML the ones left open: written
 * back from the DOM, what a browser read as inert text would become markup.
 * The fixers keep such HTML as it is.
 *
 * The HTML is read as browsers tokenize it, and not as libxml does.
 *
 * @internal
 */
final class RawTextElementScanner
{
    /**
     * The elements whose content is text for browsers (the plaintext element
     * has no end tag), and the template, whose content is kept out of the page.
     */
    private const ELEMENTS = [
        'iframe', 'noembed', 'noframes', 'noscript', 'plaintext', 'script', 'style', 'template', 'textarea', 'title', 'xmp',
    ];

    private const WHITESPACE = "\t\n\f\r ";

    /**
     * Whether one of these elements is self-closed, or not closed, in the HTML.
     */
    public static function leavesOpen(string $html): bool
    {
        // most HTML holds none of these elements
        if (1 !== preg_match('/<(?:' . implode('|', self::ELEMENTS) . ')[\t\n\f\r \/>]/i', $html)) {
            return false;
        }

        // in SVG or MathML, these elements hold markup and may be self-closed,
        // and what holds HTML again there is not followed: the HTML is then
        // only read when both readings are the same, with no "<" in their text
        $isStrict = 1 === preg_match('/<(?:svg|math)[\t\n\f\r \/>]/i', $html);

        // the content of a noscript is text when scripting is enabled, as in
        // browsers, and markup when it is not: the HTML is read both ways
        return self::scan($html, true, $isStrict) || (false !== stripos($html, '<noscript') && self::scan($html, false, $isStrict));
    }

    private static function scan(string $html, bool $isScriptingEnabled, bool $isStrict): bool
    {
        $position = 0;
        $openTemplates = 0;

        while (false !== $position = strpos($html, '<', $position)) {
            $next = $html[$position + 1] ?? '';

            if ('!' === $next || '?' === $next) {
                $end = self::commentEnd($html, $position);

                if (null === $end) {
                    // the rest of the HTML is a comment
                    break;
                }

                $position = $end;

                continue;
            }

            $isEndTag = '/' === $next;
            $nameStart = $position + ($isEndTag ? 2 : 1);
            $nameFirstChar = $html[$nameStart] ?? '';

            if (!ctype_alpha($nameFirstChar)) {
                if (!$isEndTag || '' === $nameFirstChar) {
                    // a "<" that starts no tag is text
                    ++$position;
                } elseif ('>' === $nameFirstChar) {
                    // "</>" is dropped
                    $position = $nameStart + 1;
                } else {
                    // "</ x>" is a comment
                    $end = strpos($html, '>', $nameStart);

                    if (false === $end) {
                        break;
                    }

                    $position = $end + 1;
                }

                continue;
            }

            $nameLength = strcspn($html, self::WHITESPACE . '/>', $nameStart);
            $name = strtolower(substr($html, $nameStart, $nameLength));
            $tagEnd = self::tagEnd($html, $nameStart + $nameLength);

            if (null === $tagEnd) {
                // a tag that the HTML ends in is dropped
                break;
            }

            [$position, $isSelfClosed] = $tagEnd;

            if ($isEndTag) {
                if ('template' === $name && $openTemplates > 0) {
                    --$openTemplates;
                }

                continue;
            }

            if (!\in_array($name, self::ELEMENTS, true) || ('noscript' === $name && !$isScriptingEnabled)) {
                continue;
            }

            if ($isSelfClosed || 'plaintext' === $name) {
                return true;
            }

            if ('template' === $name) {
                // its content is markup, which may hold other templates
                ++$openTemplates;

                continue;
            }

            if (1 !== preg_match('/<\/' . $name . '[\t\n\f\r \/>]/i', $html, $matches, \PREG_OFFSET_CAPTURE, $position)) {
                return true;
            }

            $content = substr($html, $position, $matches[0][1] - $position);

            if ($isStrict && str_contains($content, '<')) {
                return true;
            }

            if ('script' === $name && false !== ($comment = strpos($content, '<!--')) && false !== stripos($content, '<script', $comment)) {
                // "<script><!-- <script> </script>" is not closed: after "<!--",
                // a script start tag makes the next end tag a part of the text
                return true;
            }

            // the end tag is read as any other
            $position = $matches[0][1];
        }

        return $openTemplates > 0;
    }

    /**
     * The position after the comment, the doctype or the processing
     * instruction (a comment, for HTML) that starts at the position, or null
     * if the HTML ends in it.
     */
    private static function commentEnd(string $html, int $position): ?int
    {
        if ('<!--' !== substr($html, $position, 4)) {
            $end = strpos($html, '>', $position);

            return false === $end ? null : $end + 1;
        }

        $start = $position + 4;

        // "<!-->" and "<!--->" are whole comments
        if ('>' === substr($html, $start, 1)) {
            return $start + 1;
        }

        if ('->' === substr($html, $start, 2)) {
            return $start + 2;
        }

        $ends = [];

        foreach (['-->', '--!>'] as $closing) {
            $end = strpos($html, $closing, $start);

            if (false !== $end) {
                $ends[] = $end + \strlen($closing);
            }
        }

        return [] === $ends ? null : min($ends);
    }

    /**
     * Reads the attributes of a tag, from the position after its name.
     *
     * @return array{int, bool}|null the position after the tag, and whether it ends with "/>"; null if the HTML ends in the tag
     */
    private static function tagEnd(string $html, int $position): ?array
    {
        $length = \strlen($html);

        while ($position < $length) {
            $position += strspn($html, self::WHITESPACE, $position);
            $char = $html[$position] ?? '';

            if ('>' === $char) {
                return [$position + 1, false];
            }

            if ('/' === $char) {
                if ('>' === ($html[$position + 1] ?? '')) {
                    return [$position + 2, true];
                }

                ++$position;

                continue;
            }

            // an attribute name: any first character, a "=" included, belongs to it
            $position += 1 + strcspn($html, self::WHITESPACE . '/>=', $position + 1);
            $position += strspn($html, self::WHITESPACE, $position);

            if ('=' !== ($html[$position] ?? '')) {
                continue;
            }

            ++$position;
            $position += strspn($html, self::WHITESPACE, $position);
            $char = $html[$position] ?? '';

            if ('"' === $char || "'" === $char) {
                $end = strpos($html, $char, $position + 1);

                if (false === $end) {
                    return null;
                }

                $position = $end + 1;
            } elseif ('>' !== $char) {
                // an unquoted value: a "/" belongs to it
                $position += strcspn($html, self::WHITESPACE . '>', $position);
            }
        }

        return null;
    }
}
