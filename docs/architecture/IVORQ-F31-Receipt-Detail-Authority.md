# IVORQ F31 — Controlled Goods Receipt detail authority

Parent: `817504e2b2d02a0aaa0e0b4a15b8197ce51833c4` (F30).
Scope: direct receipt detail and existing action capability projection, not a new commercial policy or permission.

## Verified failure on parent

Four genuine authenticated PostgreSQL session tests on unchanged runtime demonstrated that a user with only purchase-order read access could load a same-property receipt detail (HTTP 200 instead of 403); authorized ledger, receiving and exception-resolver cohorts could also encounter HTTP 500 when unassigned permission definitions were absent. The detail serialized purchase-order lines without their existing remaining-quantity accessor; the client rendered receiving controls unconditionally by receipt status.

## Bounded correction

- The existing receiving/ledger-view workspace read authority under ADR-080 now protects direct receipt detail; the existing independent exception-resolution permission retains access to its direct detail and post-action redirect without obtaining workspace or receiving authority.
- Retain the property's existing scoped route binding and explicitly deny mismatched or missing active property before loading related detail.
- Check the already-existing direct permissions using the same safe query variant as the workspace; absent definitions deny rather than throw. No new permission definitions, roles, grants, routes, database changes or business rules.
- Project separate receiving/workspace/report/resolution capabilities. Only users holding receiving permission see readiness, sensitive confirmation and posting controls; resolver-only users keep controlled resolution/void actions and do not get an inaccessible workspace link. Server mutation gates and service state/confirmation enforcement remain authoritative.
- Append the same existing computed decimal remaining-quantity accessor to the receipt detail projection. No quantity, posting or exception calculation changed.

## Validation

Four new genuine session tests passed (76 assertions): local order-reader denial, scoped ledger read, receiving controls, resolver-only direct detail, foreign property denial and direct ledger mutation denial. No production operation or data touched.

- Exact regression run: 48 tests, 933 assertions, all pass across the handoff, workspace shell, procurement browser-session, SEC-P01, notification, frontdesk and focused controlled quantity/posting suites (new four cases included, not double-counted).
- TypeScript and Vite production build pass.
- Four real isolated Chromium authentication cohorts (order reader, ledger viewer, receiver and resolver-only), both draft and confirmation-pending states, real same-property detail and foreign-property denial, desktop/mobile checks, correct granted action visibility and zero receipt mutation requests or page errors. Two earlier harness attempts timed out on an unrelated frontdesk redirect; final harness verifies the actual authenticated direct receipt HTTP response rather than assuming a client landing URL.
- Independent exact-tree review required before canonical fast-forward. No deployment, new policy, or full-suite acceptance is implied.
