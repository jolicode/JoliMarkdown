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

use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Node;
use Psr\Log\LoggerInterface;

class ImageFixer extends AbstractFixer implements FixerInterface
{
    public function __construct(
        protected readonly LoggerInterface $logger,
        private readonly ?string $internalDomainsPattern = null,
    ) {
    }

    public function getName(): string
    {
        return 'Image';
    }

    public function supports(Node $node): bool
    {
        return $node instanceof Image;
    }

    public function fix(Node $node): ?iterable
    {
        if ($node instanceof Image) {
            $node->setUrl($this->relativizeInternalUrl($node->getUrl(), $this->internalDomainsPattern));

            if ($this->hasScheme($node->getUrl())) {
                if (1 === preg_match('#^https?:#i', $node->getUrl())) {
                    $this->logger->notice(
                        \sprintf(
                            'Image with absolute path found: %s',
                            $node->getUrl(),
                        )
                    );
                }

                return null;
            }

            if ('' !== $node->getUrl() && $this->needsRootPrefix($node->getUrl())) {
                $node->setUrl('/' . $node->getUrl());
            }

            return new \ArrayObject([$node]);
        }

        return null;
    }
}
