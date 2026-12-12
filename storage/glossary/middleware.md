---
term: "Middleware"
aliases: ["middleware vrstva", "pipeline"]
translation: "middleware"
---

Middleware je krok pipeline, cez ktorý prejde každá požiadavka pred routrom
alebo po ňom.
V tomto strome je to napríklad locale, CSRF, rate limit a bezpečnostné
hlavičky.

Krok sa registruje cez `#[AsMiddleware]` a musí mať konštruktor bez
povinných argumentov, aby ho discovery vedel postaviť.
