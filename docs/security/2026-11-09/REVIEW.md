# BOCS API and Vue security review — 9 November 2026

Scope: `/Users/sean/Documents/Projects/_bocs2026` and the real Vue application at `/Users/sean/Documents/Projects/BOCS_v2`. Hosting context corrected by the owner on 10 November 2026: Bluehost shared hosting, production PHP 8.5. The original audit had assumed production PHP 8.3. No findings in this report rely on the old frontend repository.

**Assessment at the original audit:** address privilege escalation, the fixed-credential migration, vulnerable dependencies, and absent request throttling before considering this API hardened. No evidence was supplied to determine whether an attack is happening now. Application changes can reduce overload and recover cleanly; they cannot guarantee availability during a distributed attack or a shared-host outage.

The original 9 November review added documentation and evidence only. A scoped 10 November follow-up implements account-management authorization and collapsible navigation locally; see [follow-up scope and deferred findings](../2026-11-10/FOLLOW-UP.md). All other findings below remain the original audit baseline. The PHP mismatch is a local-development issue, not a confirmed production incompatibility. Production settings and data have not been changed by this work.

## Checks and their limits

| Check | Result | Evidence |
| --- | --- | --- |
| Composer audit of committed lock | 10 advisories across 5 packages | [composer-audit.json](composer-audit.json) |
| Original local platform check against PHP 8.3.35 | Failed locally: original locked Symfony components require PHP >=8.4.1; corrected production PHP 8.5 satisfies this minimum | [platform-check.txt](platform-check.txt) |
| Composer manifest validation | Passed | [composer-validation.txt](composer-validation.txt) |
| PHP syntax checks | 81 files passed | [syntax-check.json](syntax-check.json) |
| Vue dependency audit, complete graph | 147 vulnerable dependency entries: 12 critical, 54 high, 68 moderate, 13 low | [vue-npm-audit.json](vue-npm-audit.json) |
| Vue dependency audit, omitting dev dependencies | 15 vulnerable dependency entries: 1 critical, 7 high, 4 moderate, 3 low | [vue-npm-audit-production.json](vue-npm-audit-production.json) |
| Existing API tests, isolated compatible dependencies | 16 passed, 86 assertions | [sandbox-existing-tests.txt](sandbox-existing-tests.txt) |
| Targeted API characterization | Six unsafe behaviors reproduced, 74 assertions | [sandbox-security-probes.txt](sandbox-security-probes.txt) |
| Vue source execution with mocked transport/UI | Six behaviors checked, including failed-save navigation and misleading 429 feedback | [vue-probe-results.json](vue-probe-results.json) |

The original audit lock could not be executed on local PHP 8.3; production PHP 8.5 was subsequently confirmed by the owner. Docker was unavailable. To run tests, a disposable copy used PHP 8.3.35, a Composer platform target of 8.3.0, patched compatible dependencies, **the original Laravel 13.31.0 and Passport 13.8.0 versions**, generated temporary keys, and SQLite in memory. This changed 68 dependency versions/additions in the sandbox; it does not verify the original lock or the production MySQL schema. See [sandbox dependency changes](sandbox-dependency-changes.json), [sandbox advisory scan](sandbox-composer-audit.json), and [review fingerprints](review-scope.json). The sandbox scan returned no known advisories at review time.

The six API characterization tests intentionally assert the observed insecure behavior. Their passing result confirms a finding; it is not a security acceptance result. Their source is saved as [SecurityCharacterizationTest.php.txt](SecurityCharacterizationTest.php.txt). Vue probes execute the original methods with mocked dependencies; they are not browser end-to-end tests. No production requests, load tests, credential guessing, or production migrations were performed. Server configuration, CDN rules, installed production packages, traffic logs, and resource quotas remain unverified.

## Findings, in remediation order

**1. Critical — authenticated users can escalate privileges.**

The route group requires `auth:api` but supplies no permission middleware. `EmployeeController::update` accepts a caller-selected employee ID and `job_id` without checking whether the caller may manage roles. `JobController::store` and `update` also allow role creation/modification without an administrator check. A regular level-2 fixture successfully changed its own job to level 0 and created an administrator job through the real API route stack in the sandbox.

