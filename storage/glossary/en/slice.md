---
term: "Slice"
aliases: ["platok", "kernel slice"]
translation: "platok"
---

A slice is a part of the tree that travels whole: `Modules\Core`,
`Modules\Database`, the tooling and the default presentation.
An installable module is something else, added to the tree and removed from it.

A kernel-only tree has exactly four slices,
and `KernelOnlyBootTest` proves it boots with them and no `vendor/`.
