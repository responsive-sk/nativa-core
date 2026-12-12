---
term: "Catalogue"
aliases: ["module catalogue", "katalog"]
translation: "katalog"
---

The catalogue is `modules/catalogue.json`, the list of modules this tree knows.
Each entry names the module, its dependencies and whether it is a theme.

The catalogue is not an installation.
`src/Modules/<Name>` is operator state, written by `module:add`,
while the catalogue is the source it installs from and the measure it is
checked against.
