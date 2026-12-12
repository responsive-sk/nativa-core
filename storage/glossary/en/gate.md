---
term: "Gate"
aliases: ["CI gate"]
translation: "brana"
---

A gate is a check that answers one question and fails on the wrong answer.
`make gates` prints every gate from `toolchain.json`,
so a list in the docs cannot go stale and nobody keeps a second copy.

Each gate has one owner in the registry
and `ToolchainRegistryContractTest` keeps the make targets and the CI jobs in
step with it.
