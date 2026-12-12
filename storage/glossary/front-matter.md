---
term: "Front matter"
aliases: ["hlavička súboru", "frontmatter", "yaml hlavička"]
translation: "front-matter"
---

Front matter je blok medzi dvoma `---` riadkami na začiatku markdown súboru.
Nesie metadáta článku alebo pojmu: názov, dátum, tagy, kategóriu a stav
publikovania.

Parsuje ho `MarkdownRenderer::extractFrontMatter()`, takže článok aj pojem
čítajú hlavičku rovnakým pravidlom.
