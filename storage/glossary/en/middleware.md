---
term: "Middleware"
aliases: ["middleware layer", "pipeline"]
translation: "middleware"
---

Middleware is one step of the pipeline every request walks before or after
the router.
In this tree that is the locale, CSRF, rate limiting and the security headers.

A step registers through `#[AsMiddleware]` and needs a constructor with no
required argument, so discovery can build it.
