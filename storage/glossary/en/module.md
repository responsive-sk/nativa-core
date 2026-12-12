---
term: "Module"
aliases: ["modules", "modul"]
translation: "modul"
---

A module is one self-contained slice of the tree under `modules/<Name>/`,
installed into a running application with `php bin/nativa module:add <Name>`.
The installed copy lives in `src/Modules/<Name>` and is removed with
`module:remove`.

A module may import the kernel, the kernel may not import a module.
That rule is what keeps the shipped core separable from what an operator
switches on.
