# F17 R1 — Restore the registered inventory reversal validation baseline

Status: implementation complete, independent review pending. This record supplements F17 and does not change the baseline registry or accepted debt.

- Canonical predecessor: `764467f62674867107e5805be764c4433cc14892`.
- Original F17 candidate: `fd3ebe1cc3553cca33063c8a0764ed855373d2ce`.
- Independent review accepted the F17 source and targeted frontend checks but reopened the canonical gate: the applicable active `inventory-reversal-inherited-debt-v1` baseline was no longer reproduced. The F16/F17 original run each produced 8 tests, 7 assertions, 7 errors rather than the registered 8/72/2.
- Diagnosis: the old test selected the first seeded user and used `actingAs`, which does not establish the real authenticated session evidence or active property membership required by current web middleware. On Linux, Inertia's default page path also differed in case from the real Vite page directory.
- Correction: change only `tests/Postgres/Operations/Inventory/InventoryReversalWorkspaceTest.php`: create an isolated non-system-admin fixture member, use the actual web login, retain per-test permission requirements, reset fixture scope on teardown, and use the actual case-sensitive Pages directory while preserving component existence assertions. No application runtime, authorization, inventory transaction trigger, policy, or baseline registry changes. No original test methods or assertions removed.
- Intermediate isolated PostgreSQL run: 8 tests, 39 assertions, 2 inherited errors, 4 component-existence failures; resolved by the test-only case-sensitive page path configuration.
- Final isolated PostgreSQL run: 8 tests, 72 assertions, 6 passed, 0 failures, exactly 2 errors. Both errors retain the documented immutable inventory transaction trigger signature and original tests: `test_existing_linked_reversal_does_not_expose_execution` and `test_executed_reversal_renders_state_3_evidence_correctly`. This exactly restores the active registered baseline; it is not a claim that the suite is green nor a waiver of immutable-trigger debt.
- Original F17 frontend evidence remains applicable to the unchanged three frontend files: TypeScript 10 errors to 0, production build pass, 18 synthetic browser checks with 12 intercepted requests. The other legacy suites remain separate validation debt, not a new accepted waiver.
- Merge only after independent review of the exact R1 commit/tree and the authorized non-force fast-forward gate. No production actions or policy activation.
