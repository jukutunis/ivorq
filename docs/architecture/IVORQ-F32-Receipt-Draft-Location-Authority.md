# IVORQ F32 — Transactional Goods Receipt draft destination authority

Parent: `c90a4b2f9550ef8eadcd8d28020641214db222ba` (F31).
Scope: draft receipt destination validation already required by the HTTP receiving form (F29). No new location/receiving business policy or permission.

## Verified failure on parent

The controller required a current-property, non-deleted inventory location. However the service copied the caller's raw destination into receipt lines without validating it inside the receipt transaction. Six isolated PostgreSQL cases on unchanged parent runtime (missing, foreign or soft-deleted location, each alone and mixed with a valid first line) created drafts where they should reject. The existing later posting check correctly rejected a formerly valid location deleted after draft creation; this behavior remains.

## Correction

Before writing any receipt or line, the draft service validates the actual destination IDs, queries matching current purchase-order property and non-deleted locations through the existing scoped model, and locks the distinct rows in stable ID order inside the same transaction. Any missing or out-of-scope location fails closed with the existing InventoryLocation model-not-found failure. Valid repeated locations still support explicitly requested distinct receipt lines. No new route, schema, grant, policy, UI, quantity or posting rule.

This removes the HTTP-validation-to-draft-write race: when a soft deletion obtains the row lock first, the receiving draft waits, then rechecks the live row and rejects the deleted location. This does not prohibit later authorized deletion after a committed draft, and does not claim a new posting-time lock or change the existing posting authority.

## Evidence

- Baseline: six invalid-draft cases fail, one existing deletion-after-draft posting check passes.
- Candidate focused location tests: seven tests/22 assertions pass, including rejected mixed batches leaving receipt/line/movement counts and PO received quantity unchanged.
- Independent two-process PostgreSQL race on synthetic isolated data: actual pg_stat_activity reports a Lock wait for the draft's `inventory_locations ... for update` query while another transaction performs a scoped soft delete; deleter commits, draft rejects, receipt/line/movement counts and PO received quantity unchanged. No synthetic state presented as production.
- Final exact PostgreSQL focused/regression set: 58 tests/964 assertions pass (29/849 from six prior classes, 29/115 from controlled quantity/location/posting; focused 7/22 subset not counted again). The first combined focused attempt hit PostgreSQL disk exhaustion during migration; the separately isolated repeat completed cleanly without changes to source or assertions.
- PHP lint passes for both changed PHP files. Frontend source and build inputs are unchanged from F31.
- Three actual authenticated Chromium handoff cohorts pass (order-reader denied, ledger read-only, receiver explicit draft). The browser-created valid `0.200` draft was independently verified in the isolated database: PO `0.300` ordered, `0.100` received unchanged, zero stock movements.
- Independent exact-tree review required before canonical fast-forward; no production operation, deployment or full-suite acceptance.
