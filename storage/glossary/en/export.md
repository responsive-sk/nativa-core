---
term: "Export"
aliases: ["exported tree", "generated tree"]
translation: "export"
---

An export is a tree generated from one commit of this repository.
`bin/build/export-core.sh` builds it from a profile,
so the public `nativa-core` and the client `nativa-resp` come from the same
source.

An export is never edited.
The change is made here and the export is regenerated,
otherwise the two trees drift and a fix in one of them disappears.
