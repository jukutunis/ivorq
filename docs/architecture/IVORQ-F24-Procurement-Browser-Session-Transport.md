# F24 — Procurement browser-session transport

Status: implementation complete, awaiting independent exact review. Scope: existing ProcurementWorkspace mutations only; no change to permissions, approval, business policy, data schema, bearer API routes or production deployment.

## Reproduced issue

A fresh local HTTP process with a disposable PostgreSQL fixture, actual browser-session login (302) and authenticated Procurement GET (200) returned 401 for the existing `/purchasing/vendors` JSON POST using the browser cookie. The registered bearer route does not start a web session. A same-kernel PHPUnit attempt initially returned 201 because its session object persisted between requests; it is not real HTTP evidence.

## Repair

Map the existing 18 POST/PUT workspace operations to explicit `/operations/procurement/actions/...` routes with the established web authentication, CSRF, authenticated-session governance, permission-team and active Property middleware. All routes resolve to the exact existing controller methods and parameter names. Frontend URL changes only; dialogs, payloads, revision response and workflow logic unchanged. No new GET/DELETE actions, permission grants or bearer-route edits.

## Evidence (isolated, synthetic)

- PHP syntax, TypeScript and Vite build passed.
- New guarded PostgreSQL test: 3/3, 200 assertions, every route mapping + middleware, actual web login, vendor creation/update, foreign company and forbidden actor, revoked session denial.
- Real local HTTP: baseline 4/4 observations; candidate 10/10 including original bearer-cookie 401, missing CSRF 419, foreign company payload 422, authorized create 201, foreign vendor edit 403 and local edit 200.
- Actual Chromium, genuine built Procurement page and database: create 201, update 200, explicit confirmation then synthetic vendor approval 200. Three real action requests, zero page errors. No real commercial records.
- Fresh parent and candidate existing diagnostic suites: 18 cases each, identical normalized per-case results (4 pass, 7 existing failures, 7 existing errors, 43 assertions); not a green full suite or a waiver.
