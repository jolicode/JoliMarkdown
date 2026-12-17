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

use JoliMarkdown\Node\Block\CommonmarkContainer;
use JoliMarkdown\Node\Block\HtmlWrapperTag;
use JoliMarkdown\Node\Inline\CommonmarkContainer as InlineCommonmarkContainer;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListData;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\AbstractInline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerInterface;
use League\CommonMark\Util\UrlEncoder;
use League\CommonMark\Util\Xml;
use League\HTMLToMarkdown\HtmlConverter;
use Psr\Log\LoggerInterface;

class HtmlBlockFixer extends AbstractFixer implements FixerInterface
{
    private const BLOCK_TAGS = ['blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'ol', 'p', 'pre', 'ul'];

    /**
     * How many times closes() may fail, for an html block, on HTML that
     * HtmlTagTracker reports as maybe closed. Past this, the block is
     * considered not closed, which bounds the time spent on HTML closed by
     * libxml but never identical to its serialization (unquoted attributes,
     * for instance): each attempt reparses the whole accumulated HTML.
     */
    private const MAX_CLOSING_ATTEMPTS = 20;
    /**
     * The markdown blocks found between the tags of the html block being
     * fixed, indexed by the placeholder that replaces them in its literal.
     *
     * @var array<string, Node>
     */
    private array $nodesReplacements = [];
    /**
     * The start of the placeholders of this fixer: random, so that no text
     * of the input can pass for a placeholder.
     */
    private readonly string $placeholderPrefix;
    private int $placeholderCount = 0;

    public function __construct(
        protected readonly LoggerInterface $logger,
        private readonly HtmlConverter $htmlConverter,
    ) {
        $this->placeholderPrefix = 'jmp' . bin2hex(random_bytes(8)) . 'k';
    }

    public function getName(): string
    {
        return 'HtmlBlock';
    }

    public function supports(Node $node): bool
    {
        return $node instanceof HtmlBlock;
    }

    public function fix(Node $node): ?iterable
    {
        if ($node instanceof HtmlBlock) {
            return $this->fixHtmlBlock($node);
        }

        return null;
    }

    /**
     * @param iterable<Node>      $nodes
     * @param array<string, Node> $replacements
     */
    protected function applyReplacementNodes(iterable $nodes, array $replacements): void
    {
        if ([] === $replacements) {
            return;
        }

        foreach ($nodes as $node) {
            $this->applyReplacementNodes($node->children(), $replacements);

            if (!$node instanceof StringContainerInterface) {
                continue;
            }

            if ($node instanceof FencedCode) {
                $node->setLiteral($this->removePlaceholders($node->getLiteral(), $replacements));

                continue;
            }

            $newNodes = [];
            $className = $node::class;

            foreach ($this->splitPlaceholders($node->getLiteral(), $replacements) as $part) {
                $newNodes[] = $part instanceof Node ? $part : new $className($part);
            }

            if (\count($newNodes) > 1) {
                foreach ($newNodes as $newNode) {
                    $node->insertBefore($newNode);
                }

                $node->detach();
            }
        }
    }

    /**
     * A new placeholder, to stand for a node in the literal of an html tag.
     */
    protected function newPlaceholderKey(): string
    {
        return $this->placeholderPrefix . ++$this->placeholderCount . 'z';
    }

    /**
     * @return Node|Node[]|null
     */
    protected function buildNodeFromDomElement(\DOMNode $element, bool $allowLtrim = false, bool $allowRtrim = false, bool $canConvertStyledDiv = true): mixed
    {
        $node = null;

        if ($element instanceof \DOMText) {
            $value = match (true) {
                $allowLtrim && $allowRtrim => trim((string) $element->nodeValue),
                $allowLtrim => ltrim((string) $element->nodeValue),
                $allowRtrim => rtrim((string) $element->nodeValue),
                default => $element->nodeValue,
            };

            if (' ' !== $value && '' === $this->trimSpaces((string) $value)) {
                return null;
            }

            return new Text((string) $value);
        } elseif ($element instanceof \DOMElement) {
            $attributes = $this->getAttributes($element);

            if (\in_array($element->tagName, ['div', 'p'])) {
                if ($element->childNodes->length > 0) {
                    $firstChild = $element->childNodes->item(0);

                    while (null !== $firstChild && !$firstChild instanceof \DOMElement && !($firstChild instanceof \DOMText && '' !== trim((string) $firstChild->nodeValue))) {
                        $firstChild = $firstChild->nextSibling;
                    }

                    if (
                        !$canConvertStyledDiv && 0 === \count($attributes)
                    ) {
                        // the div is useless, build its children instead
                        $node = $this->buildChildElementsAsChildNodes($element, $canConvertStyledDiv);
                    } elseif (
                        null === $firstChild
                        || 0 === \count($attributes)
                        || (
                            $canConvertStyledDiv
                            && (
                                $firstChild instanceof \DOMText
                                || !\in_array($firstChild->tagName, ['div', 'iframe', 'p', 'blockquote', 'pre', 'ul', 'ol'])
                                || 0 === \count($firstChild->attributes)
                            )
                        )
                    ) {
                        if ('div' === $element->tagName && $canConvertStyledDiv && \count($attributes) > 0 && $this->hasBlockChildren($element)) {
                            // the attributes belong to a wrapper, which markdown cannot express
                            return $this->buildBlockWrapper($element, $attributes);
                        }

                        $node = new Paragraph();
                        $node->data['attributes'] = $attributes;
                        $this->appendChildElementsAsChildNodes($element, $node, $canConvertStyledDiv && 0 === \count($attributes));
                    }
                }
            } elseif ('blockquote' === $element->tagName) {
                if ($canConvertStyledDiv || 0 === \count($attributes)) {
                    $node = new BlockQuote();
                    $node->data['attributes'] = $attributes;
                    $this->appendChildElementsAsChildNodes($element, $node, true);
                }
            } elseif ('pre' === $element->tagName) {
                foreach ($element->childNodes as $key => $child) {
                    if (1 !== $child->childNodes->length) {
                        $node = null;

                        break;
                    }
                    if ($child instanceof \DOMElement && 'code' === $child->tagName) {
                        $node = new FencedCode(0, '', 0);
                        $childAttributes = $this->getAttributes($child);

                        if (isset($childAttributes['class']) && str_starts_with((string) $childAttributes['class'], 'language-')) {
                            $node->setInfo(mb_substr((string) $childAttributes['class'], 9));
                            unset($childAttributes['class']);
                        }

                        $node->data['attributes'] = [...$attributes, ...$childAttributes];
                        $node->setLiteral($this->rtrimSpaces((string) $child->nodeValue));

                        break;
                    }

                    if (!$child instanceof \DOMText || '' !== trim((string) $child->nodeValue)) {
                        break;
                    }
                }
            } elseif ('span' === $element->tagName) {
                $nodes = [];
                // DOMNodeList::$length counts the nodes each time it is read
                $lastKey = $element->childNodes->length - 1;

                foreach ($element->childNodes as $key => $child) {
                    $childNode = $this->buildNodeFromDomElement($child, 0 === $key, $key === $lastKey);

                    if ($childNode instanceof Node) {
                        $nodes[] = $childNode;
                    } elseif (\is_array($childNode)) {
                        $nodes = array_merge($nodes, $childNode);
                    }
                }

                if (\count($attributes) > 0) {
                    // the span has attributes, so enclose its childNodes in CommonmarkContainers
                    $openingNode = new InlineCommonmarkContainer(\sprintf(
                        '<span%s>',
                        $this->outputAttributes($attributes),
                    ));
                    array_unshift($nodes, $openingNode);
                    $nodes[] = new InlineCommonmarkContainer('</span>');
                }

                return $nodes;
            } elseif ('ol' === $element->tagName || 'ul' === $element->tagName) {
                if ($canConvertStyledDiv || 0 === \count($attributes)) {
                    $data = new ListData();
                    $data->type = 'ul' === $element->tagName ? ListBlock::TYPE_BULLET : ListBlock::TYPE_ORDERED;
                    $node = new ListBlock($data);
                    $node->data['attributes'] = $attributes;
                    // DOMNodeList::$length counts the nodes each time it is read
                    $lastKey = $element->childNodes->length - 1;

                    foreach ($element->childNodes as $child) {
                        if ($child instanceof \DOMElement && 'li' === $child->tagName) {
                            $listItem = new ListItem($data);

                            foreach ($child->childNodes as $key => $grandChild) {
                                $childNode = $this->buildNodeFromDomElement(
                                    element: $grandChild,
                                    allowLtrim: 0 === $key,
                                    allowRtrim: $key === $lastKey
                                );
                                $this->appendChildNodes($listItem, $childNode);
                            }

                            $node->appendChild($listItem);
                        }
                    }
                }
            } elseif ('a' === $element->tagName) {
                if (!isset($attributes['href'])) {
                    $this->logger->notice('Link without href attribute');
                    $href = '';
                } else {
                    $href = $attributes['href'] ? UrlEncoder::unescapeAndEncode($attributes['href']) : '';
                }

                $node = new Link($href, null, $attributes['title'] ?? '');
                $node->data['attributes'] = $attributes;
                $node = $this->appendChildElementsAsChildNodes($element, $node, false);
            } elseif ('img' === $element->tagName) {
                if (!isset($attributes['src'])) {
                    $this->logger->notice('Image without src attribute');
                    $url = '';
                } else {
                    $url = $attributes['src'] ? UrlEncoder::unescapeAndEncode($attributes['src']) : '';
                }

                $node = new Image($url, $attributes['alt'] ?? '', $attributes['title'] ?? '');
                $node->data['attributes'] = $attributes;
            } elseif ('code' === $element->tagName) {
                $node = new Code($element->textContent);
                $node->data['attributes'] = $attributes;
            } elseif ('strong' === $element->tagName) {
                $node = new Strong();
                $node->data['attributes'] = $attributes;
                $node = $this->appendChildElementsAsChildNodes($element, $node, false);
            } elseif ('em' === $element->tagName) {
                $node = new Emphasis();
                $node->data['attributes'] = $attributes;
                $node = $this->appendChildElementsAsChildNodes($element, $node, false);
            } elseif ('hr' === $element->tagName) {
                $node = new ThematicBreak();
                $node->data['attributes'] = $attributes;
            } elseif (preg_match('/^h([1-6])$/', $element->tagName, $matches)) {
                $node = new Heading((int) $matches[1]);
                $node->data['attributes'] = $attributes;
                $node = $this->appendChildElementsAsChildNodes($element, $node, false);
            }

            if (null === $node && null !== $element->ownerDocument) {
                $elementXml = $element->ownerDocument->saveXML($element);
                $elementHtml = $element->ownerDocument->saveHTML($element);

                if (false !== $elementHtml && false !== $elementXml) {
                    // html-to-markdown >= 5.1.3 drops the tags inside a pre or a code: keep their HTML from the DOM instead
                    $hasCode = \in_array($element->tagName, ['pre', 'code'], true)
                        || $element->getElementsByTagName('pre')->length > 0
                        || $element->getElementsByTagName('code')->length > 0;
                    $converted = match (true) {
                        $hasCode => $elementXml,
                        // With libxml >= 2.14, html-to-markdown leaves its wrapper around what goes in <head> (thephpleague/html-to-markdown#263)
                        \in_array($element->tagName, ['base', 'link', 'meta', 'script', 'style', 'title'], true) => $elementHtml,
                        default => $this->htmlConverter->convert($elementHtml),
                    };

                    // search for the tag name
                    preg_match('/^\s*<([^\s>]+).*>/', $converted, $tagNameMatches);

                    // try to let self-closed html tags as-is
                    preg_match('/^<\s*([a-z0-9-]+)(\s[^>]*)?\/>$/', $elementXml, $matches);

                    if (isset($matches[1]) && preg_match(\sprintf('/^<%s(\s[^>]*)?\>.*<\/%s>$/', $matches[1], $matches[1]), $converted, $subMatches)) {
                        if (\in_array($matches[1], ['br', 'hr', 'source'])) {
                            $converted = $elementXml;
                        } else {
                            $converted = $elementHtml;
                        }
                    }

                    if (isset($tagNameMatches[1]) || isset($matches[1]) && preg_match(\sprintf('/^<%s(\s.*)?>$/', $matches[1]), $converted, $subMatches)) {
                        $attributes = [];
                    }
                } else {
                    $converted = $elementXml;
                }

                if (false !== $converted) {
                    $node = $this->buildCommonMarkContainer($converted, $attributes);
                }
            }
        } elseif ($element instanceof \DOMComment) {
            $node = $this->createCommentNode($element->data);
        }

        return $node;
    }

    /**
     * Whether the element has block children: markdown blocks found between
     * its tags, or HTML block elements that are converted to markdown blocks.
     */
    protected function hasBlockChildren(\DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && \in_array($child->tagName, self::BLOCK_TAGS, true)) {
                return true;
            }

            if ($child instanceof \DOMText && \count($this->splitReplacements((string) $child->nodeValue)) > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * A div with attributes and block children cannot become a paragraph with
     * attributes, as these would apply to its first child once rendered. The
     * div tags are kept as HTML, around its children converted to markdown.
     *
     * @param array<string, string|null> $attributes
     *
     * @return Node[]
     */
    protected function buildBlockWrapper(\DOMElement $element, array $attributes): array
    {
        $childNodes = [];
        // DOMNodeList::$length counts the nodes each time it is read
        $lastKey = $element->childNodes->length - 1;

        foreach ($element->childNodes as $key => $child) {
            if ($child instanceof \DOMText) {
                // restore the markdown blocks found between the tags
                foreach ($this->splitReplacements((string) $child->nodeValue) as $part) {
                    if ($part instanceof Node) {
                        $childNodes[] = $part;
                    } elseif ('' !== $this->trimSpaces($part)) {
                        $childNodes[] = new Text($this->trimSpaces($part));
                    }
                }

                continue;
            }

            $childNode = $this->buildNodeFromDomElement(
                element: $child,
                allowLtrim: 0 === $key,
                allowRtrim: $key === $lastKey,
                // a nested div without attributes is useless, so only keep its children
                canConvertStyledDiv: !($child instanceof \DOMElement && 'div' === $child->tagName),
            );

            foreach (\is_array($childNode) ? $childNode : [$childNode] as $node) {
                if (null !== $node) {
                    $childNodes[] = $node;
                }
            }
        }

        $nodes = [new HtmlWrapperTag(\sprintf('<div%s>', $this->outputAttributes($attributes)))];
        $paragraph = null;

        foreach ($childNodes as $childNode) {
            if ($childNode instanceof AbstractBlock) {
                $paragraph = null;
                $nodes[] = $childNode;
            } else {
                // group the successive inline nodes in a paragraph
                if (null === $paragraph) {
                    $paragraph = new Paragraph();
                    $nodes[] = $paragraph;
                }

                $paragraph->appendChild($childNode);
            }
        }

        $nodes[] = new HtmlWrapperTag('</div>');

        return $nodes;
    }

    /**
     * Splits a text around the placeholders of the markdown blocks found
     * between the tags of the html block, which are replaced by these blocks.
     *
     * @return array<Node|string>
     */
    protected function splitReplacements(string $text): array
    {
        if ([] === $this->nodesReplacements || !str_contains($text, $this->placeholderPrefix)) {
            return [$text];
        }

        $parts = preg_split($this->getPlaceholderPattern(), $text, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        return array_map(fn (string $part): Node|string => $this->nodesReplacements[$part] ?? $part, $parts);
    }

    protected function appendChildElementsAsChildNodes(\DOMNode $element, Node $node, bool $canConvertStyledDiv = true): ?Node
    {
        $childNodes = $this->buildChildElementsAsChildNodes($element, $canConvertStyledDiv);

        return $this->appendChildNodes($node, $childNodes);
    }

    /**
     * @param Node|Node[] $childNode
     */
    protected function appendChildNodes(Node $node, array|Node|null $childNode): ?Node
    {
        if (!\is_array($childNode)) {
            $childNode = [$childNode];
        }

        $childNode = array_filter($childNode);
        $isNodeInline = $node instanceof AbstractInline;

        foreach ($childNode as $child) {
            if ($isNodeInline) {
                if ($child instanceof CommonmarkContainer) {
                    // let's convert it to an inline commonmark container
                    $child = new InlineCommonmarkContainer($child->getLiteral());
                } elseif ($child instanceof AbstractBlock) {
                    // cannot nest block nodes into inline ones, so return an HTML string
                    return null;
                }
            }

            $node->appendChild($child);
        }

        return $node;
    }

    /**
     * @return Node[]
     */
    protected function buildChildElementsAsChildNodes(\DOMNode $element, bool $canConvertStyledDiv = true): array
    {
        $childNodes = [];
        // DOMNodeList::$length counts the nodes each time it is read
        $lastKey = $element->childNodes->length - 1;

        foreach ($element->childNodes as $key => $child) {
            $childNode = $this->buildNodeFromDomElement(
                element: $child,
                allowLtrim: 0 === $key,
                allowRtrim: $key === $lastKey,
                canConvertStyledDiv: $canConvertStyledDiv,
            );

            if (null !== $childNode) {
                if (\is_array($childNode)) {
                    $childNodes = array_merge($childNodes, $childNode);
                } else {
                    $childNodes[] = $childNode;
                }
            }
        }

        // trim successive space nodes
        $previous = null;

        foreach ($childNodes as $key => $childNode) {
            if ($childNode instanceof Text
                && (
                    null === $previous
                    || $previous instanceof AbstractBlock
                )
                && $this->isSpace($childNode->getLiteral())
                && (
                    !isset($childNodes[$key + 1])
                    || $childNodes[$key + 1] instanceof AbstractBlock
                )
            ) {
                unset($childNodes[$key]);
            } else {
                $previous = $childNode;
            }
        }

        return array_values($childNodes);
    }

    /**
     * @param array<string, string|null> $attributes
     */
    protected function buildCommonMarkContainer(string $literal, array $attributes = []): Node
    {
        $node = new CommonmarkContainer($literal);
        $node->data['attributes'] = $attributes;

        return $node;
    }

    protected function createCommentNode(string $text): Node
    {
        $node = new HtmlBlock(HtmlBlock::TYPE_2_COMMENT);
        $node->setLiteral($text);

        return $node;
    }

    /**
     * @param string|array<string> $literal
     * @param Node|array<Node>     $nodes
     *
     * @return iterable<Node>|null
     */
    protected function fixAndReplace(string|array $literal, Node|array $nodes, string $separator = "\n"): ?iterable
    {
        if (\is_array($literal)) {
            $literal = implode($separator, $literal);
        }

        $originalLiteral = $literal;

        // try to fix broken abbr tags
        $literal = preg_replace('/<abbr\s+title=["”]?([^>"”]+)["”]?>/u', '<abbr title="$1">', $literal);

        if (!\is_array($nodes)) {
            $nodes = [$nodes];
        }

        if ((is_countable($nodes[0]->data->get('attributes')) ? \count($nodes[0]->data->get('attributes')) : 0) > 0) {
            // the HTMLBlock has atrributes, encapsulate it in a div
            $attributes = '';

            foreach ($nodes[0]->data->get('attributes') as $key => $value) {
                $attributes .= \sprintf(' %s="%s"', $key, Xml::escape($value));
            }

            $literal = \sprintf('<div%s>%s</div>', $attributes, $literal);
        }

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $literal . '</div>', \LIBXML_HTML_NOIMPLIED | \LIBXML_HTML_NODEFDTD);
        $documentElement = $dom->documentElement;

        if (null === $documentElement) {
            $this->removeNodes($nodes);

            return [];
        }

        $fixedNodes = $this->buildNodeFromDomElement(
            element: $documentElement,
            canConvertStyledDiv: HtmlInlineFixer::class !== static::class,
        );

        if ($fixedNodes instanceof Node) {
            $fixedNodes = $fixedNodes->children();
        }

        if (null !== $fixedNodes && $nodes[0]->parent() instanceof AbstractInline) {
            foreach ($fixedNodes as $fixedNode) {
                if ($fixedNode instanceof AbstractBlock) {
                    // a block ("*<h1>*") can not be inserted in an inline
                    // parent: the HTML is kept as is
                    $this->logger->info('HTML that would become a block in an inline node kept as is');
                    $fixedNodes = [new InlineCommonmarkContainer($originalLiteral)];

                    break;
                }
            }
        }

        if (null !== $fixedNodes) {
            foreach ($fixedNodes as $fixedNode) {
                if (!$fixedNode instanceof AbstractBlock && HtmlInlineFixer::class !== static::class) {
                    $wrapper = new Paragraph();
                    $wrapper->appendChild($fixedNode);
                    $fixedNode = $wrapper;
                }

                $nodes[0]->insertBefore($fixedNode);
            }
        }

        $this->removeNodes($nodes);

        return $fixedNodes;
    }

    protected function removeNode(Node $node): void
    {
        if (null === $node->parent()) {
            return;
        }

        $newChildren = $node->parent()->children();

        foreach ($newChildren as $key => $child) {
            if ($child === $node) {
                // @phpstan-ignore offsetAccess.nonOffsetAccessible
                unset($newChildren[$key]);
            }
        }

        $node->parent()->replaceChildren(array_values((array) $newChildren));
    }

    /**
     * @param Node[] $nodes
     */
    protected function removeNodes(array $nodes): void
    {
        foreach ($nodes as $node) {
            $node->detach();
        }
    }

    /**
     * @param string[] $literal
     */
    protected function closes(array $literal): bool
    {
        $literal = array_map($this->normalizeTagSpaces(...), $literal);

        $literalString = implode('', $literal);

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $literalString . '</div>', \LIBXML_HTML_NOIMPLIED | \LIBXML_HTML_NODEFDTD | \LIBXML_SCHEMA_CREATE);
        $documentElement = $dom->documentElement;

        if (null === $documentElement) {
            return false;
        }

        return
            null !== $documentElement->ownerDocument && (
                $documentElement->ownerDocument->saveXML($documentElement) === '<div>' . $literalString . '</div>'
                || $documentElement->ownerDocument->saveHTML($documentElement) === '<div>' . $literalString . '</div>'
            );
    }

    /**
     * Removes the spaces that closes() ignores around the tag delimiters.
     */
    protected function normalizeTagSpaces(string $line): string
    {
        // the lookbehinds and the possessive quantifiers keep these linear on
        // long runs of spaces, even without the PCRE JIT
        $line = preg_replace('/(?:<\s+)/', '<', $line);
        $line = preg_replace('/(?<!\s)\s++>/', '>', (string) $line);
        $line = preg_replace('/(?<!\s)\s++\/>/', '/>', (string) $line);

        return (string) $line;
    }

    /**
     * Appends a chunk to the literal of the html being closed, and to the
     * tracker that follows its elements.
     *
     * @param string[] $literal
     */
    protected function appendToLiteral(array &$literal, string $chunk, HtmlTagTracker $tracker): void
    {
        $literal[] = $chunk;
        $tracker->append($this->normalizeTagSpaces($chunk));
    }

    /**
     * Whether the literal closes the html it opens, like closes(), but
     * reparsing it only when the tracker tells it may be closed, and at most
     * MAX_CLOSING_ATTEMPTS times for the same html: called once for each
     * node appended to the literal, closes() alone costs a time quadratic in
     * the size of the html.
     *
     * @param string[] $literal
     */
    protected function closesTracked(array $literal, HtmlTagTracker $tracker, int &$attempts): bool
    {
        if ($attempts >= self::MAX_CLOSING_ATTEMPTS || !$tracker->mayBeClosed()) {
            return false;
        }

        ++$attempts;

        return $this->closes($literal);
    }

    /**
     * Splits a text around the placeholders of the replacements, in a single
     * pass whatever the number of replacements. A placeholder found more
     * than once in the text stays as is, its node cannot be in two places.
     *
     * @param array<string, Node> $replacements
     *
     * @return array<Node|string>
     */
    private function splitPlaceholders(string $text, array $replacements): array
    {
        if (!str_contains($text, $this->placeholderPrefix)) {
            return [$text];
        }

        $parts = preg_split($this->getPlaceholderPattern(), $text, -1, \PREG_SPLIT_DELIM_CAPTURE);

        if (false === $parts) {
            return [$text];
        }

        $occurrences = array_count_values($parts);
        $result = [];
        $pendingText = null;

        foreach ($parts as $part) {
            if (isset($replacements[$part]) && 1 === $occurrences[$part]) {
                $result[] = $pendingText ?? '';
                $result[] = $replacements[$part];
                $pendingText = null;
            } else {
                $pendingText = ($pendingText ?? '') . $part;
            }
        }

        $result[] = $pendingText ?? '';

        return $result;
    }

    /**
     * @param array<string, Node> $replacements
     */
    private function removePlaceholders(string $text, array $replacements): string
    {
        if (!str_contains($text, $this->placeholderPrefix)) {
            return $text;
        }

        return preg_replace_callback(
            $this->getPlaceholderPattern(),
            static fn (array $matches): string => isset($replacements[$matches[1]]) ? '' : $matches[1],
            $text,
        ) ?? $text;
    }

    private function getPlaceholderPattern(): string
    {
        return '/(' . $this->placeholderPrefix . '\d+z)/';
    }

    /**
     * @return iterable<Node>|null
     */
    private function fixHtmlBlock(HtmlBlock $node): ?iterable
    {
        if (null === $node->parent()) {
            // the node has been removed
            return null;
        }

        $literal = $this->trimSpaces($node->getLiteral());

        if ($literal !== $node->getLiteral()) {
            // clear the trailing spaces
            $node->setLiteral($literal);
        }

        // search for adjacent HtmlBlock nodes
        $literal = [$node->getLiteral()];

        if ($this->closes($literal)) {
            // self-closing html block
            return $this->fixAndReplace($literal, $node);
        }

        // search for the tag name
        preg_match('/^\s*<([^\s>]+).*>/', $node->getLiteral(), $matches);

        if (!isset($matches[1])) {
            // this is a tag not a tag
            return $this->fixAndReplace($literal, $node);
        }

        $closingNodes = [$node];
        $nodesReplacements = [];
        $currentNode = $node;
        $isClosed = false;
        $tracker = new HtmlTagTracker();
        $tracker->append($this->normalizeTagSpaces($literal[0]));
        $attempts = 0;

        while (!$isClosed && ($currentNode = $currentNode->next())) {
            if ($currentNode instanceof AbstractBlock) {
                if ($currentNode instanceof HtmlBlock) {
                    $this->appendToLiteral($literal, $currentNode->getLiteral(), $tracker);
                    $closingNodes[] = $currentNode;

                    if ($this->closesTracked($literal, $tracker, $attempts)) {
                        $isClosed = true;
                    }
                } else {
                    $key = $this->newPlaceholderKey();
                    $nodesReplacements[$key] = $currentNode;
                    $this->appendToLiteral($literal, $key, $tracker);
                }
            }
        }

        if (!$isClosed) {
            $this->logger->info(\sprintf('<%s> tag is NOT closed', $matches[1]));
        }

        $this->nodesReplacements = $nodesReplacements;

        try {
            $fixedNodes = $this->fixAndReplace($literal, $closingNodes);
        } finally {
            $this->nodesReplacements = [];
        }

        if (null !== $fixedNodes) {
            $this->applyReplacementNodes($fixedNodes, $nodesReplacements);
        }

        return $fixedNodes;
    }

    /**
     * @return array<string, string|null>
     */
    private function getAttributes(\DOMElement $element): array
    {
        $attributes = [];

        foreach ($element->attributes as $name => $attr) {
            $attributes[(string) $name] = $attr->value;
        }

        return $attributes;
    }

    /**
     * @param array<string, bool|string|null> $attributes
     */
    private function outputAttributes(array $attributes): string
    {
        $result = '';

        foreach ($attributes as $key => $value) {
            if (true === $value) {
                $result .= ' ' . $key;
            } elseif (false === $value) {
                continue;
            } else {
                $result .= ' ' . $key . '="' . Xml::escape((string) $value) . '"';
            }
        }

        return $result;
    }

    private function isSpace(string $string): bool
    {
        return '' === $this->trimSpaces($string);
    }

    private function ltrimSpaces(string $string): string
    {
        return (string) preg_replace('/(^\s+)/us', '', $string);
    }

    private function rtrimSpaces(string $string): string
    {
        // the lookbehind and the possessive quantifier keep this linear, even
        // without the PCRE JIT
        return (string) preg_replace('/(?<!\s)\s++$/u', '', $string);
    }

    private function trimSpaces(string $string): string
    {
        return $this->ltrimSpaces($this->rtrimSpaces($string));
    }
}
