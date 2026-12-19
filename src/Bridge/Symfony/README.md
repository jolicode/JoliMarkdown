# JoliMarkdownBundle

This bundle integrates [the JoliMarkdown library](https://github.com/jolicode/JoliMarkdown) into Symfony projects.

## Requirements

The bundle supports the maintained Symfony versions: 6.4, 7.4 and 8.1 or later. Older versions are not tested and may not work.

## Install

Register the bundle `JoliMarkdown\Bridge\Symfony\JoliMarkdownBundle` in your kernel:

```php
// config/bundles.php
return [
    // ...
    JoliMarkdown\Bridge\Symfony\JoliMarkdownBundle::class => ['all' => true],
];
```

Define the fixer configuration in `config/packages/joli_markdown.yaml`:

```yaml
joli_markdown:
    internal_domains: ['example.com']
    prefer_asterisk_over_underscore: true
    unordered_list_marker: '-'
    # Maximum nesting depth of Markdown blocks and inlines (League CommonMark
    # "max_nesting_level" option). Bounds the recursion on deeply nested input,
    # which would otherwise crash the PHP process. Defaults to 100.
    max_nesting_level: 100
```

## Usage

Once the bundle is loaded, a new service is made available: `JoliMarkdown\MarkdownFixer` - it is an instance of `JoliMarkdown\MarkdownFixer` configured as per the bundle configuration.

You may use it as you wish:

```php
use JoliMarkdown\MarkdownFixer;

class HelloController
{
    public function index(MarkdownFixer $fixer)
    {
        $markdown = <<<MARKDOWN
            # A sample Markdown document

            Some paragraph here with an image <img src="/image.png" alt="description" /> inside.
        MARKDOWN;

        $fixedMarkdown = $fixer->fix($markdown);
        // # A sample Markdown document

        // Some paragraph here with an image ![description](/image.png) inside.
    }
}
```

If you need dynamic configuration capabilities for the fixer, rather use the lower level library.

### Markdown validator

A markdown validator is available:

```php
<?php
// src/Entity/Article.php

use JoliMarkdown\Bridge\Symfony\Validator\Markdown;

class Article
{
    #[Markdown()]
    public string $markdownBody;
}
```

The constraint has two messages: `message`, used when the fixer would change the value (the fixed Markdown is available as `{{ syntax }}`), and `invalidMessage`, used when the fixer fails on the value, which then is never a server error.

The validator runs the fixer on the value, and the time this takes grows with the size of the Markdown. When the value comes from users (a public form, an API), limit its size before it reaches the fixer. Symfony runs all the constraints of a property even when one of them fails, so wrap them in `Sequentially`, for the `Markdown` constraint to be skipped when the value is too long:

```php
<?php
// src/Entity/Article.php

use JoliMarkdown\Bridge\Symfony\Validator\Markdown;
use Symfony\Component\Validator\Constraints as Assert;

class Article
{
    #[Assert\Sequentially([
        new Assert\Length(max: 50000),
        new Markdown(),
    ])]
    public string $markdownBody;
}
```

Choose the maximum length according to your content: a document of 50,000 characters is usually fixed in less than a second.
