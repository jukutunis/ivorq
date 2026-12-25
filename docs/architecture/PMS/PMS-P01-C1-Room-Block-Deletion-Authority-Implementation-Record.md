# PMS-P01-C1 — Room Block deletion authority normalization

**Owner authorization:** 26 Dec 2026 05:50 WITA, selected “Setujui perbaikan dan lanjutkan” in response to the proposed scoped correction: active block can be manually released only through authorized Release; completed blocks retained as history; direct deletion denied; commit/push and exact merge only after tests and independent review; no deployment. Contract v1.22 unchanged.
**Accepted canonical predecessor:** `93ebce8bc74124782605116f9c346c52c5a4085f` / tree `9ea5189c74f56b712e90369b9723d700ae8790d6`. PR #105 D04-R1 audit merged exact. PR #104 and #103 also merged exact; no scope expansion into dated capacity or Finance.
**Status:** `PMS_P01_C1_IMPLEMENTATION_COMPLETE_AWAITING_INDEPENDENT_REVIEW`.

## 1. Corrected source-proven bypass

Independent D04-R1 audit identified the `RoomBlockController.destroy` direct model soft-delete bypass of Property gate, retained capacity evidence and lifecycle. This is a source correction, not an incident finding, no live test or production mutation. Before change, `RoomBlockPolicy.delete` and the controller's scoped find supplied view/delete checks, then the controller invoked model delete without RoomBlockService transaction. Deleting an active block could remove its availability exclusion. No new role, permission or seed changes.

- Controller delegates DELETE to `RoomBlockService::delete` and never returns a success redirect for direct removal. Both existing `pms.room-block.view` and `pms.room-block.delete` permissions remain required; service uses existing explicit active actor/Company/Property/membership/team authority. Property row gate acquired first, current authority revalidated after waiting, scoped block row locked, then 409 denial (all statuses). Foreign/missing IDs remain scoped not-found; unauthorized/inactive/revoked scope fails closed at authority. The denied transaction does not write block, audit or activity success.
- Latent `RoomBlockRepository::delete` explicitly denies without querying or changing a row; `RoomBlock` instance `delete`, `deleteQuietly`, `forceDelete`, `forceDeleteQuietly` deny through override, including terminal history. No identified current app direct Eloquent query mass-delete or raw SQL DML is claimed protected by this guard: database/builder bypass and future bulk/import/owner writer coverage remain D04 prerequisites. No hard/soft-delete or archive activation, data repair or rewrite.
- Existing create/amend/authorized release and expiry behavior stays intact (manual release is the supported removal of an active exclusion; existing expire/expireOverdue semantics are unchanged). Completed rows retained; no new history rewrite or terminal-edit policy introduced. Existing Property serialization and R2 merged-window, anti-overlap, retained reservation evidence and rate-plan safeguards preserved. No new D04 dated commitment, commercial rate, guarantee/deposit, financial or other authority.
- Room Block Edit page no longer presents Delete action; message directs authorized user to detail Release, states blocks are retained. Detail Release route unchanged and continues to be server-authorized. Do not claim every UI/action or PMS domain complete.

## 2. Validation of exact candidate, isolated local PostgreSQL

Scope only these files and this record: `Modules/Operations/PMS/Models/RoomBlock.php`, `Modules/Operations/PMS/Services/RoomBlockService.php`, `Modules/Operations/PMS/Repositories/RoomBlockRepository.php`, `Modules/Operations/PMS/Http/Controllers/RoomBlockController.php`, `resources/js/Pages/Operations/PMS/RoomBlocks/Edit.tsx`, `tests/Postgres/Operations/PMS/PmsRoomBlockDeletionAuthorityTest.php`, `tests/Postgres/Operations/PMS/PmsRoomBlockDeletionConcurrencyTest.php`, `tests/Postgres/Operations/PMS/Support/PmsRoomBlockDeletionWorker.php`. No application configuration, dependencies, migrations, RoleSeeder/PermissionSeeder, Contract, accepted ADR or unrelated source changed. The isolated checkout was exported from canonical, dependencies copied from locked source, Linux-only case-insensitive module autoload harness external to tracked code, no production database. Test DB explicitly local PostgreSQL 17.12, temporary synthetic data with controlled guard.

