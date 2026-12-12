---
term: "Lockfile"
aliases: ["lock file"]
translation: "lockfile"
---

Lockfile je súbor, ktorý pinuje presné verzie závislostí: `composer.lock`,
`pnpm-lock.yaml` a `lekalo.lock`.
Commitnutý lockfile znamená, že build je rovnaký na každom stroji.

`lekalo lock --check` overí, že model a lockfile sedia,
a CI inštaluje s `--frozen-lockfile`, takže rozdiel je červený beh.
