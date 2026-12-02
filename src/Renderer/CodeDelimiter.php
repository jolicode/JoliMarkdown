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

namespace JoliMarkdown\Renderer;

/**
 * Wraps code contents with delimiters chosen from these contents, so that the
 * contents can never close the code block or the code span early.
 *
 * @internal
 */
final class CodeDelimiter
{
    /**
     * Builds a fenced code block. The fence is made of backticks, unless the
     * info string contains a backtick (which a backtick fence's info string
     * cannot contain), and is longer than any fence-like run of the same
     * character starting a line of the content.
     */
    public static function fencedBlock(string $content, string $info = ''): string
    {
        $character = str_contains($info, '`') ? '~' : '`';

        if (!str_ends_with($content, "\n")) {
            $content .= "\n";
        }

        $fence = str_repeat($character, max(3, self::longestRunAtLineStart($content, $character) + 1));

        return $fence . $info . "\n" . $content . $fence . "\n";
    }

    /**
     * Builds an inline code span, following the CommonMark rules: the
     * backtick string must not appear in the content, and a space is added on
     * each side when the content starts or ends with a backtick, or when it
     * starts and ends with a space (as one space is stripped from each side).
     */
    public static function span(string $content): string
    {
        // line endings are rendered as spaces in a code span, and keeping them
        // could end the paragraph containing the code span
        $content = (string) preg_replace('/\r\n|\r|\n/', ' ', $content);

        $delimiter = str_repeat('`', self::longestRun($content, '`') + 1);

        $needsPadding = str_starts_with($content, '`')
            || str_ends_with($content, '`')
            || (
                str_starts_with($content, ' ')
                && str_ends_with($content, ' ')
                && '' !== trim($content, ' ')
            );

        if ($needsPadding) {
            $content = ' ' . $content . ' ';
        }

        return $delimiter . $content . $delimiter;
    }

    private static function longestRun(string $content, string $character): int
    {
        $longest = 0;

        if (preg_match_all('/' . preg_quote($character, '/') . '+/', $content, $matches)) {
            foreach ($matches[0] as $run) {
                $longest = max($longest, \strlen($run));
            }
        }

        return $longest;
    }

    /**
     * Returns the length of the longest run of the character found at the
     * start of a line. Any indentation is accepted (and not only up to 3
     * spaces, as the spec says), to stay on the safe side when the block is
     * nested in containers.
     */
    private static function longestRunAtLineStart(string $content, string $character): int
    {
        $longest = 0;

        if (preg_match_all('/(?:^|\r\n|\r|\n)[ \t]*(' . preg_quote($character, '/') . '+)/', $content, $matches)) {
            foreach ($matches[1] as $run) {
                $longest = max($longest, \strlen($run));
            }
        }

        return $longest;
    }
}
