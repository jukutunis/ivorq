# D04-P02 — Engineering technical availability evidence foundation

Status: candidate, no deployment/production activation. Owner scope approved with D04-P01 in the 26 December 2026 06:03 WITA decision, sequential separate review and conditional exact fast-forward. Predecessor: accepted D04-P01 PR #107, `33dedd71f7f7f1118fa2ef5cb8075c9a72dc25a2`, tree `d914b26410488d7eab9b82caca50470bd1e2749a`.

## Implementation boundary and lock protocol

- Existing Engineering block/release only: explicit Property binding, matching authenticated actor where present, fresh active actor/epoch, active Company/Property/membership and exact team permission. Recheck after entering the durable Property gate. Existing internal service remains callable only with explicit actor and scope; this is not cross-owner authority.
- Lock order for both actual writers: Property row first, then active room, then relevant Engineering block row(s). New blocks reject retired rooms; the existing active-flag release rule still permits clearing an actual block on a soft-retired but still active retained room. Release resolves the room through scoped lookup under the gate before acquiring the room lock, then locks the exact Property/room/block identity. Existing bound sensitive confirmation and its invalidation, idempotency replay, source validation, audit, active uniqueness, and actual emergency block semantics remain; no future certificate or PMS state gates emergency blocking.
- Append actual transition revision once in the same database transaction as create/release; idempotent block replay and denied operations do not increment. Evidence holds prior and subsequent technical state and records actor/time. Existing source table is not rewritten. New tables are additive; retained evidence prevents destructive downgrade.
- Internal Engineering owner evidence service accepts explicit half-open UTC instant ranges. No default duration, clock/calendar conversion, past invented coverage, planned block or assumed clearance time. Owner certification requires matching live revision/digest, explicit block and view permissions; exact replay allowed, overlapping same source certifications denied. Scope includes stable Property, room identity/activity/retirement, current Housekeeping catalogue revision and actual Engineering blocks. A fresh certificate can be created against a changed catalogue digest without rewriting the old record. Legacy actual rows retain their source data; only valid current technical evidence can be certified, not retroactive owner history. The UTC-only source contract is explicit; malformed/conflicting dates or latest journal mismatch become unknown.
- Current technical read requires one matching certificate fully covering the requested range, same current source digest/revision, eligible same-Property room and valid source. Positive evidence means only no recorded technical block, not a commercial availability/room readiness promise. Open actual block remains blocking throughout its certified horizon until actual release invalidates the certificate; source bounds are half-open. No inferred dates, no booked room or reservation authority.
- No new controllers/routes/menu, seeders, production settings, Property operating parameters, live data, PMS capacity/commitment, folio/payment/accounting change, Business Date, Financial Period, First Trust, AWS or deployment. Existing Engineering and Front Desk current projections unmodified. No new role grants or cross-owner credentials.
- The shared Property lock covers the actual audited owner entry points, not arbitrary raw SQL, direct model/bulk writes, or every unrelated owner/security writer. Current comparison detects mismatching retained source, but this is not an assertion of a database-wide immutability trigger, security-session revocation serialization, historical reconstruction, or full cross-owner closure.

## Validation

Final candidate targeted PostgreSQL 17.12 / PHP 8.4.28 results (isolated fixture databases, no production): **18 tests / 352 assertions passed**.

| Scope | Tests / assertions |
|---|---:|
| Engineering evidence, lifecycle, stale/invalid source, epoch, authority, migration retention, retained-room release | 3 / 41 |
| Actual PostgreSQL owner gate concurrency proof | 1 / 154 |
| Existing isolated concurrent create/release, preserved revisions | 1 / 23 |
| Existing technical projection | 1 / 9 |
| Existing block/confirmed release lifecycle and authenticated HTTP | 4 / 33 |
| Existing exact Engineering/Front Desk permission HTTP boundary | 2 / 16 |
| Existing Front Desk read-only boundary including evidence row counts | 1 / 9 |
| Accepted Housekeeping owner catalogue evidence regression | 5 / 67 |

Seven actual independent PostgreSQL worker pairs observed `pg_blocking_pids` at the Property gate: certify/block and block/certify, certify/Housekeeping amendment and amendment/certify, certify/release and release/certify, duplicate certify. First-order certificate remains retained but current projection becomes UNKNOWN after mutation; reverse order rejects stale certification (409); same-source replay yields one certificate. Actual Housekeeping amendment permits recertification against the new catalogue digest without erasing the old certificate. Existing concurrent block/release proof retains revisions [1,2], one active outcome then one release; existing release confirmation and Front Desk read-only semantics remain. PHP lint passed for all changed PHP files.

Baseline pre-existing HTTP failures were reproduced on exact D04-P01 predecessor (four failing cases across three test classes: invalid session / redirect rendering). Scoped test fixture now performs actual web login, uses returned session cookie and verifies valid session evidence; no middleware bypass or security/runtime changes to unrelated domains. Existing isolated race fixture now has explicit active Property membership and releases its own created block rather than deleting it; retained history cannot be discarded. All final listed targeted tests pass; no claim of full repository suite pass. Test-only Linux case-sensitive autoload compatibility harness outside candidate source; no dependency changes. Role/Permission seeders and all frontend files unchanged.

## Gate remaining

Full D04/B2 still blocked, including D04-C1 integrated writer graph and authorization, actual Property-local stay-window/horizon/DST policies and per-Property values, proof of compatible historical migrations, cross-owner actor/purpose contracts, integrated PostgreSQL proof and independent acceptance. Existing current housekeeping/engineering projections cannot constitute commercial dated availability. B4b deposit-before-confirmation, overbooking and financial/production policies remain separate. Neither package claims completion of the Housekeeping, Engineering or PMS modules.
