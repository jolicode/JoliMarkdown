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
use League\CommonMark\Util\RegexHelper;
use League\CommonMark\Util\UrlEncoder;
use League\CommonMark\Util\Xml;
use League\HTMLToMarkdown\HtmlConverter;
use Psr\Log\LoggerInterface;

class HtmlBlockFixer extends AbstractFixer implements FixerInterface
{
    /**
     * The data key that marks a comment block built from a DOM comment: its
     * literal holds only the data of the comment.
     */
    public const COMMENT_DATA = 'joli_markdown_comment_data';

    private const TABLE_PARTS = ['caption', 'col', 'colgroup', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr'];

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
     * The characters of HTML kept as is that Markdown could read as the start
     * of a link, an image or a code span, and their references.
     */
    private const INERT_CHARACTERS = [
        '[' => '&#91;',
        ']' => '&#93;',
        '`' => '&#96;',
        '\\' => '&#92;',
    ];

    /**
     * The elements whose text is written as is, without decoding character
     * references: it can not be made inert.
     */
    private const RAW_TEXT_ELEMENTS = ['script', 'style'];

    private const VOID_ELEMENTS = [
        'area', 'base', 'basefont', 'bgsound', 'br', 'col', 'command', 'embed', 'frame', 'hr', 'image', 'img',
        'input', 'isindex', 'keygen', 'link', 'menuitem', 'meta', 'param', 'source', 'track', 'wbr',
    ];

    /**
     * The markdown blocks found between the tags of the html block being
     * fixed, indexed by the placeholder that replaces them in its literal.
     *
     * @var array<string, Node>
     */
    protected array $nodesReplacements = [];
    /**
     * The start of the placeholders of this fixer: random, so that no text
     * of the input can pass for a placeholder.
     */
    private readonly string $placeholderPrefix;
    private int $placeholderCount = 0;

    /**
     * The nodes of the HTML regions kept as is: the fixers must not change
     * a part of them, a closing "-->" for instance.
     *
     * @var \WeakMap<Node, true>
     */
    private \WeakMap $keptAsIs;

    public function __construct(
        protected readonly LoggerInterface $logger,
        private readonly HtmlConverter $htmlConverter,
    ) {
        $this->placeholderPrefix = 'jmp' . bin2hex(random_bytes(8)) . 'k';
        $this->keptAsIs = new \WeakMap();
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
     * Puts the replaced nodes back in place of their placeholders, and returns
     * the given nodes with each split node replaced by its parts, so that the
     * following fixers (the TextFixer) apply to them too.
     *
     * @param iterable<Node>      $nodes
     * @param array<string, Node> $replacements
     *
     * @return list<Node>
     */
    protected function applyReplacementNodes(iterable $nodes, array $replacements): array
    {
        $nodes = [...$nodes];

        if ([] === $replacements) {
            return array_values($nodes);
        }

        $result = [];

        foreach ($nodes as $node) {
            $this->applyReplacementNodes($node->children(), $replacements);

            if (!$node instanceof StringContainerInterface) {
                $result[] = $node;

                continue;
            }

            if ($node instanceof FencedCode) {
                // the blocks can not be put back in code: their placeholders are dropped
                $parts = $this->splitPlaceholders($node->getLiteral(), $replacements);
                $node->setLiteral(implode('', array_filter($parts, 'is_string')));
                $result[] = $node;

                continue;
            }

            $parts = $this->splitPlaceholders($node->getLiteral(), $replacements);

            if (\count($parts) < 2) {
                $result[] = $node;

                continue;
            }

            foreach ($parts as $part) {
                if ('' === $part) {
                    // an empty node would only hide the actual neighbours of the others
                    continue;
                }

                if ($part instanceof Node) {
                    // a node put back is visited by the loop over its former
                    // siblings: walking it again here would cost a time
                    // quadratic in the depth of nested replacements
                    $node->insertBefore($part);

                    continue;
                }

                // a clone keeps the constructor arguments (HtmlBlock type) and the data
                $text = clone $node;
                $text->setLiteral($part);
                $node->insertBefore($text);
                $result[] = $text;
            }

            $node->detach();
        }

        return $result;
    }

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

            if ($this->holdsUnsafeRawText($element)) {
                // converted to markdown, it would put the raw text in an inline
                // context, where markdown reads it: the element is kept as HTML
                $node = null;
            } elseif (\in_array($element->tagName, ['div', 'p'])) {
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

                        if (\count($attributes) > 0 && self::isBlank($node)) {
                            // attributes alone would apply to the next block, or be
                            // dropped by the next fix: the element is kept as HTML
                            $node = null;
                        }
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
            } elseif (\in_array($element->tagName, ['a', 'code', 'em', 'strong'], true) && $this->containsBlockReplacement($element)) {
                // a markdown block can not go in an inline node: kept as HTML (see below)
                $node = null;
            } elseif ('a' === $element->tagName && $this->containsLinkReplacement($element)) {
                // a link can not hold a link: commonmark would read the outer one,
                // and its title, as text
                $node = null;
            } elseif (\in_array($element->tagName, ['a', 'img'], true) && $this->hasUnsafeUrl($element)) {
                // a "javascript:" link would become active markdown, while its HTML
                // is neutralized by renderers configured with "html_input: escape"
                $html = $this->saveInertHtml($element);
                $node = false !== $html ? new InlineCommonmarkContainer($html) : null;
            } elseif ('a' === $element->tagName && !isset($attributes['href'])) {
                // an anchor ("<a id="top"></a>") is not a link: written as one,
                // it would point to the site root, and unlink a link it is in
                $this->logger->notice('Link without href attribute kept as HTML');

                foreach (iterator_to_array($element->attributes) as $attribute) {
                    if (0 === stripos($attribute->nodeName, 'on')) {
                        // libxml < 2.14 reads attributes in what browsers read as the value
                        // of another one: like the attributes of a link, no event handler
                        $element->removeAttribute($attribute->nodeName);
                    }
                }

                $html = $this->saveInertHtml($element);
                $node = false !== $html ? new InlineCommonmarkContainer($html) : null;
            } elseif ('a' === $element->tagName) {
                $href = $attributes['href'] ? UrlEncoder::unescapeAndEncode($attributes['href']) : '';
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
                $elementHtml = self::saveHtmlWithEndTags($element);
                // what is written back as HTML: its text may land in an inline context
                $inertXml = $this->saveInertHtml($element, true);
                $inertHtml = $this->saveInertHtml($element);

                if (false !== $elementHtml && false !== $elementXml && false !== $inertHtml && false !== $inertXml) {
                    // html-to-markdown >= 5.1.3 drops the tags inside a pre or a code: keep their HTML from the DOM instead
                    // but XML wraps the text of a script or a style in a CDATA
                    // section, which grows at each fix: keep their HTML instead
                    $hasCode = (
                        \in_array($element->tagName, ['pre', 'code'], true)
                        || $element->getElementsByTagName('pre')->length > 0
                        || $element->getElementsByTagName('code')->length > 0
                    ) && !$this->holdsRawText($element);
                    $converted = match (true) {
                        $hasCode => $inertXml,
                        // With libxml >= 2.14, html-to-markdown leaves its wrapper around what goes in <head> (thephpleague/html-to-markdown#263)
                        \in_array($element->tagName, ['base', 'link', 'meta', 'noframes', 'script', 'style', 'title'], true) => $inertHtml,
                        // html-to-markdown decodes the entities of the text it keeps as HTML, and leaves
                        // the text of table cells unescaped: "&lt;img&gt;" or "[a](javascript:...)" would become live
                        $this->hasTextUnsafeToConvert($element) => $inertHtml,
                        // it copies the attribute values of the tags it keeps as is: these
                        // could hold markdown, if commonmark does not see these tags as HTML
                        $this->hasAttributeUnsafeToConvert($element) => $inertHtml,
                        // html-to-markdown would turn a "javascript:" link into active markdown
                        $this->hasUnsafeUrl($element) => $inertHtml,
                        // a markdown block found between the tags can not go in an inline node
                        $this->containsBlockReplacement($element) => $inertHtml,
                        // html-to-markdown writes a cell without a table as text after a
                        // pipe: the next fix would read its content as markdown blocks
                        $this->holdsStrayTablePart($element) => $inertHtml,
                        // html-to-markdown keeps as HTML, in the row of a markdown table, the
                        // lists, quotes or headings of a cell: the next fix would write them
                        // as markdown blocks, which split the table
                        $this->holdsBlockInTableCell($element) => $inertHtml,
                        default => self::withoutVoidEndTags($this->htmlConverter->convert($elementHtml)),
                    };

                    // search for the tag name
                    preg_match('/^\s*<([^\s>]+).*>/', $converted, $tagNameMatches);

                    // try to let self-closed html tags as-is
                    preg_match('/^<\s*([a-z0-9-]+)(\s[^>]*)?\/>$/', $elementXml, $matches);

                    if (isset($matches[1]) && preg_match(\sprintf('/^<%s(\s[^>]*)?\>.*<\/%s>$/', $matches[1], $matches[1]), $converted, $subMatches)) {
                        if (\in_array($matches[1], ['br', 'hr', 'source'])) {
                            $converted = $elementXml;
                        } else {
                            $converted = $inertHtml;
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
     * Serializes an element kept as HTML so that it stays inert even if it
     * lands in an inline context, where it is parsed as Markdown, or if
     * commonmark does not see its tags as HTML: the characters that could
     * start a link, an image, a code span or attributes are encoded as
     * character references, which render the same everywhere, in its texts
     * and its attribute values, along with the newlines of the latter.
     */
    protected function saveInertHtml(\DOMElement $element, bool $asXml = false): string|false
    {
        $document = $element->ownerDocument;

        if (null === $document) {
            return false;
        }

        // the random prefix of the placeholders can not be in the input
        $marker = $this->placeholderPrefix . 'c';
        $encode = static fn (array $matches): string => $marker . \ord($matches[0]) . 'z';
        $changed = [];
        $xpath = new \DOMXPath($document);

        foreach ($xpath->query('descendant-or-self::*/@* | .//text() | .//comment()', $element) ?: [] as $node) {
            $value = (string) $node->nodeValue;

            if ($node instanceof \DOMAttr) {
                // libxml < 2.14 percent-encodes the name of an anchor it writes as
                // HTML ("déploiement"), which no fragment would match: hidden too
                $newValue = (string) preg_replace_callback(
                    'name' === $node->name && 'a' === $node->ownerElement?->tagName ? '/[^A-Za-z0-9_.\-]/' : '/[\n\r`{\[\]]/',
                    $encode,
                    $value,
                );
            } elseif ($node instanceof \DOMComment) {
                $newValue = $this->inertCommentData($value);
            } elseif (
                $node instanceof \DOMText
                // raw text elements do not decode character references
                && !\in_array(strtolower((string) $node->parentNode?->nodeName), self::RAW_TEXT_ELEMENTS, true)
            ) {
                // a brace could start attributes; the text of a pre is not read as
                // Markdown, its braces (of some JSON, for instance) are kept as is
                $newValue = (string) preg_replace_callback(
                    0 === (int) $xpath->evaluate('count(ancestor::pre)', $node) ? '/[`\[\]\\\\{]/' : '/[`\[\]\\\\]|(?<=[*_])\{/',
                    $encode,
                    $value,
                );
            } else {
                continue;
            }

            if ($newValue !== $value) {
                $changed[] = [$node, $value];
                $node->nodeValue = $newValue;
            }
        }

        $html = $asXml ? self::saveXmlWithEndTags($element) : self::saveHtmlWithEndTags($element);

        // the DOM is left as it was found
        foreach ($changed as [$node, $value]) {
            $node->nodeValue = $value;
        }

        if (false === $html || [] === $changed) {
            return $html;
        }

        return (string) preg_replace_callback(
            '/' . $marker . '(\d+)z/',
            static fn (array $matches): string => match (true) {
                \in_array((int) $matches[1], [10, 13, 91, 92, 93, 96, 123], true) => '&#' . $matches[1] . ';',
                \in_array((int) $matches[1], [34, 38, 60, 62], true) => htmlspecialchars(\chr((int) $matches[1])),
                // a byte of the name of an anchor
                default => \chr((int) $matches[1]),
            },
            $html,
        );
    }

    /**
     * Encodes a text (whose Markdown escapes are consumed) for an HTML literal
     * that may land in an inline context, like saveInertHtml().
     */
    protected function encodeInertText(string $text): string
    {
        return strtr(htmlspecialchars($text, \ENT_NOQUOTES), self::INERT_CHARACTERS + ['{' => '&#123;']);
    }

    /**
     * Encodes an attribute value written back as HTML, like saveInertHtml().
     */
    protected function encodeInertAttribute(string $value): string
    {
        return strtr(Xml::escape($value), self::INERT_CHARACTERS + [
            '{' => '&#123;',
            "\n" => '&#10;',
            "\r" => '&#13;',
        ]);
    }

    /**
     * Keeps the data of a comment inside it: "<!-->" and "<!--->" are whole
     * comments, and "--!>" closes one, for commonmark or the browsers.
     */
    protected function inertCommentData(string $data): string
    {
        if (str_starts_with($data, '>') || str_starts_with($data, '->')) {
            $data = ' ' . $data;
        }

        return str_replace('--!>', '-- !>', $data);
    }

    /**
     * Whether the node belongs to an HTML region kept as is.
     */
    protected function isKeptAsIs(Node $node): bool
    {
        return isset($this->keptAsIs[$node]);
    }

    /**
     * Whether a raw text element in the element, but not the element itself
     * nor the div the HTML is parsed in, holds a character that markdown
     * could read as the start of active content.
     */
    protected function holdsUnsafeRawText(\DOMElement $element): bool
    {
        if (\in_array($element->tagName, self::RAW_TEXT_ELEMENTS, true) || 'body' === $element->parentNode?->nodeName) {
            return false;
        }

        foreach (self::RAW_TEXT_ELEMENTS as $tagName) {
            foreach ($element->getElementsByTagName($tagName) as $rawTextElement) {
                if (1 === preg_match('/[<>&\[\]`]|[*_]\{/', (string) $rawTextElement->textContent)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the element holds a markdown link found between the tags.
     */
    protected function containsLinkReplacement(\DOMElement $element): bool
    {
        foreach ($this->splitPlaceholders((string) $element->textContent) as $part) {
            if (!$part instanceof Node) {
                continue;
            }

            foreach ($part->iterator() as $node) {
                if ($node instanceof Link) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Removes the attributes, and unwraps the elements, whose names are not
     * valid for commonmark: libxml 2.14 and later keep "[x](y)" in a name,
     * and libxml reads "<http://e.com>" as an element. Written back, these
     * would not be HTML for commonmark, but Markdown.
     */
    protected static function dropInvalidNames(\DOMElement $root): void
    {
        $elements = [];

        foreach ($root->getElementsByTagName('*') as $element) {
            $elements[] = $element;
        }

        foreach ($elements as $element) {
            foreach (iterator_to_array($element->attributes ?? []) as $attribute) {
                if (1 !== preg_match('/^[a-zA-Z_:][a-zA-Z0-9_.:-]*$/', $attribute->name)) {
                    $element->removeAttributeNode($attribute);
                }
            }

            if (1 !== preg_match('/^[a-zA-Z][a-zA-Z0-9-]*$/', $element->tagName) && null !== $element->parentNode) {
                while (null !== $element->firstChild) {
                    $element->parentNode->insertBefore($element->firstChild, $element);
                }

                $element->parentNode->removeChild($element);
            }
        }
    }

    /**
     * Rewrites the URLs of the DOM as browsers read them. libxml < 2.14
     * percent-encodes the "\", the tabs and the spaces of the "href", "src"
     * and "action" attributes it writes back, and so does commonmark with the
     * destination of a link: "https://a.example\@b.example", which browsers
     * load from a.example, would become "https://a.example%5C@b.example",
     * which they load from b.example.
     */
    protected static function normalizeUrls(\DOMElement $root): void
    {
        $xpath = new \DOMXPath($root->ownerDocument ?? throw new \LogicException('The element has no document.'));

        foreach (iterator_to_array($xpath->query('.//@href | .//@src | .//@action', $root) ?: []) as $attribute) {
            if (!$attribute instanceof \DOMAttr || null === $attribute->ownerElement) {
                continue;
            }

            $url = self::normalizeUrl($attribute->value);

            if ($url !== $attribute->value) {
                $attribute->ownerElement->setAttribute($attribute->name, $url);
            }
        }
    }

    /**
     * The URL as browsers read it: they drop the spaces and the control
     * characters around it, and its tabs and newlines. In the URLs they
     * resolve with "http:", "https:" or another special scheme, relative
     * URLs included, they also read a "\" as a "/", up to the query or the
     * fragment.
     */
    protected static function normalizeUrl(string $url): string
    {
        if (1 !== preg_match('/[\\\\\t\n\r]|^[\x00-\x20]|[\x00-\x20]$/', $url)) {
            return $url;
        }

        $url = str_replace(["\t", "\n", "\r"], '', trim($url, "\x00..\x20"));

        if (1 === preg_match('#^(?!(?:https?|ftp|wss?|file):)[a-z][a-z0-9+.\-]*:#i', $url)) {
            // "mailto:", "data:", "javascript:"...
            return $url;
        }

        $pathEnd = strcspn($url, '?#');

        return strtr(substr($url, 0, $pathEnd), '\\', '/') . substr($url, $pathEnd);
    }

    /**
     * Replaces the processing instructions with the comments that browsers
     * and libxml >= 2.14 read: libxml < 2.14 adds a "?" to their end each
     * time it writes them back.
     */
    protected static function replaceProcessingInstructions(\DOMElement $root): void
    {
        $xpath = new \DOMXPath($root->ownerDocument ?? throw new \LogicException('The element has no document.'));

        foreach (iterator_to_array($xpath->query('.//processing-instruction()', $root) ?: []) as $instruction) {
            if (!$instruction instanceof \DOMProcessingInstruction || null === $instruction->parentNode) {
                continue;
            }

            $data = '?' . $instruction->target . ('' === $instruction->data ? '' : ' ' . $instruction->data);
            $instruction->parentNode->replaceChild(new \DOMComment($data), $instruction);
        }
    }

    /**
     * Whether the element holds a markdown block found between the tags.
     */
    protected function containsBlockReplacement(\DOMElement $element): bool
    {
        $text = (string) $element->textContent;

        foreach ($this->splitPlaceholders($text) as $part) {
            if ($part instanceof AbstractBlock) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the element is a part of a table (a row, a cell...) outside a
     * table, or holds one: libxml < 2.14 keeps these, where HTML5 drops their
     * tags.
     */
    protected function holdsStrayTablePart(\DOMElement $element): bool
    {
        if (\in_array($element->tagName, self::TABLE_PARTS, true)) {
            return true;
        }

        if ('table' === $element->tagName) {
            return false;
        }

        $parts = implode(' or ', array_map(static fn (string $name): string => \sprintf('self::%s', $name), self::TABLE_PARTS));
        $xpath = new \DOMXPath($element->ownerDocument ?? new \DOMDocument());

        return (bool) $xpath->evaluate(\sprintf('count(.//*[(%s) and not(ancestor::table)]) > 0', $parts), $element);
    }

    /**
     * Whether a cell of a table of the element holds an element that is
     * converted to a markdown block.
     */
    protected function holdsBlockInTableCell(\DOMElement $element): bool
    {
        if ('table' !== $element->tagName && 0 === $element->getElementsByTagName('table')->length) {
            return false;
        }

        $blocks = implode(' or ', array_map(
            static fn (string $name): string => \sprintf('self::%s', $name),
            array_diff(self::BLOCK_TAGS, ['p']),
        ));
        $xpath = new \DOMXPath($element->ownerDocument ?? new \DOMDocument());

        return (bool) $xpath->evaluate(\sprintf('count(.//*[self::td or self::th]//*[%s]) > 0', $blocks), $element);
    }

    /**
     * Writes as self-closed the void elements that html-to-markdown keeps as
     * HTML with an end tag ("<br></br>"): browsers read "</br>" as a second
     * line break, and the next fix would drop these end tags.
     */
    protected static function withoutVoidEndTags(string $markdown): string
    {
        if (!str_contains($markdown, '></')) {
            return $markdown;
        }

        return (string) preg_replace(
            \sprintf('/<(%s)((?:\s+[^\s"=<>\/]+="[^"<]*")*)><\/\1>/', implode('|', self::VOID_ELEMENTS)),
            '<$1$2/>',
            $markdown,
        );
    }

    /**
     * Whether some text of the element contains a character that
     * html-to-markdown could turn into active HTML or markdown.
     */
    protected function hasTextUnsafeToConvert(\DOMElement $element): bool
    {
        $text = (string) $element->textContent;

        return false !== strpbrk($text, '<>&[]`\\{');
    }

    /**
     * Whether an attribute value of the element, or of a descendant, holds a
     * character that INERT_CHARACTERS lists, a brace or a newline.
     */
    protected function hasAttributeUnsafeToConvert(\DOMElement $element): bool
    {
        foreach ((new \DOMXPath($element->ownerDocument ?? new \DOMDocument()))->query('descendant-or-self::*/@*', $element) ?: [] as $attribute) {
            if (false !== strpbrk((string) $attribute->nodeValue, "[]`{\n\r")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the element, or a descendant, is a link or an image whose URL is
     * unsafe for commonmark ("javascript:", "vbscript:", "file:", "data:").
     */
    protected function hasUnsafeUrl(\DOMElement $element): bool
    {
        foreach (['a' => 'href', 'img' => 'src'] as $tagName => $attribute) {
            $elements = $element->tagName === $tagName ? [$element] : $element->getElementsByTagName($tagName);

            foreach ($elements as $child) {
                if ($child->hasAttribute($attribute) && RegexHelper::isLinkPotentiallyUnsafe($child->getAttribute($attribute))) {
                    $this->logger->notice(\sprintf('<%s> with an unsafe URL kept as HTML', $tagName));

                    return true;
                }
            }
        }

        return false;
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

            if ($child instanceof \DOMText && \count($this->splitPlaceholders((string) $child->nodeValue)) > 1) {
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
                foreach ($this->splitPlaceholders((string) $child->nodeValue) as $part) {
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
                // a list without items is not written
                if (null !== $node && !($node instanceof ListBlock && !$node->hasChildren())) {
                    $childNodes[] = $node;
                }
            }
        }

        if ([] === $childNodes) {
            // tags around nothing would be read as an empty div, by the next fix
            return [$this->buildCommonMarkContainer(\sprintf('<div%s></div>', $this->outputAttributes($attributes)))];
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
     * Whether the node holds nothing that is written: no child, or only
     * spaces, empty emphasis and empty code spans.
     */
    protected static function isBlank(Node $node): bool
    {
        foreach ($node->children() as $child) {
            $isBlank = match (true) {
                $child instanceof Text, $child instanceof Code => '' === trim($child->getLiteral()),
                $child instanceof Emphasis, $child instanceof Strong => self::isBlank($child),
                default => false,
            };

            if (!$isBlank) {
                return false;
            }
        }

        return true;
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
        $node->setLiteral($this->inertCommentData($text));
        // its literal is the data of the comment, not the whole comment
        $node->data->set(self::COMMENT_DATA, true);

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

        if (!\is_array($nodes)) {
            $nodes = [$nodes];
        }

        if (RawTextElementScanner::leavesOpen($literal)) {
            // browsers read what follows "<script/>", "<textarea/>" or an
            // unclosed "<title>" as its text, where libxml closes the element:
            // written back from the DOM, this text would become markup
            $this->logger->info('HTML with a self-closed or unclosed raw text element kept as is');

            foreach ($nodes as $node) {
                $this->keptAsIs[$node] = true;
            }

            return null;
        }

        // try to fix broken abbr tags
        $literal = preg_replace('/<abbr\s+title=["”]?([^>"”]+)["”]?>/u', '<abbr title="$1">', $literal);

        if ((is_countable($nodes[0]->data->get('attributes')) ? \count($nodes[0]->data->get('attributes')) : 0) > 0) {
            // the HTMLBlock has atrributes, encapsulate it in a div
            $attributes = '';

            foreach ($nodes[0]->data->get('attributes') as $key => $value) {
                // written as HTML, an attribute the attributes extension parsed
                // becomes active where it was text: no event handler, no unsafe URL
                if (0 === stripos((string) $key, 'on') || RegexHelper::isLinkPotentiallyUnsafe((string) preg_replace('/[\x00-\x20]+/', '', (string) $value))) {
                    continue;
                }

                $attributes .= \sprintf(' %s="%s"', $key, Xml::escape($value));
            }

            $literal = \sprintf('<div%s>%s</div>', $attributes, $literal);
        }

        // a key after the literal tells whether it ends in a text, and not
        // in an open attribute, comment or raw text element
        $endKey = $this->newPlaceholderKey();
        $dom = self::loadInDiv($literal . $endKey);
        $documentElement = self::wrapperDiv($dom);

        if (null === $documentElement) {
            $this->removeNodes($nodes);

            return [];
        }

        if (!$this->placeholdersAreOnlyInText($dom, (string) $literal, $endKey)) {
            // a markdown node whose placeholder landed in an attribute or a
            // comment can not be put back, and the HTML around it would not
            // be the same: the input is left as it is
            $this->logger->info('HTML with an open attribute or comment kept as is');

            foreach ($nodes as $node) {
                $this->keptAsIs[$node] = true;
            }

            return null;
        }

        self::dropInvalidNames($documentElement);
        self::replaceProcessingInstructions($documentElement);
        self::normalizeUrls($documentElement);

        $fixedNodes = $this->buildNodeFromDomElement(
            element: $documentElement,
            canConvertStyledDiv: HtmlInlineFixer::class !== static::class,
        );

        if ($fixedNodes instanceof Node) {
            $fixedNodes = $fixedNodes->children();
        }

        if (null !== $fixedNodes && $nodes[0]->parent() instanceof AbstractInline) {
            $isInLink = self::isInLink($nodes[0]);

            foreach ($fixedNodes as $fixedNode) {
                if ($fixedNode instanceof AbstractBlock) {
                    // a block ("*<h1>*") can not be inserted in an inline
                    // parent: the HTML is kept as is
                    $this->logger->info('HTML that would become a block in an inline node kept as is');
                    $fixedNodes = [new InlineCommonmarkContainer($originalLiteral)];

                    break;
                }

                if ($isInLink && self::holdsLink($fixedNode)) {
                    // a link can not hold a link ("[a <a href="/b">c</a>](/d)"):
                    // commonmark would read the outer one, and its title, as text
                    $this->logger->info('HTML link in a markdown link kept as is');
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

    /**
     * Whether the node is in the text of a markdown link.
     */
    protected static function isInLink(Node $node): bool
    {
        while (null !== $node = $node->parent()) {
            if ($node instanceof Link) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the node is a markdown link, or holds one.
     */
    protected static function holdsLink(Node $node): bool
    {
        foreach ($node->iterator() as $descendant) {
            if ($descendant instanceof Link) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether no placeholder is out of the texts of the DOM, where they are
     * put back: in a tag or attribute name, an attribute value, a comment or
     * a raw text element, or dropped with the end of the literal. The end key
     * is removed from the text it is in.
     */
    protected function placeholdersAreOnlyInText(\DOMDocument $dom, string $literal, string $endKey): bool
    {
        $xpath = new \DOMXPath($dom);
        $prefix = '"' . $this->placeholderPrefix . '"';
        $outOfText = $xpath->query(\sprintf(
            '//*[contains(name(), %1$s)] | //@*[contains(name(), %1$s) or contains(., %1$s)] | //comment()[contains(., %1$s)] | //processing-instruction()[contains(., %1$s)]'
            . ' | //text()[contains(., %1$s)][ancestor::script or ancestor::style or ancestor::textarea or ancestor::title or ancestor::xmp or ancestor::iframe or ancestor::noembed or ancestor::noframes or ancestor::noscript or ancestor::plaintext]',
            $prefix,
        ));

        if (false === $outOfText || $outOfText->length > 0) {
            return false;
        }

        $texts = $xpath->query(\sprintf('//text()[contains(., "%s")]', $endKey)) ?: [];

        foreach ($texts as $text) {
            $text->nodeValue = str_replace($endKey, '', (string) $text->nodeValue);
        }

        // libxml drops what is past the depth it stops at; any other reason
        // (an unclosed attribute, comment or doctype, depending on the libxml
        // version) could hide a placeholder
        return \count($texts) > 0 || self::depth($dom) >= self::maxDepth();
    }

    /**
     * The depth of the deepest element of the DOM.
     */
    protected static function depth(\DOMDocument $dom): int
    {
        $maxDepth = 0;
        $stack = null !== $dom->documentElement ? [[$dom->documentElement, 1]] : [];

        while ([] !== $stack) {
            [$element, $depth] = array_pop($stack);
            $maxDepth = max($maxDepth, $depth);

            foreach ($element->childNodes as $child) {
                if ($child instanceof \DOMElement) {
                    $stack[] = [$child, $depth + 1];
                }
            }
        }

        return $maxDepth;
    }

    /**
     * The depth libxml stops at, which depends on its version.
     */
    protected static function maxDepth(): int
    {
        static $maxDepth = null;

        if (null === $maxDepth) {
            $maxDepth = self::depth(self::loadInDiv(str_repeat('<b>', 5000)));
        }

        return $maxDepth;
    }

    /**
     * Parses the HTML in a div. The html and body elements are implied:
     * without them, libxml 2.14 and later drop what follows a closing tag
     * that closes the div.
     */
    protected static function loadInDiv(string $html): \DOMDocument
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', \LIBXML_HTML_NODEFDTD);

        return $dom;
    }

    /**
     * The div that loadInDiv() put the HTML in.
     */
    protected static function wrapperDiv(\DOMDocument $dom): ?\DOMElement
    {
        $wrapper = $dom->getElementsByTagName('body')->item(0)?->firstElementChild;

        return $wrapper instanceof \DOMElement && 'div' === $wrapper->nodeName ? $wrapper : null;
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
     * Whether the literal closes the html it opens: what follows it is not
     * part of this html.
     *
     * @param string[] $literal
     */
    protected function closes(array $literal): bool
    {
        $literal = array_map($this->normalizeTagSpaces(...), $literal);

        $literalString = implode('', $literal);

        // a comment after the literal tells where libxml reads what follows it
        $endKey = $this->newPlaceholderKey();
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $literalString . '<!--' . $endKey . '--></div>', \LIBXML_HTML_NOIMPLIED | \LIBXML_HTML_NODEFDTD | \LIBXML_SCHEMA_CREATE);
        $documentElement = $dom->documentElement;
        $end = $documentElement?->lastChild;

        if (null === $documentElement || !$end instanceof \DOMComment || $end->data !== $endKey || null !== $documentElement->nextSibling) {
            // the literal ends in an element left open, an attribute, a comment
            // or a raw text element
            return false;
        }

        $documentElement->removeChild($end);

        if (
            $dom->saveXML($documentElement) === '<div>' . $literalString . '</div>'
            || self::saveHtmlWithEndTags($documentElement) === '<div>' . $literalString . '</div>'
            || self::saveXmlWithEndTags($documentElement) === '<div>' . $literalString . '</div>'
        ) {
            return true;
        }

        if (RawTextElementScanner::leavesOpen($literalString)) {
            // browsers read what follows "<iframe/>" as its text
            return false;
        }

        // HTML that is not written as libxml would ("<a href=/a>b</a>",
        // "<li>&#91;</li>") is closed too, when each of its tags has its
        // pair: read as open, it would take every block that follows it
        $tracker = new HtmlTagTracker();
        $tracker->append($literalString);

        return $tracker->mayBeClosed();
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
     * Splits a text around the placeholders of the replacements (by default,
     * the markdown blocks of the html block being fixed). A placeholder found
     * twice stays as is: its node can not be in two places.
     *
     * @param array<string, Node>|null $replacements
     *
     * @return array<Node|string> texts and nodes, alternately, starting and ending with a text
     */
    protected function splitPlaceholders(string $text, ?array $replacements = null): array
    {
        $replacements ??= $this->nodesReplacements;

        if ([] === $replacements || !str_contains($text, $this->placeholderPrefix)) {
            return [$text];
        }

        $parts = preg_split('/(' . $this->placeholderPrefix . '\d+z)/', $text, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $occurrences = array_count_values($parts);
        $result = [];
        $pendingText = '';

        foreach ($parts as $part) {
            if (isset($replacements[$part]) && 1 === $occurrences[$part]) {
                array_push($result, $pendingText, $replacements[$part]);
                $pendingText = '';
            } else {
                $pendingText .= $part;
            }
        }

        $result[] = $pendingText;

        return $result;
    }

    /**
     * Serializes an element as XML, with the end tags of its empty elements:
     * "<code/>" or "<span/>" are open tags for HTML, which the next fix
     * would close. Only void elements are written as self-closed.
     */
    private static function saveXmlWithEndTags(\DOMElement $element): string|false
    {
        $xml = $element->ownerDocument?->saveXML($element, \LIBXML_NOEMPTYTAG);

        if (null === $xml || false === $xml) {
            return false;
        }

        return (string) preg_replace(
            \sprintf('/<(%s)((?:\s[^>]*)?)><\/\1>/', implode('|', self::VOID_ELEMENTS)),
            '<$1$2/>',
            $xml,
        );
    }

    /**
     * Serializes an element as HTML, with the end tag of its empty "li"
     * elements: libxml < 2.14 leaves it out, so that "<li>" alone would be
     * read as closed HTML and "<li></li>" as a tag followed by a stray end
     * tag, which a fix would add again. An empty text node makes these
     * versions write the end tag, as libxml >= 2.14 does.
     */
    private static function saveHtmlWithEndTags(\DOMElement $element): string|false
    {
        $document = $element->ownerDocument;

        if (null === $document) {
            return false;
        }

        $paddings = [];

        if (\LIBXML_VERSION < 21400) {
            foreach ([$element, ...iterator_to_array($element->getElementsByTagName('li'), false)] as $item) {
                if ('li' === $item->tagName && !$item->hasChildNodes()) {
                    $paddings[] = [$item, $item->appendChild($document->createTextNode(''))];
                }
            }
        }

        $html = $document->saveHTML($element);

        // the DOM is left as it was found
        foreach ($paddings as [$item, $padding]) {
            $item->removeChild($padding);
        }

        return $html;
    }

    /**
     * Whether the element holds a raw text element (a script or a style).
     */
    private function holdsRawText(\DOMElement $element): bool
    {
        foreach (self::RAW_TEXT_ELEMENTS as $tagName) {
            if ($element->getElementsByTagName($tagName)->length > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return iterable<Node>|null
     */
    private function fixHtmlBlock(HtmlBlock $node): ?iterable
    {
        if (null === $node->parent() || $this->isKeptAsIs($node)) {
            // the node has been removed, or belongs to HTML kept as is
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
            // the parts of the split nodes go through the fixers that follow
            $fixedNodes = $this->applyReplacementNodes($fixedNodes, $nodesReplacements);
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
                $result .= ' ' . $key . '="' . $this->encodeInertAttribute((string) $value) . '"';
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
