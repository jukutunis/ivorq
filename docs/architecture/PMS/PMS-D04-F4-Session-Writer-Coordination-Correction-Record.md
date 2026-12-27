# D04-F4 — bounded PMS identity/session writer coordination correction

Owner approved F3 then F4 on 27 Dec 2026 14:45 WITA, only scoped correction after independently accepted diagnostic. Exact F3 canonical predecessor PR #113 `555b3e89d8bcb45608e2cbbbfa3782377129f42b` / `8ba10a87823ec82d5a5bca4fbdc6d925febb0361`. Historical F3 source and evidence remain in its commit/document; the same regression test now asserts the corrected outcome.

## Runtime contract

Only `PmsPropertyAuthority::lockForMutation` changes in existing runtime; all seventeen existing command paths retain the same gate before child mutations. In a caller-owned transaction, PostgreSQL Property NO KEY UPDATE excludes other actual Property UPDATE/NO KEY UPDATE writer locks while permitting security ledger FK KEY SHARE. The same active, not deleted actor's user row is next locked NO KEY UPDATE; this conflicts with the actual epoch writer's user FOR UPDATE. Fresh authority is checked including current actor, epoch, Property, active membership and command permission. For routed/real web or API credential evidence, exact user, Property, epoch, channel plus token ID or web-session digest is locked NO KEY UPDATE, excluding revokeOne's session FOR UPDATE or DELETE. After that wait, fresh actor and command authority are checked again and existing AuthenticatedSecurityService validates the actual credential. Both locks are held through the PMS domain transaction. No broad token lock, no reordering security audit outside its transaction, no weakening/changes to grants or security-service semantics. Non-PG query-builder lock fallback is not concurrency certified.

This deliberately preserves the common Property gate, not an identical lock strength to other owners. Property/user NO KEY UPDATE is compatible with existing security event foreign key KEY SHARE. This prevents the reverse-order cycle that would occur if the original Property FOR UPDATE waited on a session row while revokeOne's security audit waited on Property. An actor epoch or credential revoked first denies the PMS mutation; a PMS mutation holding authorization locks first can commit, then security revocation completes. No claim that a request can be cancelled after it wins the transaction gate.

## Actual security writer proofs

The isolated service test now exercises eight fresh fixture interleavings using distinct PostgreSQL backends, valid separate web/API ordinary credentials, real PMS room-block amendment, real AuthService::logoutAllDevices and SessionGovernanceService::revokeOne, and both orders per combination. The first transaction is held only after actual lock acquisition (PMS after its child lock or revoker after its actual users/user_sessions row lock). The waiting backend's actual query and expected blocker are observed using pg_blocking_pids; no fixture deletion is used as a substitute for actual revocation.

- Four PMS-first: real revoker waits on users (logout-all) or exact session row (revokeOne), not late audit INSERT. Protected PMS write commits first, then actual revocation completes.
- Four revoker-first: real PMS waits on user or exact session row under NO KEY UPDATE; revocation commits and PMS returns 403; domain row and PMS success audit snapshot unchanged. No worker deadlock, timeout or permission override.
- Both web/API: actual credential evidence removal verified; logout-all increments epoch and deletes both sessions; single revocation keeps same epoch, other valid credential and removes only requested session (including API token); exactly one actual security audit. Before release, no committed owner row or credential change.
- Final pairwise test: **1 test / 268 assertions**, eight observed actual row-lock contention cases and four post-revocation denials.

## Limits

This is only the bounded pairwise contract for the two proven actual security services against PMS lockForMutation. It does not certify all security writer paths or cross-owner reads/commands, global role and permission mutation, token-only revoke, concurrent credential issuance, expiry, company/Property lifecycle, or direct database bypass. Membership operations that take the same actor row may coordinate but require actual isolated proof. Shared owner Property lock cooperation is retained through existing targeted regressions; no full system/browser suite, no actual capacity-policy values, grant, seeder, migration, route, UI, production change, or commercial/B2 acceptance. Existing F2 schema remains dormant. Future packages need explicit scope and independent review.

## Regression evidence

### Existing F2 migration compatibility correction discovered in regression

The first sequential regression run passed the integrated and room-block race suites and PMS authority suite. It then exposed a real pre-existing F2 installation compatibility issue: Laravel `migrate:fresh` drops tables/triggers but retains the standalone PostgreSQL trigger function, so subsequent fresh migration failed with SQLSTATE 42723 duplicate function before any business test (4 setup errors, 0 assertions). The following suite was interrupted rather than reporting an inaccurate result. The uniquely named F2 function now uses CREATE OR REPLACE FUNCTION, preserving the exact original body and triggers; no table shape, authority, evidence or actual policy changes. The isolated F2 schema proof now explicitly drops all four empty tables leaving the function, reapplies migration, verifies the new tables are empty and exercises all prior immutability constraints/rollback. The affected regression targets are rerun sequentially on a fresh disposable PostgreSQL instance, demonstrating recovery of repeated migrations. Initial passing source tests are unchanged apart from function replacement idempotency, which has the same trigger semantics on a clean installation. The original setup failure is disclosed, not erased.

### Final targeted validation

Guarded disposable PostgreSQL suites: **27 tests / 1,525 assertions passed** across the eight selected targets (initial four passing suites, final four revalidated after fresh-compatibility correction).

