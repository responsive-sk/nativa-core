---
term: "Port"
aliases: ["ports", "kernel interface"]
translation: "port"
---

A port is the contract through which the kernel asks for something a module
owns.
The kernel may not import a module, so it calls a port and a module answers
through a registry or a provider.

`ShellContextProvider` is one: the kernel asks for the site name and never has
to know that Settings holds it.