Evidence: [employee update](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/EmployeeController.php:85), [job mutations](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/JobController.php:27), [API routes](/Users/sean/Documents/Projects/_bocs2026/routes/api.php:38).

Remediation: centralize policies for employee administration, job administration, password resets, finance changes, exports, and record ownership. Ordinary profile edits must exclude role, status, and other privileged fields. Check permissions on every endpoint, irrespective of hidden frontend controls. The existing level-0/1 checks in `setStatus` and `changePassword` provide context, but the full role matrix needs owner confirmation. Acceptance tests must cover every role, self versus other account, and allowed versus forbidden record.

**2. Critical — a production migration provisions a fixed-credential account.**

The migration creates or overwrites a known email with a password embedded in source, activates the account, clears deletion status, and selects the first existing job. That job can be privileged. This runs without an environment restriction. Production execution and the account's current existence were not checked.

Evidence: [test-user migration](/Users/sean/Documents/Projects/_bocs2026/database/migrations/2026_09_12_140000_create_bocs_api_test_user.php:9).

Remediation: check for the provisioned account in production, disable it or replace its credentials, and revoke its tokens if present. Audit its access and changes. Move developer provisioning into an explicit local/test-only workflow with generated credentials. Editing a previously run migration does not remove an existing account; avoid rollback as an account-cleanup mechanism because `down()` deletes by email.

**3. High — original dependency advisories; PHP mismatch applies to local PHP 8.3, not production PHP 8.5.**

The manifest allows PHP 8.3, but the original locked Symfony 8.1 components require PHP >=8.4.1. The owner corrected production to PHP 8.5 on 10 November, so that minimum does not establish a production mismatch. Local PHP 8.3 still cannot execute that original lock. The advisory results below describe the original 9 November snapshot; a pre-existing local lock update was present at the start of the follow-up and was preserved without further dependency changes.

