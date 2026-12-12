---
term: "Seam"
aliases: ["sev", "database seam"]
translation: "sev"
---

A seam is the one place where the tree touches its surroundings
and where an implementation can be replaced without touching the rest.
The database seam is `Driver` in the Database module: SQLite, PostgreSQL and
MariaDB differ behind it, not in every query.

A seam is not a layer.
It is one file with one decision, which is why it can be read whole.
