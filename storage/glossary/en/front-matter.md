---
term: "Front matter"
aliases: ["frontmatter", "yaml header", "hlavicka suboru"]
translation: "front-matter"
---

Front matter is the block between the two `---` lines at the top of a markdown
file.
It carries the metadata of an article or a term: title, date, tags, category
and the publication flag.

`MarkdownRenderer::extractFrontMatter()` parses it, so an article and a term
read their header by the same rule.
