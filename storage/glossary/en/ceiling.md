---
term: "Ceiling"
aliases: ["strop", "lint ceiling"]
translation: "strop"
---

A ceiling is the number a check measures against and fails at.
`config/page-budget.json` holds a ceiling in bytes per theme and surface,
and `make mago-lint` holds a ceiling on the number of findings, zero today.

A ceiling cannot be dodged by raising it.
Raising it is a decision, and it belongs in the commit with its reason.
