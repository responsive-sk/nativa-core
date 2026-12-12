---
term: "Téma"
aliases: ["temy", "theme"]
translation: "theme"
---

Téma je modul, ktorý kreslí vzhľad stránky: hlavičku, pätičku a skladanie
obsahu, ktorý jej odovzdá jadro.
Autorom je strom `modules/Themes/<Nazov>/`, inštalovaná kópia je
`src/Modules/Themes/<Nazov>`.

Téma nesmie importovať obsahový modul, napríklad Blog.
Inak by sa Blog dal odstrániť až po téme, ktorá ho už nepotrebuje.
