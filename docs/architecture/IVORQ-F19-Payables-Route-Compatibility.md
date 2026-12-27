# F19 — Payables workspace route and selected-form compatibility

Status: implementation locally validated, awaiting independent review. Parent: `65541f98dfebb2326188aa532ce06e2fca7ceb10` (tree `21a33604b05c4f66d843dcd5bc5aa630d4b07378`).

## Bounded technical scope

Remove the unresolved ambient browser `route()` dependency from AP/GRNI Settlement, Payment Proposal Control and Cashbook Evidence. The existing Laravel routes, methods, IDs, permission projections, confirmation and backend authority remain unchanged. The Cashbook form now synchronizes the explicit currently selected item, cashier session and payment instrument at submit rather than sending hidden inputs whose change handlers do not follow the visible selections. It retains the existing required-selection/processing gate. This is a correction of the transport contract, not a payment or approval policy.

- AP/GRNI: existing POST create/cancel proposal and settlement allocation; GET register.
- Payment Proposal: existing POST approve/reject with encoded proposal identifier; GET AP/GRNI.
- Cashbook: existing POST cash-payment-execute; GET payment proposals.

## Evidence

- Verified all 3,623 predecessor blobs and reconstructed exact parent tree.
- Final TypeScript and production Vite build, isolated actual-component harness build: exit 0.
- 12 actual browser checks, 6 intercepted synthetic same-origin Inertia requests. Exact method/path/payload for draft/cancel/allocate/approve/reject and cash execution, including deliberately changing the selected session and instrument away from defaults; links and denied-action visibility, no browser errors. Harness uses no actual backend transactions.
- Four targeted PostgreSQL classes on fresh isolated exact predecessor and candidate: both 41 tests, 3 passed, 1 failure, 37 errors, 22 assertions. Exact normalized per-test error/failure messages and source lines match (only random synthetic ULIDs, fixture suffixes and timestamps normalized). Existing legacy fixture issues include vendors.property_id removed, response assertion errors, and one allocation replay assertion. None of these four classes belongs to an active registered acceptance baseline. No waiver or registry change. Backend is NOT reported all-pass.

No production, actual financial action, role decision, security relaxation, policy change, or deployment. Independent exact source and targeted evidence acceptance required before non-force canonical fast-forward.
