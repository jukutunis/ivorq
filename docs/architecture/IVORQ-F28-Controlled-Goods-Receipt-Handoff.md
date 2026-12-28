# IVORQ F28 — controlled Goods Receipt handoff

Status: implementation and focused validation complete, awaiting independent exact review.  
Execution contract: IVORQ Package Execution Contract v1.22.  
Predecessor: `0f6d2a5550cf8826a6b0cb05607389b9ee5a2c30` / tree `7dbb479c1217f5095cb9cd6f17f089e3806fb0bb`.

## Bounded operational defect

Procurement previously generated a Goods Receipt URL solely from controlled receipt-source authority plus approved/issued/partially-received status. Order readers without the destination's existing receive or ledger view permission encountered a 403. The destination ignored the PO query, and ledger-only readers were offered the receive form although the existing create endpoint requires receiving permission.

- Preserve the original controlled-source/status predicate, independent of ability to enter the destination. Display the actual projected controlled source and a truthful visible count; only emit a navigable receipt link with the same existing direct receiving or ledger-view permission the destination requires. `checkPermissionTo` is the non-throwing equivalent of `hasPermissionTo` for missing permission definitions and does not add a grant or Gate super-admin bypass.
- Goods Receipt index authorizes the same two existing permissions and selects a requested PO only by strict equality in the already loaded, Property-scoped controlled list. It does not make a second query for the requested ID, dereference a foreign property, reveal the invalid ID or create a receipt. Invalid, foreign, legacy and pending orders receive the same generic unavailable selection state.
- Show actual PO number and highlighted handoff on the destination; ledger-only read access never presents receive or sensitive-confirmation controls. Existing receiver action remains explicit and form submission unchanged. No automatic receipt, confirmation, posting, financial or inventory mutation; no new route, permission, migration, dependency or policy.

## Focused validation

- TypeScript and Vite exit 0.
- New actual Laravel-session PostgreSQL test `ProcurementGoodsReceiptHandoffTest`: 3 tests/326 assertions; order-only 403/no link and controlled-source retained, ledger-only correct link and read-only projection/direct POST denied, receive role actual scoped focus, same-company foreign property/legacy/pending/unknown/array selection generic, no goods receipt records written. Genuine login cookies and existing server permission checks used.
- Five exact regressions: WorkspaceShellContextTest 5/76, ProcurementBrowserSessionTest 3/200, SecP01SessionGovernanceTest 4/15, NotificationScopedSessionTest 3/61, FrontDeskArrivalWorkspaceTest 6/49. Combined six classes **24/727**, all exit 0.
- Existing candidate registry `ControlledGoodsReceiptPostingTest::test_goods_receipt_workspace_only_projects_controlled_authority_purchase_orders` initially reproduced the same legacy session fixture error on the exact predecessor and current source (1 error, 2 assertions, `Call to a member function all() on array`). Only this relevant test's fixture was corrected to use verified receiver and actual login cookie. The subsequent view assertion revealed the known Inertia v3 case mismatch; corrected test-local `inertia.pages.paths` to the repository's actual Vite `js/Pages`, preserving the component existence check. Exact final method **1/15**, exit 0; original controlled-list assertions retained. Total focused final **25 tests / 742 assertions**, all pass. No full candidate or full active registry aggregate claimed; registry unchanged.
- Three genuine browser cohorts, distinct synthetic Cloud Names/properties, actual controlled partial, legacy and pending PO records with real synthetic line. Desktop 1440/mobile 390: order-only controlled-source card without inaccessible link plus actual destination 403; ledger reader actual navigational link to highlighted PO with read-only controls; receiver matching PO and explicit action opens existing populated form, then cancel. Invalid/legacy/pending/foreign/array requests do not select; no page errors, procurement/receipt mutations or overflow at checked mobile width. No claim of live receipt authorization beyond the existing permission gate or successful business transaction.

No ADR, authority expansion, production deployment or activation of proposed policy. Independent exact review required before conditional non-force fast-forward.
