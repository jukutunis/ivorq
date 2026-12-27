# D04-F12 — transactional PMS Room Block observed history

Owner approved F11/F12 (27 Dec 2026, 22:46 WITA); F11 exact accepted predecessor PR #121 ef0ff70b33fcd60b0669d11eec97c168ac2336c6 / tree c4a07dfe420b083300edce4c78b80e42aeba2bce. This implementation follows that contract. No production deployment or commercial authority.

- Add pms_room_block_changes with per-Property revisions, scoped block FK, minimized before/after JSON, actor and explicit UTC observation instant. PostgreSQL rejects nonpositive revision, invalid operation/before-null combination, update/delete/truncate. Down refuses any retained row; empty down/reapply tested. Existing unique block ID and current source fields preserved.
- Existing authorized RoomBlockService now captures actual persisted states for create, tracked amendment, release, explicit and overdue expiry in same transaction and Property-first gate. No notes or user profile; note-only/exact no-op changes no revision. Historical terminal edits retain the earlier observation. Bulk locks exact active cutoff set in ID order, bulk updates with same eligibility, checks count and after state, appends in order; preserves existing bulk event/audit semantics. Failed append rolls back entire command. Existing delete guard, events, routes, rights, seeders and legacy reservation/availability consumers unchanged.
- Observed timestamps are not certified physical effective intervals. Existing direct seeder/test/model/SQL paths are not captured by this bounded service change; user hard-delete FK nulling remains outside capture. No historical backfill, certificates, commercial availability or completeness claim. Actual evidence reconciliation, source authority, compatible date windows and separate commercial decisions remain required.

## Verification

Isolated PostgreSQL 17 / PHP 8.4, synthetic test data only:
- PmsRoomBlockObservedHistoryTest: 5 tests / 86 assertions pass. Actual create, note-only/no-op, tracked update, future release, terminal amendment; exact cutoff and exclusion, legacy first observation, manual expiry, independently scoped revision chains, denied foreign/delete/inactive membership, outer rollback, observation failure and second bulk append failure, retained immutable DB rows, migration rollback and reapply.
- PmsRoomBlockDeletionAuthorityTest: 4 tests / 64 assertions pass, existing audit/activity and reservation confirmation behavior unchanged.
- PmsRoomBlockDeletionConcurrencyTest: 1 test / 204 assertions pass; six genuine PostgreSQL lock-wait cases for retained delete versus amend/release/confirm, both orders. Existing regression, not a general certification of all writers.
- Initial new test had one assertion comparing offset-formatted timestamps literally (database session rendered same UTC instant as +08); fixed assertion to compare UTC instant without changing runtime. Final new suite passes. PHP lint passed; predecessor byte verification recorded separately.

Totals: 10 tests / 354 assertions, all final selected tests pass. No actual operational data touched, no grants, deployment or availability cutover.
