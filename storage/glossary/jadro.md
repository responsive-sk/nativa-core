---
term: "Jadro"
aliases: ["kernel", "core"]
translation: "kernel"
---

Jadro je časť stromu, ktorá sa dodáva vždy a nesie routing, HTTP vrstvu,
layout a kontrakty, na ktorých stoja moduly.
Jeho súbory nájdeš v `src/Modules/Core` a `src/Modules/Database`.

Jadro nemá žiadnu závislosť z Composeru a nesmie pomenovať modul.
Keď potrebuje niečo, čo vlastní modul, pýta si to cez port.
