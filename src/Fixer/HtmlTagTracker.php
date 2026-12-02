<?php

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
 * Follows, chunk after chunk, the elements opened and not yet closed in an
 * HTML string, without parsing it again from its start.
 *
 * HtmlBlockFixer::closes() reparses the whole accumulated HTML each time a
 * node is appended to it, which costs a time quadratic in its size. This
 * tracker tells cheaply when this reparse cannot succeed: closes() only
 * returns true when the HTML is identical to its serialization by libxml,
 * and such a serialization never ends inside a tag, a comment or with an
 * element left open. The tracker reads any serialization this way, so it
 * may report "maybe closed" for HTML that is not, but never the opposite.
 *
 * @internal
 */
final class HtmlTagTracker
{
    /**
     * Elements serialized without an end tag. Their end tags are ignored, so
     * that an element listed here by mistake does not unbalance the stack.
     */
    private const VOID_ELEMENTS = [
        'area', 'base', 'basefont', 'bgsound', 'br', 'col', 'command', 'embed', 'frame', 'hr', 'image', 'img',
        'input', 'isindex', 'keygen', 'link', 'menuitem', 'meta', 'param', 'source', 'track', 'wbr',
    ];

    /**
     * Elements that libxml < 2.14 serializes without an end tag when they are
     * empty: they may be left open in a serialization.
     */
    private const OPTIONAL_END_TAG_ELEMENTS = ['li'];

    /**
     * Elements whose content is text that libxml serializes unescaped.
     */
    private const RAW_TEXT_ELEMENTS = ['script', 'style'];

    /**
     * Elements whose content is also raw text with the HTML5 parser of
     * libxml >= 2.14, where it is markup with older versions.
     */
    private const HTML5_RAW_TEXT_ELEMENTS = ['iframe', 'noembed', 'noframes', 'noscript', 'plaintext', 'textarea', 'title', 'xmp'];

    private const STATE_TEXT = 0;
    private const STATE_COMMENT = 1;
    private const STATE_CDATA = 2;
    private const STATE_BOGUS = 3;
    private const STATE_START_TAG_NAME = 4;
    private const STATE_START_TAG = 5;
    private const STATE_ATTRIBUTE_VALUE = 6;
    private const STATE_END_TAG_NAME = 7;
    private const STATE_END_TAG = 8;
    private const STATE_RAW_TEXT = 9;

    private string $buffer = '';
    private int $position = 0;
    private int $state = self::STATE_TEXT;
    private int $tokenStart = 0;
    private string $tagName = '';
    private string $quote = '';

    /**
     * The names of the elements left open, the last opened one at the end.
     *
     * @var list<string>
     */
    private array $stack = [];

    /**
     * How many times each name appears in the stack.
     *
     * @var array<string, int>
     */
    private array $openCounts = [];

    /**
     * @var list<string>
     */
    private readonly array $rawTextElements;

    public function __construct()
    {
        $this->rawTextElements = \LIBXML_VERSION >= 21400
            ? [...self::RAW_TEXT_ELEMENTS, ...self::HTML5_RAW_TEXT_ELEMENTS]
            : self::RAW_TEXT_ELEMENTS;
    }

    public function append(string $html): void
    {
        $this->buffer .= $html;
        $length = \strlen($this->buffer);

        while ($this->position < $length) {
            if (!$this->consume($length)) {
                // the token goes on in the next chunks
                return;
            }
        }
    }

    /**
     * Whether the HTML appended so far might be identical to its
     * serialization: no token is left unfinished and no element left open,
     * except the ones that may be serialized without their end tag.
     */
    public function mayBeClosed(): bool
    {
        if (self::STATE_TEXT !== $this->state || $this->position !== \strlen($this->buffer)) {
            return false;
        }

        $optionallyClosed = 0;

        foreach (self::OPTIONAL_END_TAG_ELEMENTS as $name) {
            $optionallyClosed += $this->openCounts[$name] ?? 0;
        }

        return \count($this->stack) === $optionallyClosed;
    }

    /**
     * Reads a part of the buffer from the current position, and moves it
     * forward. Returns false when the buffer ends before the current token.
     */
    private function consume(int $length): bool
    {
        switch ($this->state) {
            case self::STATE_TEXT:
                $next = strpos($this->buffer, '<', $this->position);

                if (false === $next) {
                    $this->position = $length;

                    return true;
                }

                $this->position = $next;

                return $this->consumeMarkupStart($length);

            case self::STATE_COMMENT:
                return $this->skipTo('-->', $length);

            case self::STATE_CDATA:
                return $this->skipTo(']]>', $length);

            case self::STATE_BOGUS:
            case self::STATE_END_TAG:
                $isEndTag = self::STATE_END_TAG === $this->state;

                if (!$this->skipTo('>', $length)) {
                    return false;
                }

                if ($isEndTag) {
                    $this->close($this->tagName);
                }

                return true;

            case self::STATE_START_TAG_NAME:
            case self::STATE_END_TAG_NAME:
                $this->position += strcspn($this->buffer, " \t\n\r\f/>", $this->position);

                if ($this->position >= $length) {
                    return false;
                }

                $this->tagName = strtolower(substr($this->buffer, $this->tokenStart, $this->position - $this->tokenStart));
                $this->state = self::STATE_START_TAG_NAME === $this->state ? self::STATE_START_TAG : self::STATE_END_TAG;

                return true;

            case self::STATE_START_TAG:
                return $this->consumeStartTag($length);

            case self::STATE_ATTRIBUTE_VALUE:
                $end = strpos($this->buffer, $this->quote, $this->position);

                if (false === $end) {
                    $this->position = $length;

                    return false;
                }

                $this->position = $end + 1;
                $this->state = self::STATE_START_TAG;

                return true;

            case self::STATE_RAW_TEXT:
                return $this->consumeRawText($length);
        }

        return false;
    }

