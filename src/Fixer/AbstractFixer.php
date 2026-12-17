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

use Psr\Log\LoggerInterface;

abstract class AbstractFixer
{
    public function __construct(
        protected readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Whether the URL has a scheme (RFC 3986), like "https:", "mailto:",
     * "tel:" or "data:".
     */
    protected function hasScheme(string $url): bool
    {
        return 1 === preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url);
    }

    /**
     * Converts an absolute URL of one of the site domains, matched by the
     * pattern, to a root-relative URL. The URL is left untouched when what
     * follows the domain would not be a path of the site: "//evil.net" or
     * "/\evil.net" would point to another host.
     */
    protected function relativizeInternalUrl(string $url, ?string $internalDomainsPattern): string
    {
        if (null === $internalDomainsPattern) {
            return $url;
        }

        $relativeUrl = preg_replace($internalDomainsPattern, '', $url, 1, $count);

        if (null === $relativeUrl || 0 === $count) {
            return $url;
        }

        if ('' === $relativeUrl || \in_array($relativeUrl[0], ['?', '#'], true)) {
            return '/' . $relativeUrl;
        }

        if (1 !== preg_match('#^/(?![/\\\\])#', $relativeUrl)) {
            return $url;
        }

        return $relativeUrl;
    }

    /**
     * Whether the URL is a bare relative path ("images/image.jpg") that has
     * to be made relative to the root of the site by prefixing it with "/".
     * URLs with a scheme, root-relative or protocol-relative URLs, fragments
     * and queries are left untouched.
     */
    protected function needsRootPrefix(string $url): bool
    {
        return !$this->hasScheme($url)
            && !str_starts_with($url, '/')
            && !str_starts_with($url, '://')
            && !str_starts_with($url, '#')
            && !str_starts_with($url, '?');
    }
}
