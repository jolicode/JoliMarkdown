<?php

/*
 * This file is part of JoliCode's "markdown fixer" project.
 *
 * (c) JoliCode <coucou@jolicode.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JoliMarkdown;

use JoliMarkdown\Fixer\FencedCodeFixer;
use JoliMarkdown\Fixer\HtmlBlockFixer;
use JoliMarkdown\Fixer\HtmlInlineFixer;
use JoliMarkdown\Fixer\ImageFixer;
use JoliMarkdown\Fixer\LinkFixer;
use JoliMarkdown\Fixer\LinkPrefixEscaper;
use JoliMarkdown\Fixer\TextFixer;
use JoliMarkdown\Renderer\MarkdownRenderer;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Parser\MarkdownParser;
use League\HTMLToMarkdown\Converter\TableConverter;
use League\HTMLToMarkdown\Environment as HTMLToMarkdownEnvironment;
use League\HTMLToMarkdown\HtmlConverter;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class MarkdownFixer
{
    /**
     * Maximum nesting depth used when no environment is given. Deeply nested
     * input (e.g. thousands of ">" in a row) otherwise leads to unbounded
     * recursion, which crashes the PHP process.
     */
    public const DEFAULT_MAX_NESTING_LEVEL = 100;

    private readonly MarkdownParser $markdownParser;
    private readonly DocumentFixer $documentFixer;
    private readonly LinkPrefixEscaper $linkPrefixEscaper;
    private readonly MarkdownRenderer $markdownRenderer;
    private readonly LoggerInterface $logger;

    public function __construct(
        ?Environment $environment = null,
        ?LoggerInterface $logger = null,
    ) {
        if (null === $environment) {
            $environment = new Environment([
                'max_nesting_level' => self::DEFAULT_MAX_NESTING_LEVEL,
            ]);
        }

        $environment->addExtension(new MarkdownRendererExtension());

        $internalDomainsPattern = null;
        $internalDomains = $environment->getConfiguration()->get('joli_markdown/internal_domains');

        if (\is_array($internalDomains) && 0 !== \count($internalDomains)) {
            // the host must end right after the domain, and the leading
            // slash of the path is kept so that only site paths are produced
            $internalDomainsPattern = \sprintf(
                '#^(?:(?:https?)?:)?//(?:%s)(?=[/?\#]|$)#i',
                implode('|', array_map(
                    static fn (mixed $domain): string => preg_quote((string) $domain, '#'),
                    $internalDomains,
                )),
            );
        }

        $this->markdownParser = new MarkdownParser($environment);
        $this->markdownRenderer = new MarkdownRenderer($environment);

        $htmlConverterEnvironment = new HTMLToMarkdownEnvironment();
        $htmlConverterEnvironment->addConverter(new TableConverter());
        $htmlConverter = new HtmlConverter($htmlConverterEnvironment);
        $this->logger = $logger ??= new NullLogger();
        $this->linkPrefixEscaper = new LinkPrefixEscaper();
        $this->documentFixer = new DocumentFixer([
            new FencedCodeFixer($logger),
            new HtmlBlockFixer($logger, $htmlConverter),
            new HtmlInlineFixer($logger, $htmlConverter),
            new ImageFixer($logger, $internalDomainsPattern),
            new LinkFixer($logger, $internalDomainsPattern),
            new TextFixer($logger),
        ]);
    }

    public function fix(string $inputMarkdown): string
    {
        if (!mb_check_encoding($inputMarkdown, 'UTF-8')) {
            // the parser only accepts UTF-8: invalid bytes are replaced by "?"
            // so that the fixed markdown differs from the input
            $this->logger->notice('Invalid UTF-8 bytes replaced');
            $inputMarkdown = mb_scrub($inputMarkdown, 'UTF-8');
        }

        $document = $this->markdownParser->parse($inputMarkdown);
        $fixedDocument = $this->documentFixer->fix($document);
        $this->linkPrefixEscaper->escape($fixedDocument);

        return $this->markdownRenderer->renderDocument($fixedDocument)->getContent();
    }
}
