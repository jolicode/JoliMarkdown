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

use JoliMarkdown\Parser\Inline\GithubAlertMarkerParser;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;

class TextFixer extends AbstractFixer implements FixerInterface
{
    public function getName(): string
    {
        return 'Text';
    }

    public function supports(Node $node): bool
    {
        return $node instanceof Text;
    }

    public function fix(Node $node): ?iterable
    {
        if ($node instanceof Text) {
            if ($htmlNode = $this->fixBrokenAbbr($node)) {
                return new \ArrayObject([$htmlNode]);
            }

            $literal = preg_replace([
                '/&/u',
                "/\u{a0}/u",
                '/</u',
                '/>/u',
                '/\\\\/',
                // a code span, or attributes (with the attributes extension)
                '/([`{])/',
            ], [
                '&amp;',
                '&nbsp;',
                '&lt;',
                '&gt;',
                '\\\\\\\\',
                '\\\\$1',
            ], $node->getLiteral());

            if (null !== $literal) {
                $literal = $this->escapeBrackets($node, $literal);
            }

            if ($literal !== $node->getLiteral() && null !== $literal) {
                $node->setLiteral($literal);
            }

            return new \ArrayObject([$node]);
        }

        return null;
    }

    /**
     * Escapes every bracket, so that text never turns into a link, an image,
     * a footnote or a task list marker. Only an unescaped GitHub alert marker,
     * like "[!NOTE]" alone on the first line of a blockquote, is kept as is:
     * no reference definition is ever written back, so it can not become a
     * link.
     */
    private function escapeBrackets(Text $node, string $literal): string
    {
        if (
            $node->data->get(GithubAlertMarkerParser::DATA_KEY, false)
            && null === $node->previous()
            && ($paragraph = $node->parent()) instanceof Paragraph
            && null === $paragraph->previous()
            && $paragraph->parent() instanceof BlockQuote
        ) {
            return $literal;
        }

        return (string) preg_replace('/([\[\]])/', '\\\\$1', $literal);
    }

    private function fixBrokenAbbr(Text $node): ?HtmlInline
    {
        $literal = preg_replace('/^<abbr\s+title=["”]?([^>"”]+)["”]?>(.*)$/u', '<abbr title="$1">$2</abbr>', $node->getLiteral(), -1, $count);

        if (null !== $literal && $count > 0 && ($nextNode = $node->next()) && $nextNode instanceof HtmlInline) {
            $nextNodeLiteral = trim($nextNode->getLiteral());

            if (str_starts_with($nextNodeLiteral, '</abbr>')) {
                $htmlNode = new HtmlInline($literal);
                $node->replaceWith($htmlNode);

                if ('</abbr>' === $nextNodeLiteral) {
                    $nextNode->detach();
                } else {
                    $nextNode->setLiteral(substr($nextNode->getLiteral(), 7));
                }

                return $htmlNode;
            }
        }

        return null;
    }
}
