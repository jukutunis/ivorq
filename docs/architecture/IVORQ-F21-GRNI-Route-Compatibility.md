# F21 — GRNI operational workspace route compatibility

Parent: `cf2d6dbd9527e88fca323cba959da48b3610582c` (F20, tree `117a6bc9981c0d7e8f54264bf244f1d98eb2c543`).

Scope: one existing React workspace. Replace the undefined ambient `route()` with the six already registered routes. Refresh remains GET; approve, reject, materialize, authorize finalization, and post remain POST. Encode candidate/journal IDs as one path segment. Existing action payloads, rejection reason/reset, conditional controls, permission checks, backend confirmation gates, and business logic remain unchanged. No real financial action was executed.

Validation: exact 3,625 parent blobs and tree reconstructed and verified. TypeScript and Vite build passed. Actual Chromium + Inertia isolated harness: seven checks, five intercepted synthetic POSTs (method/path/ID/payload), GET refresh href, all five controls hidden when denied, zero page/console errors. No backend transaction ran from the harness.

Four individual PostgreSQL diagnostics, candidate versus exact F20 fresh isolated databases: each had 49 tests, 3 passed, 5 failures, 41 errors, 40 assertions. Full normalized per-test signatures matched exactly. Three classes occur only in the candidate inventory/AVCO baseline registry, not an active baseline. Existing vendor-property schema mismatch, session confirmation/error adapter problems and legacy GRNI fixture generation failures remain. This is not full backend acceptance and does not waive or repair those defects.

No database migration, authorization grant, confirmation bypass, financial posting, production or deploy. Independent review required before any canonical fast-forward.
