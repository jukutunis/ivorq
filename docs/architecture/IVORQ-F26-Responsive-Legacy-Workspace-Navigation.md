# IVORQ F26 — responsive legacy workspace navigation

Status: implementation and focused validation complete, awaiting independent exact review.  
Execution contract: IVORQ Package Execution Contract v1.22.  
Predecessor: `93e87130b95c07e97dc77d54e5cd2f03ad6890e2` / tree `a8c7eb784ea2a53354e3ed2f791af159e7a145f6`.

## Bounded operational outcome

A signed-in operational user using an existing AppLayout-backed workspace could not open any workspace navigation at a phone viewport: the only existing sidebar was hidden below the medium breakpoint. The legacy header also omitted the already-established server-verified active Property. F26 restores access to the **same existing navigation** at mobile widths and displays verified property context. It does not redesign the frozen application navigation pattern or introduce any new menu, route, endpoint, financial action, authorization grant, switching mechanism, data contract or business policy.

- A single existing permission-filtered navigation is now responsive, with a labelled disclosure, actual mobile touch targets, visible keyboard focus, Escape closure and return focus, and closure after selecting a link.
- Active section highlighting uses the current pathname rather than query/fragment text and respects path segment boundaries; active links expose `aria-current`.
- The header consumes F25's existing narrow `activeProperty` display projection and actual user name (including the resource envelope), with explicit unavailable text when missing. It never infers a Property from the user default, local storage, browser input, or a page record. Original permission predicates and all link destinations remain unchanged.
- An actual Laravel route-list check found **33/33 distinct literal link destinations**, including the existing dashboard and POST logout with the correct method. No route correction was necessary.
- The shared PageProps type documents the optional existing F25 property projection only; no server payload or backend changed.

## Focused evidence

- TypeScript `--noEmit`: exit 0. Vite production build: exit 0.
- Actual authenticated browser, two independently seeded synthetic Cloud Names/companies/properties; vendor permission only on the first, additional existing read permissions on the second. Desktop 1440, mobile 390 and tablet 1024; verified actual procurement and dashboard links, exact active context, no cross-property label, forbidden menu rows absent, scrollable longer mobile menu, 44px touch controls, keyboard disclosure/Escape focus, menu closes on navigation, current link remains marked with query string, no document overflow at mobile/tablet checks and no page errors. Source used genuine Laravel HTTP sessions and disposable PostgreSQL; no mocked UI or production data.
- PostgreSQL exact focused classes: WorkspaceShellContextTest 5 tests/76 assertions, ProcurementBrowserSessionTest 3/200, SecP01SessionGovernanceTest 4/15, NotificationScopedSessionTest 3/61, FrontDeskArrivalWorkspaceTest 6/49; **21 tests / 401 assertions**, all exit 0. Existing active baseline registry unchanged. This is a focused validation result, not a claim of the full aggregate baseline or production readiness.

## Boundary and closure

No ADR is required for this existing-contract presentation bug fix; no runtime authority, storage, route, controller, migration, permission, or dependency changes. Exact independent review is required before conditional non-force fast-forward of the canonical branch. This package does not activate any proposed ADR, commercial or financial decision, or production deployment.