    /**
     * Reads what follows a "<" found in text.
     */
    private function consumeMarkupStart(int $length): bool
    {
        $start = substr($this->buffer, $this->position, 9);

        foreach (['<!--' => self::STATE_COMMENT, '<![CDATA[' => self::STATE_CDATA] as $opening => $state) {
            if (str_starts_with($start, $opening)) {
                $this->position += \strlen($opening);
                $this->state = $state;

                return true;
            }

            if (\strlen($start) < \strlen($opening) && str_starts_with($opening, $start)) {
                // wait for the next chunks to know which token this is
                return false;
            }
        }

        if (\strlen($start) < 2 || '</' === $start) {
            return false;
        }

        if ('!' === $start[1] || '?' === $start[1]) {
            $this->position += 2;
            $this->state = self::STATE_BOGUS;
        } elseif ('/' === $start[1]) {
            if (ctype_alpha($start[2])) {
                $this->position += 2;
                $this->tokenStart = $this->position;
                $this->state = self::STATE_END_TAG_NAME;
            } else {
                $this->position += 2;
                $this->state = self::STATE_BOGUS;
            }
        } elseif (ctype_alpha($start[1])) {
            ++$this->position;
            $this->tokenStart = $this->position;
            $this->state = self::STATE_START_TAG_NAME;
        } else {
            // a "<" that starts no tag is text
            ++$this->position;
        }

        return true;
    }

    /**
     * Reads the attributes of a start tag, up to its ">".
     */
    private function consumeStartTag(int $length): bool
    {
        $this->position += strcspn($this->buffer, '"\'>', $this->position);

        if ($this->position >= $length) {
            return false;
        }

        $char = $this->buffer[$this->position];

        if ('>' === $char) {
            $selfClosing = '/' === $this->buffer[$this->position - 1];
            ++$this->position;
            $this->state = self::STATE_TEXT;

            if (!$selfClosing && !\in_array($this->tagName, self::VOID_ELEMENTS, true)) {
                $this->open($this->tagName);

                if (\in_array($this->tagName, $this->rawTextElements, true)) {
                    $this->state = self::STATE_RAW_TEXT;
                }
            }

            return true;
        }

        // a quote only delimits a value when it follows an "="
        $before = $this->position - 1;

        while (ctype_space($this->buffer[$before])) {
            --$before;
        }

        ++$this->position;

        if ('=' === $this->buffer[$before]) {
            $this->quote = $char;
            $this->state = self::STATE_ATTRIBUTE_VALUE;
        }

        return true;
    }

    /**
     * Skips the content of a raw text element, up to its end tag.
     */
    private function consumeRawText(int $length): bool
    {
        $endTag = '</' . $this->tagName;
        $end = stripos($this->buffer, $endTag, $this->position);

        if (false === $end) {
            $this->position = max($this->position, $length - \strlen($endTag));

            return false;
        }

        $after = $end + \strlen($endTag);

        if ($after >= $length) {
            $this->position = $end;

            return false;
        }

        if (!str_contains(" \t\n\r\f/>", $this->buffer[$after])) {
            // "</scriptx" does not end a script
            $this->position = $end + 1;

            return true;
        }

        // let the end tag be read as such
        $this->position = $end;
        $this->state = self::STATE_TEXT;

        return true;
    }

    private function skipTo(string $needle, int $length): bool
    {
        $end = strpos($this->buffer, $needle, $this->position);

        if (false === $end) {
            // the needle may start at the end of this chunk
            $this->position = max($this->position, $length - \strlen($needle) + 1);

            return false;
        }

        $this->position = $end + \strlen($needle);
        $this->state = self::STATE_TEXT;

        return true;
    }

    private function open(string $name): void
    {
        $this->stack[] = $name;
        $this->openCounts[$name] = ($this->openCounts[$name] ?? 0) + 1;
    }

    /**
     * Closes the last element open with this name, and the elements opened
     * in it. An end tag that matches no open element is ignored.
     */
    private function close(string $name): void
    {
        if (0 === ($this->openCounts[$name] ?? 0)) {
            return;
        }

        do {
            $popped = array_pop($this->stack);
            --$this->openCounts[$popped];
        } while ($popped !== $name);
    }
}
