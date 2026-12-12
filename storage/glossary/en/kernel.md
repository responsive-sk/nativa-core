---
term: "Kernel"
aliases: ["core", "jadro"]
translation: "jadro"
---

The kernel is the slice that ships with every installation and carries
routing, the HTTP layer, the layout and the contracts modules are built on.
Its files are `src/Modules/Core` and `src/Modules/Database`.

The kernel has no Composer dependency and may not name a module.
When it needs something a module owns, it asks through a port.