| Suite | Tests | Assertions |
|---|---:|---:|
| PmsSessionWriterCoordinationTest | 1 | 268 |
| DatedCapacityIntegratedConcurrencyTest | 1 | 675 |
| PmsRoomBlockDeletionConcurrencyTest | 1 | 204 |
| PmsP01AuthorityTest | 14 | 137 |
| CapacityPeriodEvidenceFoundationTest | 1 | 93 |
| PmsRoomBlockDeletionAuthorityTest | 4 | 64 |
| PmsP01C2RepositoryAuthorityTest | 2 | 23 |
| PmsP01ReservationConcurrencyTest | 3 | 61 |

C2 integrated retains all 16 real shared Property gate contention pairs, all 18 post-gate denial probes (403), including the two same-epoch fixture credential cases; F4 additionally proves actual revokeOne with both orders. C1 retains all six history-denial races (409). F2 schema proof 93 includes retained-function wipe/reapply (9 added assertions), original finite date/precision and immutable guards preserved. Subsequent three PMS targets passed in separate PHPUnit invocations on the same disposable DB; no duplicate function. Original predecessor 3,590 tracked blobs checked, exactly seven intended modified paths and this new record. All seven PHP paths linted and whitespace clean.

Status: exact independent review and conditional Owner-approved nonforce canonical FF pending. No production or complete security graph/dated commercial authority activation.

## R1 — User Lifecycle lock order correction (Owner approved 27 Dec 2026 16:51 WITA)

The initial pairwise review was reopened because actual UserLifecycleService removeMembership and inactive-user activate took target User FOR UPDATE before an unqualified joined property_user/properties FOR UPDATE. F4 PMS takes Property then actor User, so this introduced an opposite-order cycle. The initial 27/1,525 evidence is retained, but the original exact head is not eligible for merge.

R1 only changes these two lifecycle methods and the shared private lock-scope helpers. A read-only preflight identifies active membership Property IDs in the current Company plus current Property; the single ordered SQL row-lock acquisition is before target User FOR UPDATE. PostgreSQL Property NO KEY UPDATE retains exclusion of concurrent Property mutations/deletes and PMS owner gate writers while allowing security event FK KEY SHARE. After locking, existing current Property/Company and target scoped lookup and ordinary authority checks run. The membership query explicitly locks only property_user rows on PG (FOR UPDATE OF property_user), retaining original active/valid/default/replacement selection predicates and no change to grant, revocation, audit or activation semantics. An expanded or changed unheld Company/Property scope is rejected with HTTP 409 and rollback rather than acquiring another Property after User. Existing no-op activation still returns unchanged. Non-PG fallback is not concurrency certified.

The initial corrected extended real writer test passed 1/494 (14 ordered races, including four actual removeMembership races with separate administrator and target PMS web/API credentials, and two actual inactive-user activation vs unrelated PMS command races). Both membership-first cases deny the stale PMS command with HTTP 403 and unchanged domain/audit; both PMS-first cases commit before revocation. Activation both orders succeeds without revoking the unrelated PMS credential. Actual PostgreSQL blockers are the intended Property lock, not late security event insertion. Additional fixture evidence checks scope growth, direct grant preservation/removal and existing Foundation lifecycle regressions before exact independent review.

Known privileged prerequisite: OwnerAuthenticationService::complete/hasBinding and OwnerActivationService::assertMembership still contain User-first and joined Property locks. Installation-owner is created with an empty permission set (OwnerActivationService::activate, syncPermissions([])); no actual owner/First Trust activation or PMS permission grant is introduced here. If privileged owner access to PMS is enabled in future, those paths must be separately corrected and proven before activation, rather than assuming the ordinary-credential F4 result covers them. Direct/uncoordinated SQL and other role/permission, token-only and Property/Company lifecycle writers remain outside the bounded evidence.

Initial expanded-proof run reached the scope-growth probe with 513 assertions, including actual lifecycle races and observed 409/ordered locks; the fresh Eloquent fixture target's DB-default epoch was not loaded on its original creation instance (null vs persisted 0), causing one test-only assertion failure. The fixture now snapshots the actual persisted epoch via fresh() before injection. Preserve the original failure log and rerun the whole expanded proof; no production/runtime correction was made for that fixture error.

Final expanded R1 proof **1 test / 516 assertions passed**, with 14 observed real contention pairs (8 original security-writer, 4 membership-removal web/API, 2 inactive-user activation), 6 revocation-first 403 denials, and one 409 scope-growth fixture (separate committed synthetic new membership, order by Property ID before target User, no subsequent Property lock or mutation). New membership proof asserts actual prior direct grants on both Properties and existing role, removal only in the revoked Property, replacement grant remains, default replacement, epoch, credential and security audit. Foundation lifecycle **9/54** and concurrency **2/22** regressions passed. Across F4 and R1, retaining the 26 tests from seven unchanged F4 suites (1,257 assertions), replacing the earlier F4 race suite with the expanded 1/516 and adding 11 Foundation tests/76 assertions, cumulative targeted evidence is **38 tests / 1,849 assertions**. This is selected cumulative evidence, not a new full repository run. Exact final independent review and conditional nonforce fast-forward still required.
