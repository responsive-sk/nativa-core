---
term: "Dialekt"
aliases: ["dialect", "sql dialekt"]
translation: "dialect"
---

Dialekt je vrstva, ktorá prekladá jeden zápis SQL do reči konkrétneho engine.
Rozhoduje o boolean hodnotách, časových razítkach, konfliktových klauzulách,
sonde na stĺpec a o chybových kódoch.
Modul napíše jedno SQL a dialekt určí, ako sa to isté povie v SQLite,
PostgreSQL alebo MariaDB.

Vlastní ho `SqlDialect` v module Database, jediné miesto, kde sa engine
pomenúva.
Štvrtý engine je preto [nové ADR](/docs/adr/0002-database-engines), nie nová
vetva v každom dotaze.
