---
term: "Dialect"
aliases: ["sql dialect"]
translation: "dialekt"
---

A dialect is the layer that translates one piece of SQL into a particular
engine's spelling.
It decides booleans, timestamps, conflict clauses, the column probe and the
error codes.
A module writes one statement and the dialect says how it is spoken in
SQLite, PostgreSQL or MariaDB.

The owner is `SqlDialect` in the Database module, the only place an engine is
named.
A fourth engine is therefore a [new ADR](/docs/adr/0002-database-engines), not
a new branch in every query.
