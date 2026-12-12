---
term: "Pin"
aliases: ["verzia s odtlačkom", "pinned version"]
translation: "pin"
---

Pin je verzia nástroja spolu s cieľovou platformou a odtlačkom sha256.
Číta sa z `toolchain.json` v čase behu
a nikdy sa neprepisuje do prózy ani do skriptu.

Dva súbory, ktoré pin predsa len vyslovia, stráži test proti registru.
Keď sa verzia zvýši, zvýši sa na jednom mieste a zvyšok sa dopočíta.
