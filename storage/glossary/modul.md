---
term: "Modul"
aliases: ["moduly", "module"]
translation: "module"
---

Modul je samostatná časť stromu pod `modules/<Nazov>/`, ktorá sa do bežiacej
aplikácie dostane príkazom `php bin/nativa module:add <Nazov>`.
Inštalovaná kópia potom leží v `src/Modules/<Nazov>` a dá sa odstrániť
príkazom `module:remove`.

Modul smie importovať jadro, jadro nesmie importovať modul.
Toto pravidlo drží hranicu medzi tým, čo sa dodáva vždy, a tým, čo si
prevádzka zapína.
