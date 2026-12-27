# F20 — General Cashier and Banking route compatibility

Status: implementation complete; independent review required before canonical advancement.

## Boundary

Parent: F19 `f01a2e961e24e91618db263eafc402554d62b72a` (tree `3c0e347e195a19284ae18ea4396861d9f921bbd0`). All 3,624 predecessor blobs were verified against the reconstructed Git tree. Exactly two runtime files change: GeneralCashierOperationsWorkspace and BankingOperationsWorkspace. Replace ambient undefined route() references with the existing registered same-origin endpoints. Nine cashier POSTs (session open, instrument, counts, baseline, void, cash return/reversal, bank return/reversal); two banking POSTs (execute/reconcile); one Cashbook evidence GET link. No new endpoint, request fields, business rules, permissions, role grants, migrations, transactions, or deployment. Server authority remains unchanged.

## Evidence

- TypeScript noEmit and Vite production build passed. Actual component harness production build passed.
- Chromium exercised 14 checks, 11 intercepted synthetic Inertia POSTs (each method, path and selected payload asserted); Cashbook GET href and both denied workspace action gates checked. No requests reached real finance services; no page or console errors.
- Fresh isolated PostgreSQL candidate and exact F19 predecessor individually ran the six existing diagnostic classes. Each side: 44 tests, 5 passed, 39 errors, 0 failures, 76 assertions. All per-test diagnostic signatures match after normalizing only synthetic ULIDs, vendor suffix and timestamp. Existing vendor schema fixture and test-response adapter/session failures remain. This is diagnostic parity, not a green backend suite or production acceptance.
- Banking-master-baseline-v2-candidate is not active; none of the six classes appear in an active baseline. No registry edit or new waiver.
- Independent source and evidence review is required. Do not infer that transport compatibility verifies actual business operations or authorization.

## Follow-up

Resolve remaining registered route compatibility in GRNI and Banking Migration under existing policy. Separately investigate and restore stale backend fixture coverage without weakening source authority or security.
