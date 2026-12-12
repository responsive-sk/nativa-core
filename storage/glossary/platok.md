---
term: "Plátok"
aliases: ["slice", "plátky"]
translation: "slice"
---

Plátok je časť stromu, ktorá cestuje celá: `Modules\Core`, `Modules\Database`,
nástroje a predvolená prezentácia.
Inštalovateľný modul je niečo iné, ten sa do stromu pridáva a odoberá.

Kernel-only strom má práve štyri plátky
a `KernelOnlyBootTest` overuje, že sa s nimi rozbehne bez `vendor/`.
