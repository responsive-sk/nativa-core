---
term: "Profile"
aliases: ["export profile"]
translation: "profil"
---

A profile is a directory, `bin/export/<slug>/`, that says what an export
carries and what stays behind.
`profile.json` names the modules, the target and the deployment,
and `prune.txt` lists the paths that are left out, each with its reason.

The profile is why two exports from one commit look different
and still withhold nothing a reader should get.
