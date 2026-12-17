<?php

/*
 * This file is part of JoliCode's "markdown fixer" project.
 *
 * (c) JoliCode <coucou@jolicode.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JoliMarkdown\Parser\Inline;

use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * Marks a GitHub alert marker ("[!NOTE]" alone on the first line of a blockquote)
 * while the source is still known: once parsed, "\[!NOTE]" and "[!NOTE]"
 * give the same text, and only the unescaped one is an alert.
 */
final class GithubAlertMarkerParser implements InlineParserInterface
{
    public const DATA_KEY = 'github_alert_marker';

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('\[!(?i:NOTE|TIP|IMPORTANT|WARNING|CAUTION)\]');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        $marker = $inlineContext->getFullMatch();
        $next = $cursor->peek(\strlen($marker));
        $paragraph = $inlineContext->getContainer();

        if (
            0 !== $cursor->getPosition()
            || (null !== $next && "\n" !== $next)
            // alerts only start the first paragraph of a blockquote
            || !$paragraph instanceof Paragraph
            || null !== $paragraph->previous()
            || !$paragraph->parent() instanceof BlockQuote
            // "[!NOTE]" with a definition is a link
            || $inlineContext->getReferenceMap()->contains(substr($marker, 1, -1))
        ) {
            return false;
        }

        $cursor->advanceBy(\strlen($marker));
        $inlineContext->getContainer()->appendChild(new Text($marker, [self::DATA_KEY => true]));

        return true;
    }
}
