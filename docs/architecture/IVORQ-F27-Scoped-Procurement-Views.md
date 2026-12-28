# IVORQ F27 — permission-aware Procurement views

Status: implementation and focused validation complete, awaiting independent exact review.  
Execution contract: IVORQ Package Execution Contract v1.22.  
Predecessor: `cb427e89fe056f49f9ca05dd2f244dc60e5d67b9` / tree `79aa54325d06a8eb42e4926d7999e21fb40964ac`.

## Operational defect and bounded correction

The existing Procurement workspace controller already projects vendor, requisition and purchase-order view/create abilities, and returns empty collections for a denied read. The prior UI always opened Vendors, showed all five tabs and three zero metrics, and presented a denied register as an empty operational register. The approvals search box also did not filter the queue. The Receiving metric counted status values instead of the actual controlled receipt handoff links projected by the controller.

- Use the existing view abilities for navigation, displayed rows and metrics; choose the first readable register. Preserve authorized create-only vendor and requisition functions even when the actor lacks register view: keep the corresponding tab and create action with explicit unavailable-register text, not a false empty state.
- Approvals remain a read-only view for actors with the relevant view permission, while the existing approve/reject guards are untouched. Hide unauthorized queue sections and apply Search to the already-scoped visible pending records. Distinguish a filtered no-match result from an empty visible queue.
- Count actual existing `receiving_url` projections (including controlled partially received orders and excluding legacy-source orders) and label the metrics **visible**, not an enterprise-wide total or independent eligibility determination. The existing handoff URL and backend authority remain unchanged.
- Label the tab buttons/search and keep mobile touch targets and input within the workspace. No new action, endpoint, permission, storage, query, financial policy, commercial authority or data grant. Backend and mutation paths unchanged. No ADR required for this existing-contract UI correction.

## Focused validation

TypeScript and Vite production build exit 0. Five exact PostgreSQL regressions passed: WorkspaceShellContextTest 5/76, ProcurementBrowserSessionTest 3/200, SecP01SessionGovernanceTest 4/15, NotificationScopedSessionTest 3/61, FrontDeskArrivalWorkspaceTest 6/49. Total **21 tests / 401 assertions**, all exit 0. Active baseline registry unchanged; not a full aggregate claim.

Four independent actual Cloud Name/browser sessions on disposable PostgreSQL using genuine Laravel authentication, synthetic company/property/user and existing permission combinations. Each property contains synthetic vendor, pending requisition and pending/controlled-partial/legacy-approved PO records; no creation or approval transaction was submitted by the browser. At desktop 1440 and mobile 390:

- Vendor-view only: one real readable register and correct visible vendor metric; inaccessible tabs/metrics and create action absent; search returns actual no-match state.
- Requisition-view + vendor-create: requisition default, only requisition approval rows; actual new-vendor drawer accessible without exposing the vendor register; no search on denied register.
- Order-view + requisition-create: order default, only PO approval rows, actual projected controlled partial receipt link shown and legacy approved link excluded; exactly one visible receiving handoff; existing new-requisition drawer remains accessible without register read.
- All three read views without mutation permission: five tabs, metrics 1/2/1, both actual pending records, search filters correct queue, no Approve action, controlled handoff only, foreign synthetic record absent.

All four final browser cases passed, no page errors, mutation requests or document overflow at mobile. Actual link projection was verified; no Goods Receipt action or receiving authorization was asserted. Initial browser fixture had a test-local namespace literal issue, corrected before fixture creation; first real pass then stopped at an overly exact PR list locator (list includes revision text). Corrected only test locator to select its actual row button; final all four passed without source changes or weakening the row assertion. Evidence includes the failed locator log.

Conditional exact independent review required before non-force fast-forward. No production deployment, policy change or activation of proposed ADR.
