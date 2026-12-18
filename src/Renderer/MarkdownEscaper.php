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

use League\CommonMark\Util\RegexHelper;

/**
 * Encodes values for the Markdown contexts they are written to, so that a
 * value (often coming from an HTML attribute, where entities are already
 * decoded) can never break out of its context and become Markdown or HTML.
 *
 * @internal
 */
final class MarkdownEscaper
{
    /**
     * The attributes extension of league/commonmark only parses attribute
     * lists of up to 8192 bytes: a longer list would be rendered as text.
     */
    public const MAX_ATTRIBUTES_LENGTH = 8000;

    /**
     * Characters accepted by the `.class` shorthand of the attributes syntax.
     */
    private const CLASS_SHORTHAND = '/^-?[_a-z][^\s.}]*$/i';

    /**
     * Characters accepted by the `#id` shorthand of the attributes syntax.
     */
    private const ID_SHORTHAND = '/^[^\s}]+$/';

    /**
     * Escapes the title of a link or an image, to be written between double
     * quotes: `[text](url "title")`.
     *
     * A renderer may not read the link or the image as such (a link in its
     * text, an autolink that ends in it...): its title is then text, where
     * no HTML tag, link, image or code span must come out of it.
     */
    public static function linkTitle(string $title): string
    {
        // a blank line ends a title, and a line break would break the
        // enclosing block (table cell, heading...)
        $title = (string) preg_replace('/\R/u', ' ', $title);
        $title = self::escapeEntities((string) preg_replace('/(["\\\\\[\]`])/', '\\\\$1', $title));

        // a backslash would not escape them in an HTML block
        return str_replace(['<', '>'], ['&lt;', '&gt;'], $title);
    }

    /**
     * Escapes the destination of a link or an image: `[text](destination)`.
     */
    public static function linkDestination(string $url): string
    {
        // whitespaces and control characters end a destination, and < > are
        // not allowed in it: percent-encode them, as commonmark would do when
        // rendering the URL in HTML anyway
        $url = (string) preg_replace_callback(
            '/[\x00-\x20\x7F<>\\\\]/',
            static fn (array $matches): string => rawurlencode($matches[0]),
            $url,
        );

        if (!self::hasBalancedParentheses($url)) {
            $url = str_replace(['(', ')'], ['\(', '\)'], $url);
        }

        return self::escapeEntities($url);
    }

    /**
     * Escapes the brackets of a link text or of an image description, so that
     * they cannot close the label early. Brackets already escaped are left
     * untouched.
     */
    public static function linkLabel(string $label): string
    {
        return (string) preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)([\[\]])/', '$1\\\\$2', $label);
    }

    /**
     * Renders attributes with the syntax of the attributes extension:
     * `{#id .class key="value"}`. Attributes that this syntax can not
     * represent are skipped.
     *
     * @param array<mixed>  $attributes
     * @param array<string> $excludedAttributes
     */
    public static function attributes(array $attributes, array $excludedAttributes = []): string
    {
        $parts = [];

        foreach ($attributes as $key => $value) {
            $key = (string) $key;

            // event handlers are dropped, as the attributes extension does
            if (\in_array($key, $excludedAttributes, true) || 1 !== preg_match('/^' . RegexHelper::PARTIAL_ATTRIBUTENAME . '$/', $key) || 0 === stripos($key, 'on')) {
                continue;
            }

            if (\is_array($value)) {
                $value = implode(' ', array_unique(array_map(static fn ($item): string => \is_scalar($item) ? (string) $item : '', $value)));
            }

            if ('class' === $key) {
                $parts = [...$parts, ...self::classAttribute(\is_scalar($value) ? (string) $value : '')];
            } elseif ('id' === $key) {
                $value = \is_scalar($value) ? trim((string) $value) : '';

                if ('' === $value) {
                    continue;
                }

                if (!self::isInertText($value)) {
                    continue;
                }

                if (1 === preg_match(self::ID_SHORTHAND, $value)) {
                    $parts[] = '#' . $value;
                } elseif (null !== $quoted = self::attributeValue($value)) {
                    $parts[] = 'id=' . $quoted;
                }
            } elseif (true === $value || '' === $value) {
                $parts[] = $key . '=true';
            } elseif (\is_scalar($value) || null === $value) {
                if (null !== $quoted = self::attributeValue((string) $value)) {
                    $parts[] = $key . '=' . $quoted;
                }
            }
        }

        $result = '';

        foreach ($parts as $part) {
            if (\strlen($result) + \strlen($part) + 3 > self::MAX_ATTRIBUTES_LENGTH) {
                continue;
            }

            $result .= ' ' . $part;
        }

        return '' !== $result ? '{' . trim($result) . '}' : '';
    }

    /**
     * @return array<string>
     */
    private static function classAttribute(string $value): array
    {
        $parts = [];
        $others = [];

        foreach (array_unique(preg_split('/\s+/', trim($value), -1, \PREG_SPLIT_NO_EMPTY) ?: []) as $class) {
            if (!self::isInertText($class)) {
                continue;
            }

            if (1 === preg_match(self::CLASS_SHORTHAND, $class)) {
                $parts[] = '.' . $class;
            } elseif (null !== self::attributeValue($class)) {
                $others[] = $class;
            }
        }

        if ([] !== $others) {
            $quoted = self::attributeValue(implode(' ', $others));

            if (null === $quoted) {
                // the classes contain both quote types: render them separately
                foreach ($others as $class) {
                    $parts[] = 'class=' . self::attributeValue($class);
                }
            } else {
                $parts[] = 'class=' . $quoted;
            }
        }

        return $parts;
    }

    /**
     * Quotes an attribute value. The attributes syntax does not support any
     * escape sequence in values: the value is enclosed in the quote type it
     * does not contain, and null is returned when it contains both, or when
     * it is not inert text.
     */
    private static function attributeValue(string $value): ?string
    {
        if (!self::isInertText($value)) {
            return null;
        }

        // line breaks would end the attributes list
        $value = (string) preg_replace('/\R/u', ' ', $value);

        if (!str_contains($value, '"')) {
            return '"' . $value . '"';
        }

        if (!str_contains($value, "'")) {
            return "'" . $value . "'";
        }

        return null;
    }

    /**
     * Prevents commonmark from decoding something that looks like an HTML
     * entity: the value is already decoded. A backslash escape is not enough,
     * as league/commonmark decodes entities after backslash escapes.
     */
    private static function escapeEntities(string $value): string
    {
        return (string) preg_replace('/&(?=' . substr(RegexHelper::PARTIAL_ENTITY, 1) . ')/i', '&amp;', $value);
    }

    /**
     * Without the attributes extension, an attributes list is parsed as
     * regular text, and its values must not be able to create HTML or links
     * there either. As the attributes syntax has no escape sequence, values
     * containing the characters starting raw HTML, autolinks, links or code
     * spans are rejected.
     */
    private static function isInertText(string $value): bool
    {
        return 1 !== preg_match('/[<\[\]`]/', $value);
    }

    private static function hasBalancedParentheses(string $url): bool
    {
        $depth = 0;

        foreach (str_split((string) preg_replace('/\\\\[()]/', '', $url)) as $char) {
            if ('(' === $char) {
                ++$depth;
            } elseif (')' === $char && --$depth < 0) {
                return false;
            }
        }

        return 0 === $depth;
    }
}
