# Scoped follow-up — 10 November 2026

Production runs **PHP 8.5 on Bluehost**, as corrected by the owner. PHP 8.5 meets the original audit lock's PHP >=8.4.1 minimum. The local PHP 8.3 incompatibility does not establish a production startup problem. The original advisory evidence is dated 9 November and has not been rerun as part of this scoped change. A pre-existing local `composer.lock` update and `compose.yaml` edit were preserved.

## Implemented locally

**Account management:** Developers (job level `0`) and Administrators (job level `1`) may list, create, edit and change employee account status. Other roles receive HTTP 403 on those API operations, including attempts to edit their own role. An employee may still view their own profile; other employees' profile access is restricted to account managers. Existing password-change/reset rules have not been modified.

The API enforces these permissions through Laravel gates and route authorization, independently of any role information stored in the browser. Job-definition writes are restricted to Developers, matching the existing developer-only Jobs UI. This closes the alternate path where a regular user could change the level of the job assigned to their account. Job-list reads remain available as before.

**Vue UI:** Employees navigation is shown only for Developers and Administrators, with numeric and string role values handled consistently. Direct navigation to the Employees page is guarded as well. Other users' profile dialog is read-only and has no edit switch or Save control. Developer-only Jobs routes are now guarded consistently with their existing menu visibility.

**Navigation:** the sidebar starts expanded. The hamburger button collapses and expands it, with an accessible label and expanded-state attribute. On desktop it reserves content space; on small screens it overlays content beneath the accessible app bar. Route and resize watchers do not override the user's toggle state. Navigation search retains the desktop drawer state and closes the mobile drawer after a selection.

Changed API files: `app/Providers/AppServiceProvider.php`, `routes/api.php`, and `tests/Feature/EmployeeAccountAuthorizationTest.php`. Changed frontend files: `src/components/Navigation.vue` and `src/router/index.js` in `/Users/sean/Documents/Projects/BOCS_v2`.

These changes have not been deployed. Deploy the API and Vue changes together, and refresh any production route/config caches through the normal deployment process.

## Verification

- The full API suite passed: **30 tests, 272 assertions**, using an isolated application copy, the current installed dependencies, local PHP 8.3.35, synthetic employees/roles, and SQLite in memory. No production database or production authentication keys were used. See [API results](api-tests.txt).
- Authorization checks cover Developers, Administrators, Executives, Traffic, Accounting, unknown/missing levels, a missing job relation, anonymous requests, own-profile reads, and unchanged self-service password validation. Denied operations leave account/job/log data unchanged.
- The Vue production build and lint passed in a temporary copy whose two changed source files were then applied unchanged to the real frontend. See [build output](vue-build.txt) and [lint output](vue-lint.txt). Existing build bundle-size warnings remain.
- Browser checks with a synthetic loopback API confirmed administrator Employees access, hidden Employees navigation for an Executive, direct Employees URL redirection for that Executive, a read-only Executive profile, default expansion, hamburger toggling, and desktop/mobile layout behavior. The preview used no live business data.

![Expanded administrator sidebar](sidebar-expanded.jpg)

![Collapsed administrator sidebar](sidebar-collapsed.jpg)

## Deferred: failed contract saves

This behavior is unchanged at the owner's request.

The current flow has two parts:

1. `src/store/modules/contract.js` catches an Axios rejection and returns `error.response`. Returning converts the failed operation into a fulfilled Vuex action.
2. `src/components/forms/Contract.vue` treats that fulfilled action as success, shows its message through the success path, and navigates to the contract list. An HTTP 422 validation failure can therefore take the user away from an unsaved form.

The proposed correction is to keep failed actions rejected, handle the failure at the form boundary, preserve entered data, display field errors, and navigate only after a confirmed successful response. Loading state should reset in `finally`. Other callers of these actions need checking so they use the same success/failure contract.

The basic failure-propagation correction does not require new business rules. A separate decision is how to recover when a save times out: the server may already have committed it. Blindly retrying can create duplicates. Reconciliation or server-backed idempotency is additional work and should not be silently included in a UI-only fix. The existing return/throw behavior, normalizer, contract forms, and save endpoints were deliberately left unchanged.

## Deferred: token expiration

This behavior is unchanged at the owner's request.

The login controller currently issues a Passport personal access token and then changes the database row's `expires_at`. It advertises a 12-hour session or 30-day remembered session through configuration. The issued token already contains its signed expiry; changing the row or clearing the frontend's stored token does not rewrite that signed deadline. Without issuance-time configuration, the Passport versions inspected use a one-year personal-access-token default. See [Passport token-lifetime guidance](https://laravel.com/docs/13.x/passport#token-lifetimes).

For example, the UI can clear a token after the advertised 12 hours while a previously copied token remains accepted by the API until its signed deadline, unless it is revoked or another server-side rule rejects it. This is a server authorization-lifetime issue, separate from the Vue storage timer.

A consistent implementation needs agreement on these behaviors before work resumes:

| Decision | Consequence |
| --- | --- |
| Retain the configured 12-hour/30-day distinction, or use one lifetime | Determines the signed expiry set when each token is issued |
| Fixed lifetime from login, or an inactivity/sliding policy | Sliding behavior requires additional server state and renewal rules |
| Treatment of already-issued tokens | Revocation signs affected users out; an explicit compatibility/enforcement path needs its own tests |
| Account deactivation and privilege changes | Revocation or active-account checks can stop access before the normal expiry |

The eventual fix should set expiry before issuance, return that same effective expiry to Vue, and test real token acceptance immediately before/after the deadline. Existing-token handling, both remember modes, logout and password-change revocation, and concurrent issuance need coverage. Per-request changes to shared static TTL settings require care if long-lived workers are introduced.

No token issuance, expiry, account-deactivation revocation, authentication controller, or frontend authentication-storage code was changed in this follow-up.

## Other findings

The fixed-credential migration, throttling, DDoS monitoring/WAF setup, query/export limits, frontend dependency upgrades, error-contract changes, and other audit findings remain deferred. Their explanations and investigation steps remain in the [original review](../2026-11-09/REVIEW.md). No hosting settings, production accounts, keys, database records, dependency versions, or deployment targets were changed by this follow-up.
