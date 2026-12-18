# Escaping fixtures

Each `<category>/<name>-in.md` is fixed, and `EscapingFixturesTest` checks that:

1. the fixed Markdown is exactly `<name>-out.md`, or `<name>-out.libxml-2.14.md`
   with libxml 2.14 or later when the HTML5 tokenizer of these versions parses
   the input differently;
2. fixing it again does not change it (from the second pass at most);
3. it renders no more active content than the input, with each of these
   renderers: commonmark's default, `html_input: escape`, the Attributes
   extension, and the Footnote and TaskList extensions together.

Active content means event handler attributes (`onerror`...), unsafe URLs
(`javascript:`, `vbscript:`, `data:` other than images) and `script`,
`iframe`, `object` or `embed` elements. With the renderers that render raw
HTML, links, images, task list checkboxes and footnote references count too:
text must never turn into one of them.

To add a case, write its `-in.md`, and the output you expect in its
`-out.md`. The files are read as is: a trailing newline in `-in.md` is part
of the input.

| Category | What the inputs hold |
| --- | --- |
| `braces` | Braces in text, which the Attributes extension could read as attributes |
| `brackets` | Brackets in text, and GitHub alerts (`> [!NOTE]`), the only brackets kept unescaped |
| `code-delimiters` | Code whose content holds backticks or fences, and backticks out of code |
| `footnotes` | Footnotes of several blocks, and footnotes whose content or neighbours could make a link |
| `html-payloads` | HTML whose attributes, comments or text hold a payload that a browser never runs |
| `html-task-lists` | HTML list items starting with `[ ]` or `[x]` |
| `html-urls` | HTML URLs holding a `\`, a tab, a newline or spaces around, which browsers read as another URL than their percent-encoded form |
| `line-starts` | Paragraph lines that could start a block once written: after a node written as nothing (an empty code span or span) or as spaces, after a hard break, or in a setext heading of several lines |
| `link-prefixes` | A `!` or a `^` right before a link or a footnote reference, or starting a link text |
| `link-texts` | Links and images whose text holds brackets, an HTML link or an anchor, whose title holds HTML or Markdown, and anchors without `href`, which are not links |
| `raw-text-elements` | Elements whose content browsers read as text (`script`, `textarea`, `title`...) or do not render (`template`), self-closed or not closed: what follows them is not markup |
| `stability` | Inputs whose fixed Markdown used to change again at the next fix, or at each fix: empty list items, attributes left alone or detached from their block, thematic breaks in list items, blocks in table cells |
| `unexpected-inputs` | Small inputs that used to throw |
| `unsafe-html-urls` | HTML links and images with an unsafe URL, which must stay HTML |