| Validation | Result |
|---|---|
| New PostgreSQL deletion authority / HTTP / history tests | 4 passed, 64 assertions. Service, repository and instance/quiet/force delete all deny; active availability preserved, authorized release allows confirm, expired/released records preserved; nonexistent/foreign scope, missing explicit Property, revoked membership/permission, unauthorized HTTP checked. |
| New isolated PostgreSQL independent-session concurrency test | 1 passed, 204 assertions. Six real race interleavings; observe `pg_blocking_pids` and transactionid lock; delete blocks or holds the actual Property gate via real after-query barrier, not a fake mutex. |
| Existing exact PmsP01AuthorityTest regression | 14 passed, 137 assertions, including R2 merged-state block/rate reference and retained evidence authority; same candidate runtime source, historical suite not rerun wholesale. |
| Aggregate targeted PHP tests | **19 passed, 405 assertions**, 0 failures in final runs for selected classes. |
| PHP lint / new tests Pint / exact source references | PASS; inherited whole-file Pint categories of RoomBlock model and RoomBlockService match canonical baseline, no unrelated formatting cleanup. |
| Frontend Vite build with lockfile | PASS. `tsc --noEmit` has 57 diagnostics in unchanged baseline and exact identical output in candidate; no new TypeScript diagnostics (full typecheck is not claimed passing). |

Test correction disclosure: initial HTTP fixture used JSON without credentials and returned 401 on intended authenticated operation, corrected fixture to use authenticated session cookie; genuine unauthenticated HTTP is explicitly tested. First race test expected release to increment technical audit log, but canonical RoomBlockReleased writes the distinct `activity_logs`; corrected assertions for both logs and reran full six races. No runtime change to make those failing test assertions pass. Final authority tests after formatting/added negative HTTP checks passed. Prior R2 concurrency proof on exact accepted source remains separately recorded under #102; the current changes preserve its update code and test PmsP01AuthorityTest including R2 row/window proof.

### Actual independent-session proof results

| Scenario | Worker A / B PG backend | Observed wait | DELETE result | Other operation and committed state |
|---|---|---|---|---|
| amend-delete-first | 54 / 55 | transactionid Lock, B blocked by A | 409 | Amend commits; active retained |
| amend-delete-second | 59 / 58 | transactionid Lock, B blocked by A | 409 | Amend commits; active retained |
| release-delete-first | 62 / 63 | transactionid Lock, B blocked by A | 409 | Release commits; released_at/by retained |
| release-delete-second | 67 / 66 | transactionid Lock, B blocked by A | 409 | Release commits; released_at/by retained |
| confirm-delete-first | 70 / 71 | transactionid Lock, B blocked by A | 409 | Confirm correctly rejected: no available room; tentative unchanged |
| confirm-delete-second | 75 / 74 | transactionid Lock, B blocked by A | 409 | Confirm correctly rejected: no available room; tentative unchanged |

All six retained `deleted_at=null`, block/property/room/starting instant intact, no invalid observer state and no unauthorized release. Amend winner's persisted end/actor exact, release winner's existing activity +1 only, technical block audit delta 0, reservation audit/activity unchanged. Delete-denied operations produce no success activity/effects. Tests run with actual PostgreSQL, distinct sessions, explicit barrier after Property `FOR UPDATE`, confirmed lock, bounded worker wait and transaction rollback. The concurrent proof intentionally targets this deletion bypass, not full D04 writer coverage, owner catalog/Engineering locks, or future room-night engine. Source test worker guards local test connection and unique synthetic proof database. No production test or incident reproduction.

## 3. Scope and checkpoint

D04-R1 identified this as a narrow containment candidate; C1 corrects the direct deletion path and preserves release/history. Full dated capacity B2 remains **BLOCKED_BY_OTHER_DOMAIN** (effective-dated room catalog, Engineering owner projection/version/write coverage, Property service window policy and cross-owner concurrency proof). Mandatory deposit-before-confirm B4b remains blocked; B3a/B5a rate/quote preview remains a separately approved candidate; no post-evidence lifecycle bypass. No new policy parameter, privilege, approval, Finance/Cost Control/physical Inventory/hotel operations activation, AWS/production, First Trust, Business Date/Financial Period, pilot or cutover. Ensure independently accepted exact reviewed commit and verify canonical true fast-forward only under explicit conditional Owner authorization; no deployment. This is only C1, not completion of entire PMS, housekeeping or all IVORQ menus.
