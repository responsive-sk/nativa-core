---
term: "Port"
aliases: ["ports", "rozhranie jadra"]
translation: "port"
---

Port je kontrakt, ktorým jadro žiada niečo, čo vlastní modul.
Jadro nesmie importovať modul, takže volá port a odpoveď dodá modul cez
registry alebo providera.

Príkladom je `ShellContextProvider`: jadro sa pýta na názov stránky
a nemusí vedieť, že ho drží Settings.
