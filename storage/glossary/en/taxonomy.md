---
term: "Taxonomy"
aliases: ["taxonomia", "classification"]
translation: "taxonomia"
---

Taxonomy is the set of tags and categories an article carries in its front
matter.
A tag is a free facet, a category is one and required.

A tag's address is built by `Slug::segment()`, so `architektúra` links at
`/blog/tags/architektura`.
Diacritics fold to ASCII and a full stop becomes a dash.
