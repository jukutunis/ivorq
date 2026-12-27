# D04-F5 — remaining token and permission writer diagnostic

Owner approved F5 and subsequent bounded F6 27 Dec 2026 17:56 WITA. Exact accepted F4 R1 predecessor c4aa32987bdf96b7288dc365385a652ba829353a / tree 06a6b302fad5a0af3cf72f7e9e445b49d28643fa. Diagnostic only: no existing runtime code, role policy, live grants, schema or production changes. This record documents deficiencies, not authorization acceptance.

## Source and method

F4 locks Property, actor and exact session evidence, but no actual persisted personal_access_tokens row. AuthenticatedSecurityService::valid reads the cached Sanctum token object's epoch/expiry/Property and matching session evidence, not persisted token existence. TokenService::revoke deletes token without session removal; AuthService::logout explicitly deletes token then session in separate statements. RoleService::syncPermissionsForProperty and deleteForProperty authorize the ordinary administrator but do not coordinate the Property PMS gate. ProtectedRoleGovernanceGuard allows a Property-specific custom role with existing canonical PMS permission; no protected role/permission changes.

Guarded disposable PostgreSQL with independent worker connections and real previously validated credentials. PMS room-block amendment holds actual child row after lockForMutation returns. For PMS-first, real security writer then operates; inspect committed writer effects while protected row unchanged, or real blocker using pg_blocking_pids. For writer-first, both credentials previously validated, real service completes before invoking PMS with its cached identity. No manufactured SQL revocation, and writer-first is a committed-before-command test, not a claimed concurrent row-lock race. Real ordinary administrator for role writer, custom role actor has only the relevant edit permission, no actual production data. TokenService is service-level probe (not claimed routed endpoint); API logout actual AuthService path. 

## Actual results (1 test, 383 assertions; 12 ordered scenarios)

| Writer | Credential | PMS first | Writer first |
|---|---|---|---|
| TokenService::revoke | API | token delete committed, session survives, stale PMS write succeeds | cached token accepted despite persisted deletion |
| AuthService::logout | API | token deletion committed, session delete waits on actual user_sessions lock; PMS succeeds before logout completes | 403, no stale mutation |
| RoleService::syncPermissionsForProperty | Web/API | permission removal commits while PMS held, stale write succeeds | 403, no stale mutation |
| RoleService::deleteForProperty | Web/API | role deletion commits while PMS held, stale write succeeds | 403, no stale mutation |

Five writer commits precede stale PMS write, one token-only cached credential accepted after revocation, one incremental logout partial commit blocked on session delete, five writer-first denials 403. Assertions check actual role/permission or token/session state, unchanged PMS row/audit before release and after denial, user epoch and active membership retained, separate credential survives. No timeout or unclassified failure.

## F6 bounded correction direction

Coordinate actual API credential token row after existing exact session lock (consistent with session-first revokeOne); check persisted identity, token ID, Property, epoch, expiry. This should serialize real token-only DELETE and first API logout token DELETE with PMS without acquiring token before session in PMS. Coordinate actual custom role sync/delete with same Property gate inside transaction and post-gate administrator authority/guard revalidation; preserve existing permission semantics. Test actual both orders; maintain original F4 lifecycle and revocation evidence. Assess lock graph, especially session-first revocation and token-first logout; no global security writer, owner activation, user grant, payment, or commercial B2 certification. Privileged owner lock-order prerequisite remains.
