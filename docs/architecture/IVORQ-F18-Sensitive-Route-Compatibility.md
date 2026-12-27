# F18 — Sensitive action route compatibility

Status: implementation validated locally, awaiting independent review. Parent: `570256b404b8780cfa33d1a53c82563278cb8852` (tree `5002c23e3414530b1fb7a8d9253e77b77cf7a92c`).

## Scope

Remove the unresolved ambient JavaScript `route()` dependency from three existing React/Inertia workspaces only. Use the exact existing Laravel URI, method, query and form data; no new endpoint, route, authorization rule, business rule, role, session behavior, or database mutation.

| Workspace | Existing URL/method |
| --- | --- |
| Sensitive Action Confirmation | POST/DELETE `/system/sensitive-action-confirmation` (intent unchanged) |
| FX Break-Glass | POST/DELETE `/finance/fx-break-glass`; GET `/system/sensitive-action-confirmation?intent=fx-break-glass`; GET `/finance/fx-adjustments` |
| FX Operational Role Assignment | POST `/finance/fx-access-management`; GET `/finance/fx-adjustments` |

Route inventory verifies these exact methods and names and active-property context middleware. Backend authority remains unchanged. No real confirmation, break-glass activation, role assignment/revocation or financial action was performed.

## Validation

- Reconstructed and verified all 3,622 predecessor Git blobs and exact tree before changes.
- TypeScript `tsc --noEmit`, production Vite build and isolated actual-component Vite harness build exited 0.
- Playwright: 12 checks, 6 intercepted synthetic same-origin Inertia requests; verified exact methods and URI, intent, blank password/reason gating, broad-admin visibility, no-user gating, assign/revoke payloads and return/confirmation links. Synthetic password was checked in memory and redacted in evidence. No browser errors.
- Fresh isolated PostgreSQL candidate and exact predecessor, same test command and environment, four applicable classes individually: 75 tests, 5 passed, 52 failures, 18 errors, 205 assertions **on both**, exact normalized per-test failure/error messages and lines identical. This is baseline parity only, not an all-pass claim. The errors include inherited stale authentication fixture/session assertions and response assertion failures. `SensitiveActionConfirmationTest` is in the candidate (not active) inventory/AVCO/sensitive registry; none of the four belongs to an active acceptance baseline. No baseline registry or waiver was changed.
- Existing active baseline coverage is not promoted or waived by this package. Independent reviewer must judge exact source and applicable validation, preserve any limitations and reject on new regression.

Production and real data untouched. No security, permission or financial decision authorized by this work. Promotion requires exact independent review and non-force fast-forward under the package contract.
