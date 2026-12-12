---
term: "Export"
aliases: ["exportovaný strom", "generovaný strom"]
translation: "export"
---

Export je strom vygenerovaný z jedného commitu tohto repozitára.
Robí ho `bin/build/export-core.sh` podľa profilu,
takže verejný `nativa-core` aj klientský `nativa-resp` vzniknú z toho istého
zdroja.

Export sa needituje.
Zmena sa spraví tu a export sa vygeneruje znova,
inak sa dva stromy rozídu a oprava v jednom z druhého zmizne.
