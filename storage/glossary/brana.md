---
term: "Brána"
aliases: ["gate"]
translation: "gate"
---

Brána je kontrola, ktorá odpovie na jednu otázku a pri zlej odpovedi spadne.
`make gates` vypíše všetky brány z `toolchain.json`,
takže zoznam v dokumentácii nezostarne a nemusí sa udržiavať druhýkrát.

Každá brána má jedného vlastníka v registri
a `ToolchainRegistryContractTest` stráži,
že make target aj CI job zostanú v zhode s ním.
