---
term: "Lockfile"
aliases: ["lock file"]
translation: "lockfile"
---

A lockfile pins the exact versions of the dependencies: `composer.lock`,
`pnpm-lock.yaml` and `lekalo.lock`.
A committed lockfile means the build is the same on every machine.

`lekalo lock --check` proves the model and the lockfile agree,
and CI installs with `--frozen-lockfile`, so a difference is a red run.
