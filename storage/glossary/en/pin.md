---
term: "Pin"
aliases: ["pinned version", "checksum pin"]
translation: "pin"
---

A pin is a tool version together with its target platform and its sha256
checksum.
It is read from `toolchain.json` at run time
and never copied into prose or into a script.

The two files that do spell a pin are held against the registry by a test.
A version bump happens in one place and the rest is computed from it.
