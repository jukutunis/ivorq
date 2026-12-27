# PMS-P01-C2 — post-Property-gate authority correction

**Candidate, not commercial-capacity acceptance.** Exact canonical predecessor `6f4392353a507c2460cd2bb70fda30dfbd669518` / tree `ef211d0bb654b3acf9cb57b11767ff93984c3a6e`, D04-F1 PR #110. Owner resumed IVORQ on 27 December 2026 at 09:37 WITA following the explicit pause and standing request to continue validated packages. Contract v1.22, existing owner boundaries, and accepted D04-C1/F1 records remain unchanged.

## Scope and correction

D04-C1 showed that an actual PMS room-block amendment could persist after the Property lock was acquired but a membership became inactive. The current correction applies one common gate revalidation to declared PMS reservation create/amend/delete/confirm/cancel/no-show, room-block create/amend/release/expire/overdue-expire/retained deletion-denial, and related guest create/amend/delete and reservation guest linking/unlinking. The Property lock is acquired inside the transaction before child resolution. The common revalidation checks a fresh active user and exact actor ID and authentication epoch, active Company/Property/membership, and the same current scoped permission and Property. Routed requests, real bearer tokens and requests with auth-epoch evidence additionally use the existing authenticated-security session/credential validator; explicit non-routed service fixtures remain subject to live actor and Property authority. No default Property is inferred.

Repository call-site search shows declared production references to RoomBlockRepository (RoomBlockService) and ReservationRepository (DashboardController read projection); GuestRepository has no production caller. Direct create/update/expiry (and reservation/guest delete) are denied unconditionally at these legacy repository boundaries; the authoritative service performs the actual guarded writes. Room-block delete remains the previous 409 retained-history rule. No model/raw/bulk source-domain ownership is reassigned and no new permission, role, seeder, migration, route, frontend or business policy is created. Model/raw SQL bypass outside declared entry points (including owner-specific Front Desk lifecycle and seeders) is not claimed closed.

The legacy PMS aggregate remains exactly the existing behavior: it does not consume dated HK/Engineering/Foundation capacity certificates. No B2, rates, deposit/refund/settlement, overbooking, Business Date, First Trust, commercial activation, production data or deployment is authorized.

## Proof boundaries

- Existing PMS-P01 authority, C1 deletion and actual six lock interleavings are regression gates. Existing integrated owner gate proof remains diagnostic, not dated capacity acceptance. The former permissive membership characterization is strengthened to require denial.
- New isolated revocation probes pause a real PMS owner command immediately after the actual Property FOR UPDATE. A separate PG connection commits either a fixture membership deactivation or the ordinary-user Foundation AuthService.logoutAllDevices path (SessionRevocationService) and epoch increment before the PMS post-gate check resumes. Each tested action must deny with 403 and preserve pre-command owner rows and PMS audit evidence. Real security events are checked; membership fixture change is explicitly not a full real membership-writer protocol.
- Direct repository mutation tests deny all nine declared ungoverned paths and preserve database snapshots; an old authenticated actor object cannot silently refresh into permission after logout-all.
- The rest of the security writer lock graph is not claimed serialized. In particular a security or permission writer committing after the last post-gate validation is not covered by this narrow proof; complete user/membership/session lock-order and full cross-owner D04 dated capacity integration remain prerequisites. No unsafe reordering of Foundation security writers is introduced.

## Validation evidence

Final guarded isolated PostgreSQL validation: **25 tests / 1,127 assertions passed** across six targeted suites.

| Suite | Tests / assertions |
|---|---:|
| PmsP01AuthorityTest | 14 / 137 |
| PmsRoomBlockDeletionAuthorityTest | 4 / 64 |
| PmsRoomBlockDeletionConcurrencyTest | 1 / 204 |
| PmsP01C2RepositoryAuthorityTest | 2 / 23 |
| DatedCapacityIntegratedConcurrencyTest | 1 / 638 |
| PmsP01ReservationConcurrencyTest | 3 / 61 |

Integrated evidence: 16 real ordered shared-gate pairs observed waiting on the expected PostgreSQL backend; 16 post-gate revocation probes all denied 403 (3 synthetic membership changes including the prior PMS amend gap; 13 real ordinary-user logout-all epoch increments across PMS command paths). 14 of the probes exercise PMS writes. No owner row or PMS audit mutation survived the denial. The C1 retained room-block history six actual contention cases passed. All ten changed/new PHP files passed syntax lint. Earlier test-harness-only issues were corrected and the affected suite rerun: independent Engineering sensitive confirmation may legitimately commit before its Property gate, so the PMS audit snapshot is scoped to revocation assertions; ordinary logout-all has no owner activation Property binding, so the real AuthService is used rather than a fabricated context that would add a foreign-key lock to the held Property. No full repository or browser suite was run; no frontend changed.

**Status:** source candidate subject to exact independent review and authorized canonical merge. Full D04/B2, actual Property capacity policy values and complete security-writer lock graph are still unresolved. Next bounded package: Foundation capacity-period implementation foundation following D04-F1, without customer settings or commercial activation.