`symfony/http-foundation` 8.1.6 is affected by CVE-2026-108082, an unauthenticated header-parsing CPU-exhaustion issue. [Symfony's advisory](https://symfony.com/cve-2026-108082) identifies 8.1.7 as the first fix, with follow-up parser corrections in later releases. Other November advisories affect the locked Foundation, Kernel, Mime, and Routing packages. Update to releases addressing the complete current audit, rather than stopping at the first patched version.

`league/commonmark` 2.10.1 has two advisories, including [quadratic Markdown table parsing](https://github.com/thephpleague/commonmark/security/advisories/GHSA-3q6v-r5mr-hxv8). No application Markdown conversion path was found during this review; dependency presence alone does not establish route-level exploitability. Other advisory prerequisites likewise need individual reachability assessment.

Remediation for later review: resolve and test dependencies against the actual production PHP 8.5 runtime and its extensions. The original Symfony 7.4.23/CommonMark 2.10.7 sandbox was a workaround for running checks on local PHP 8.3, not a required production downgrade. Keep local and production runtime requirements explicit and run Composer's real-platform checks during deployment. Dependency changes remain outside the authorized follow-up scope.

**4. High — login, ordinary API requests, reports, and exports lack application throttling.**

No configured API throttles or named limiters were found in the application routing/bootstrap/provider code. Sixty-five in-process invalid login submissions from the same default test client returned 422 throughout, never 429. This demonstrates absent application throttling; it does not assess a possible Bluehost/CDN limiter.

Evidence: [login route](/Users/sean/Documents/Projects/_bocs2026/routes/api.php:36), [middleware setup](/Users/sean/Documents/Projects/_bocs2026/bootstrap/app.php:16), [service provider](/Users/sean/Documents/Projects/_bocs2026/app/Providers/AppServiceProvider.php:21).

Remediation: reject excess requests before geolocation, hashing, SQL, and PDF rendering. Apply separate login, general, write, and expensive-operation budgets. Use both per-user and per-IP budgets, with careful handling of offices sharing one IP. Distributed requests evade per-IP limits, so edge filtering and origin capacity controls remain necessary. Laravel documents [named limiters and route middleware](https://laravel.com/docs/13.x/routing#rate-limiting).

**5. High — disabled accounts and token expiration are not consistently enforced.**

`setStatus` changes the database flag without revoking existing tokens. No application middleware checks active status on protected requests. An inactive authenticated fixture could access `/api/jobs`; authentication was supplied with Passport's testing helper, so this verifies missing post-authentication enforcement, not JWT validation. The login check compares `is_active === '0'`, which can miss integer/boolean zero from database hydration.

`login` issues a personal access token and then edits its database `expires_at`. That does not alter the issued token's expiry. Passport documents that these columns are [display-only for expiry](https://laravel.com/docs/13.x/passport#token-lifetimes). No issuance TTL configuration is present in the provider; Passport 13.8.0's [default personal token TTL is one year](https://github.com/laravel/passport/blob/v13.8.0/src/Passport.php). The advertised 12-hour/30-day dates therefore need not match signed expiry. Production tokens were not decoded or tested.

Evidence: [token creation and expiry](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/AuthenticationController.php:44), [account deactivation](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/EmployeeController.php:168).

Remediation: enforce boolean active status on every authenticated request and revoke tokens on deactivation. Set token lifetime before issuance through a tested Passport issuance flow; test the actual signed `exp` and rejection after expiry for both remember modes. Do not mutate shared global TTL state per request without accounting for long-lived workers.

**6. High — resource consumption can grow with database size and third-party latency.**

Employee lists include all logs; advertisers, agencies, contracts, and log endpoints load unbounded collections and relations. `LogController::index` reads logs and also writes a new log on every view, amplifying storage and query costs. Some queries fetch a collection only to use its first result or count it. PDF rendering remains synchronous. Sales-report index migrations already exist, which is positive, but indexes do not bound response size.

Login and logout call `Location::get` synchronously. Login does so before credential verification, making an optional external service part of an unauthenticated critical path. The repository does not supply explicit timeouts for that lookup; installed package defaults and network behavior need checking.

Evidence: [employee list](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/EmployeeController.php:21), [log collection](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/LogController.php:22), [geolocation](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/AuthenticationController.php:32), [PDF generation](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/ContractController.php:422).

Remediation: paginate, cap page size, select necessary columns, bound filters/date ranges, aggregate in SQL, and remove unneeded eager-loaded logs. Use `first()`, `exists()`, and database `count()` where appropriate. Scope any report cache by user/permission/filters to avoid cross-user leakage; bound cache keys and protect against simultaneous cache rebuilds. Remove geolocation from the authentication response path, or use short explicit timeouts, caching, and a harmless fallback. Limit concurrent exports; queue them only if Bluehost permits a reliable worker/cron arrangement. The current `QUEUE_CONNECTION=sync` example does not move work out of PHP requests.

**7. High for correctness — Vue treats rejected saves as successful control flow.**

`STORE_CONTRACT` catches a rejected Axios request and returns `e.response`, resolving the Vuex action. The contract form then displays the response message through the success snackbar path and navigates away. A source-executed probe reproduced this with a 422 response. Similar catch-and-return patterns exist in employee, advertiser, agency, and job actions; each caller needs review.

Evidence: [Vuex contract save](/Users/sean/Documents/Projects/BOCS_v2/src/store/modules/contract.js:143), [form save](/Users/sean/Documents/Projects/BOCS_v2/src/components/forms/Contract.vue:1153), [probe runner](vue-probes.mjs).

Remediation: consistently reject failed actions, handle them once at the form boundary, keep the form and its data visible, show server field errors, and navigate only after a successful save. Restore loading/disabled state in `finally`. Add user-level tests proving a 422/403/429/500/network failure cannot show save success or discard the form.

**8. Medium — API/Vue error handling loses information needed for recovery.**

The centralized API renderer is a useful starting point: it standardizes common JSON errors and hides raw unexpected exceptions when debug is off. However, rebuilding HTTP exception responses drops their original headers. Probes reproduced missing `Retry-After` on 429 and missing `Allow` on 405. The request ID is generated only when rendering a server error, accepts an arbitrary caller-supplied value, and is not added to the logger's context by this code. A matching ID in exception logs is therefore not guaranteed.

Vue's normalizer preserves the field-errors map but discards nested server metadata such as `error.request_id` and `error.category`. Timeout errors receive the body code `network_error`. It also synthesizes `error.response` for transport failures, so downstream code must not interpret response-object presence as proof that an HTTP response arrived. Login uses Axios's broad `ERR_BAD_REQUEST` code to show incorrect credentials even for HTTP 429; a probe reproduced that behavior and no local attempt-counter increment. Login's client-only countdown is not a security boundary.

Evidence: [API renderer](/Users/sean/Documents/Projects/_bocs2026/app/Http/Responses/ApiErrorResponse.php:29), [Vue normalizer](/Users/sean/Documents/Projects/BOCS_v2/src/services/api.js:19), [login feedback](/Users/sean/Documents/Projects/BOCS_v2/src/pages/Login.vue:88).

Remediation: preserve protocol headers and stable machine-readable error codes. Generate a bounded server request ID before handling the request, include it in log context and responses, and treat a separate client correlation ID as untrusted. Keep operational diagnoses in server logs; give users an action and a support reference. Logout currently returns a raw exception message and should use the same safe error contract. Never log passwords, bearer tokens, full authorization headers, or entire Axios error/config objects; the Vue authentication action currently logs the full error, which can contain submitted credentials.

**9. Medium/high depending on reachability — frontend dependencies need staged updates.**

The lock contains Axios 1.7.4, Moment 2.29.4, Vuetify 2.6.10, Vue 2, and old Vue CLI tooling. The npm audit reports the counts above, including a critical transitive `form-data` finding in the production dependency graph. These counts are dependency-level findings, not proof that all listed issues are exploitable in the shipped browser bundle. Several Axios/form-data advisories concern Node HTTP adapters, which may not execute in this browser application. Assess actual bundle reachability separately from build/CI exposure. [Vue 2 reached end of life in December 2023](https://v2.vuejs.org/eol/).

Remediation: prioritize compatible Axios and other direct dependency patches, validate their transitive graph, and test the browser build. Plan a supported Vue/Vuetify/tooling migration or maintained security support. Do not apply `npm audit fix --force` wholesale; several suggested fixes change framework majors, and one ExcelJS suggestion is a downgrade requiring functional review.

**10. Medium — predictable passwords, weak validation, and partial writes increase abuse and support risk.**

Employee creation derives the initial password from the birthday, while employee data endpoints expose birthdays to authenticated users. Replace this with a random, expiring invitation/reset flow and forced initial password setup. Many write validators require fields without type, length, numeric/date-range, uniqueness, or relation-existence checks; malformed input can reach SQL or business logic and become 500 errors. Use validated allowlists rather than passing all input into models. Review duplicate email data before adding a unique constraint.

Several controllers save data and then perform logging or other operations without a transaction. If the later operation fails, a user can see an error after the business write succeeded. Retrying may duplicate work. Use transactions for atomic database changes, appropriate after-commit side effects, and server-backed idempotency for retryable create/financial operations.

Evidence: [employee creation](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/EmployeeController.php:30), [contract validation](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/ContractController.php:111).

**11. Medium — GET routes mutate state and text exports write persistent files.**

Contract status changes use GET, and PDF/text GETs mark contracts printed and create logs. Text export writes a filename derived partly from stored contract data into the process working directory, sends raw headers, calls `exit`, and does not clean up. This risks storage accumulation, concurrent filename collisions, broken framework middleware/error handling, and potentially file/path exposure depending on deployed working directory and input controls. No production path exposure was tested.

Evidence: [status route](/Users/sean/Documents/Projects/_bocs2026/routes/api.php:72), [status mutation](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/ContractController.php:394), [text generation](/Users/sean/Documents/Projects/_bocs2026/app/Http/Controllers/ContractController.php:443), [Vue contract service](/Users/sean/Documents/Projects/BOCS_v2/src/services/contract.js:27).

Remediation: migrate status changes to an authorized, validated PATCH operation and update Vue together. Separate explicit state changes from download reads. Stream downloads through framework responses or private temporary storage with bounded filenames and cleanup. Avoid automatic retries of these existing GET routes until their side effects are addressed.

**12. Deployment controls require verification on Bluehost.**

The local Docker PHP config enables displayed errors, allows 64 MB posts, and uses a 512 MB per-process memory ceiling. Those are local settings, not proof of production settings. The example environment uses debug logging, one unrotated log file, file cache, and synchronous queues. Verify actual production values. At 512 MB per process, a small number of busy workers can consume substantial account memory; raising limits is not an overload strategy.

Confirm the web-accessible `/_bocs` directory exposes only Laravel's `public` entry point and intended public assets. Keep `.env`, source, `vendor`, signing keys, logs, backups, and exports outside the web root. Laravel's [deployment guidance](https://laravel.com/docs/13.x/deployment) requires correct public-root routing and production debug settings. Bluehost [restricts some shared-host PHP settings](https://www.bluehost.com/help/article/bh-php-settings-that-cannot-be-modified); exact worker/firewall controls depend on the account.

## Detecting a possible DDoS attack

A DDoS attack is a distributed attempt to exhaust bandwidth, connections, workers, CPU, or dependencies. A CPU-heavy endpoint can fail at a surprisingly low request rate. A traffic spike alone is not proof: deployments, slow SQL, an outage at a third party, legitimate users, and a frontend request loop can produce similar symptoms.

Collect and compare **edge traffic**, **requests reaching the origin**, and **server pressure**. Edge-blocked traffic does not necessarily consume PHP workers. Conversely, an exposed origin can be attacked without a CDN spike.

| Signal | What to record | Example investigation trigger, to tune to a measured baseline |
| --- | --- | --- |
| Request volume | Requests/minute, route template, method, unique clients, top source networks | Over 3× the comparable normal period for five minutes, with an absolute traffic floor |
| Failed authentication | Failed/successful login counts, pseudonymous account key, trusted client IP | Sudden failures for one account from many IPs, or many accounts from one source |
| Latency | p50/p95 request time by endpoint; DB and external-call time | p95 over 2× baseline plus a minimum meaningful delay |
| Failure rates | 401/403/404/422/429/5xx counts and ratios, with sample-size floors | Sustained 5xx above 2% with at least 100 requests in the interval |
| Origin saturation | Host CPU/memory/process or entry-process quota, DB connections, disk/inodes | Near a documented quota together with rising origin latency/errors |
| Expensive work | Concurrent PDF/report requests, output sizes, rows examined where available | A disproportionate share of origin time from exports or report filters |
| Bypass indications | Origin traffic and trusted proxy source attribution | Origin traffic surges while proxied traffic remains normal |

These are example alert hypotheses, not configured alerts or safe throughput limits. Establish normal business-hour and off-hour patterns, then tune thresholds. Browser users behind office NAT must not be counted as one user. IPs, countries, and user agents are useful context, not reliable identities.

Use a compact structured completion log: UTC timestamp, server request ID, route template, method, status, duration, response bytes, authenticated user ID if any, trusted client IP if needed, and limiter outcome. Record failed authentication, denied privileged actions, role/status changes, and token revocation. Avoid request bodies, token-bearing query strings, credentials, and unconstrained user-supplied log fields. Protect access to logs and set retention/rotation; do not write an additional database row for every rejected attack request. [OWASP's logging guidance](https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html) covers event selection and sensitive-data exclusions.

On Bluehost, obtain the domain access/error logs and resource-usage/throttling data available to this account. Ask support for worker/entry-process, CPU, memory, MySQL connection, and inode limits, plus incident timestamps and firewall/DDoS controls. Bluehost describes its [CPU protection/resource troubleshooting](https://www.bluehost.com/help/article/cpu-performance-issues). Laravel logs alone miss traffic rejected before PHP and cannot establish network saturation.

## Countermeasures suited to shared hosting

```mermaid
flowchart LR
    C[API clients] --> E[Upstream DDoS filtering and WAF]
    E --> H[Bluehost web server and account quotas]
    H --> A[Laravel limits, authorization and bounded work]
    A --> D[Database and optional external services]
```

**Upstream filtering:** use a reverse proxy/CDN with DDoS protection in front of the actual API hostname, plus targeted WAF and rate rules for the deployed API paths. The current production URL places the API under `rx931.com/_bocs/api`; DNS proxying applies to the hostname, so check effects on the rest of `rx931.com` before changing DNS. An API subdomain can make rule ownership and deployment clearer, but it does not create process isolation if it uses the same hosting account. Proxy support, current DNS, TLS mode, and plan capabilities have not been verified.

For authenticated APIs, use API-compatible blocking/rate responses; broad browser challenge pages can break Axios clients. Exclude private authenticated responses from shared caching. Protect the origin so traffic cannot bypass the proxy: request host-supported origin restrictions or authenticated-origin connections. Do not apply a server-wide Cloudflare IP allowlist yourself on a shared server; it can affect unrelated sites or exceed account permissions. [Cloudflare explains origin protection](https://developers.cloudflare.com/fundamentals/security/protect-your-origin-server/) and [rate-limit rule capabilities](https://developers.cloudflare.com/waf/rate-limiting-rules/). A proxy does not protect a publicly reachable origin from all direct attacks.

**Application admission control:** after measuring normal Vue traffic, a conservative staging experiment could start with login at 5 attempts/minute per IP+normalized account pair plus a broader IP budget, ordinary traffic around 120 requests/minute per authenticated user, and exports around 5/minute per user with a concurrency cap. These are proposed trial values, not production settings. Add account-wide abuse detection carefully: a hard global account lockout lets an attacker lock out a victim. Office-wide IP ceilings need additional headroom. Per-user export limits alone do not bound total concurrent server work.

Use a bounded, consistent limiter store. Redis can provide shared counters if available and isolated, but it has not been confirmed on this plan. File counters add disk activity and are local to one server; database counters compete with business queries. Test the actual store under modest staging concurrency and decide how dependency failures behave. Avoid unbounded attacker-controlled keys. Correct trusted-proxy configuration is essential: trusting arbitrary forwarded IP headers makes IP limits spoofable; ignoring the proxy makes all users appear as one IP.

**Bound work:** cap JSON and upload bodies at the web server/edge and application layers using actual endpoint needs; return 413/422 rather than allocating arbitrarily large arrays or strings. Use pagination, finite report ranges, timeouts on outbound calls, limited query complexity, and bounded expensive-operation concurrency. Default API reads should complete promptly; do not solve slow requests by raising timeouts and memory without measuring concurrent capacity.

**Shared-account isolation:** enable MFA for Bluehost/control-panel and administrator access, use individual SSH/SFTP credentials, deploy only public assets under the web root, restrict writable locations to those the application needs, and use a dedicated least-privilege database user. Never use world-writable permissions as a fix. A subfolder or subdomain under the same Unix account is not a strong boundary against a compromised neighboring application. Separate accounts or a managed service/VPS become appropriate when stronger isolation, reliable workers, resource guarantees, or sustained API capacity are required; moving hosts alone does not fix application authorization or upstream DDoS protection.

**Recovery:** retain tested backups and a known-good deployment artifact, rotate logs, monitor disk/inodes, and keep expensive report/export routes independently disableable. During an incident, use edge filtering first, preserve a small useful traffic/log sample, temporarily shed nonessential work, and contact the host if account/network capacity is saturated. Avoid blocking the CDN's proxy IPs or running a production stress test while investigating.

## Frontend error behavior to implement

Use one dedicated Axios client for the API, with a finite timeout appropriate to each class of operation, stable error normalization, and narrowly scoped authorization headers. Keep HTTP status, application code, field errors, request ID, retry-after value, and transport/cancellation category as distinct fields. Keep failed Vuex actions rejected. Remove full Axios error/response logging from production, especially login errors containing request configuration.

| Situation | Vue behavior | API behavior |
| --- | --- | --- |
| 400 malformed request / bad credentials | Show a precise permitted message; keep user input appropriately | Stable public code; no internal exception details |
| 401 expired/revoked authentication | Clear auth once, request login, preserve a safe return location | Consistent JSON; enforce actual token expiry |
| 403 insufficient permission | Keep the session; explain denied access | Policy-enforced denial without performing the write |
| 404 missing/stale record | Show missing record and offer refresh/navigation | Safe, consistent not-found response |
| 409 state/duplicate conflict | Explain conflict and allow reconciliation | Enforce constraints/transactions and return a stable conflict code |
| 422 validation | Keep form open; bind `errors[field]` to Vuetify error messages; focus first invalid field | Validate types, lengths, relationships and business constraints before writes |
| 429 throttled | Display cooldown from `Retry-After`; prevent request loops | Preserve `Retry-After` and machine-readable code |
| 5xx / HTML WAF error / malformed JSON | Friendly unavailable message with support ID if supplied; preserve unsaved changes | Safe error; detailed server-side report linked to request ID |
| Timeout/offline | Explain connectivity/uncertain save result; allow deliberate recovery | Bound external work; support reconciliation/idempotent writes |
| Deliberate cancellation | Stop loading quietly; suppress stale response updates | Cancel downstream work where supported |

Only retry confirmed safe reads, using bounded backoff and jitter; honor `Retry-After`. Do not blindly retry writes or the existing state-mutating GET endpoints. A client timeout does not prove the server failed to save. Idempotency keys require server-side storage, user scoping, payload validation, and replay behavior; adding a header alone provides no protection. Deduplicate repeated requests, debounce search/filter changes, and cancel obsolete reads so the frontend does not create its own traffic surge.

Prefer one relevant notice over multiple toasts for a burst of failures. The current snackbar array only appends and should remove/cap expired entries. Keep session/role display responsive to a server 401/403 rather than treating localStorage user data as proof of permission. Existing token storage clears expired values when loading, which helps UX, but it is not a server security check. JavaScript-readable tokens remain exposed if the frontend has XSS; assess CSP and, if changing authentication architecture, the CSRF/CORS implications of secure HttpOnly cookies. No arbitrary `v-html` use was found in the reviewed Vue source; continue rendering error messages as text.

## Recommended work sequence and acceptance checks

1. Disable/secure the provisioned test account if present and revoke its tokens. Close employee/job escalation paths with policies and a confirmed role matrix. Verify lower roles cannot change roles/status or access another executive's records.
2. Review a patched lock against production PHP 8.5 and verify the deployed web and CLI runtime/extensions. Re-run the existing suite, real MySQL integration checks, and both dependency audits. The recorded advisory evidence remains a dated snapshot; verify the currently deployed lock before concluding which advisories still apply.
3. Correct disabled-account and signed-token expiry enforcement. Exercise real token issuance, expiry, revocation, logout and password change in staging.
4. Add named application limits, preserve their headers, implement safe request correlation, remove optional geolocation from the login critical path, and verify the proxy client IP using the actual hosting topology.
5. Fix Vue rejection propagation and form error rendering. Test 401/403/422/429/500, an HTML edge response, timeout, cancellation, and the uncertain-save case. Verify no false success, lost form, duplicate write, stuck spinner, or credential-bearing console log.
6. Bound queries/exports, introduce appropriate concurrency limits and caching, then run a gradual staging load test with synthetic data, predefined latency/resource stop conditions, and the hosting provider's permitted limits. This review has not established a safe requests-per-second figure.
7. Configure the upstream/WAF and origin controls available on the account, collect baseline traffic/resource metrics, test alerts with benign fixtures, and rehearse backup restore and rollback.

Remaining deployment inputs: current proxy/CDN and TLS configuration, available Bluehost logs/SSH and account quotas, public-root mapping, effective production environment/PHP settings, installed lock/vendor versions, expected legitimate concurrency, complete role rules, and worker/cache availability. Exact firewall settings, production rate thresholds, and a verified capacity ceiling depend on those inputs.
