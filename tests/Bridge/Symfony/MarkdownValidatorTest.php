<?php

/*
 * This file is part of JoliCode's "markdown fixer" project.
 *
 * (c) JoliCode <coucou@jolicode.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JoliMarkdown\Tests\Bridge\Symfony;

use JoliMarkdown\Bridge\Symfony\Validator\Markdown;
use JoliMarkdown\Bridge\Symfony\Validator\MarkdownValidator;
use JoliMarkdown\MarkdownFixer;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @internal
 *
 * @extends ConstraintValidatorTestCase<MarkdownValidator>
 */
#[CoversClass(MarkdownValidator::class)]
final class MarkdownValidatorTest extends ConstraintValidatorTestCase
{
    private ?MarkdownFixer $markdownFixer = null;

    public function testValidMarkdownHasNoViolation(): void
    {
        $this->validator->validate("# Title\n", new Markdown());

        $this->assertNoViolation();
    }

    public function testFixableMarkdownHasAViolation(): void
    {
        $constraint = new Markdown();
        $this->validator->validate('<p>text</p>', $constraint);

        $this->buildViolation($constraint->message)
            ->setParameter('{{ syntax }}', "text\n")
            ->assertRaised()
        ;
    }

    /**
     * An input that makes the fixer fail is reported as a violation, never
     * as a server error.
     */
    public function testFixerFailureIsAViolation(): void
    {
        $this->markdownFixer = $this->createStub(MarkdownFixer::class);
        $this->markdownFixer->method('fix')->willThrowException(new \TypeError('failure'));
        $this->validator = $this->createValidator();
        $this->validator->initialize($this->context);

        $constraint = new Markdown();
        $this->validator->validate('anything', $constraint);

        $this->buildViolation($constraint->invalidMessage)->assertRaised();
    }

    protected function createValidator(): ConstraintValidatorInterface
    {
        return new MarkdownValidator($this->markdownFixer ?? new MarkdownFixer());
    }
}
