# Contracts and contract revisions assessment — 10 November 2026

Assessment only. No contract/revision schema, save/version numbering, or ownership policy for individual contract mutation endpoints was changed. The implemented work in this request concerns list filters and employee/page authorization. The previously deferred token-expiration and contract-save feedback findings remain outside this work.

Evidence: current Laravel/Vue source, read-only inspection of the local imported MySQL schema, and two isolated SQLite reproductions. Local database observations are not proof of production schema or data. No production connection or data mutation was used.

## Findings, in implementation order

| Priority | Finding and evidence | Effect | Suggested correction |
| --- | --- | --- | --- |
| High | `ContractController::update` loads by ID without checking the actor's contract ownership or permission. An isolated request from Executive A updated Executive B's contract successfully. `show`, status, and export methods also lack an explicit per-contract policy. | List scoping does not protect direct record endpoints; revision creation can record an unauthorized change. | Add a `ContractPolicy` for viewing, updating, changing status, and exporting; enforce it on every entry point. Define Traffic/Accounting abilities explicitly before implementation. |
| High | Revision creation branches on `count() == 1`; all other counts use version `1`. Four isolated edits produced `[1, 2, 1, 1]`. Local imported data has **30 duplicate `(contract_id, version)` groups**. | Ambiguous version history and unreliable version ordering. | Allocate sequential numbers per contract under a row lock, add a unique `(contract_id, version_number)` constraint after cleaning/backfilling, and order history explicitly. `MAX()+1` alone does not prevent races. |
| High | Snapshot insertion, contract update, and audit log are separate operations; no transaction, lock, or expected-version check. | Partial history on failure; concurrent editors can overwrite each other or snapshot the wrong predecessor. | One database transaction, lock the contract row, reject stale expected-version values with HTTP 409, insert immutable version, update current pointer, write audit event, commit. |
| High | Update has no field/date/money validation and calls `$contract->update($request->all())`. The model permits ownership, totals, number, active, and printed fields. Station is imploded before validating its type. | Invalid input can fail with 500; client-controlled ownership/totals/status can bypass intended workflows. | Dedicated validated request DTO, explicit allowed fields per permission, server-side monetary calculations, and field-level 422 responses. This is a separate change from the deferred false-success UI finding. |
| High | Live local schema differs from migrations: current `detail` is `LONGTEXT`, revision `detail` is **VARCHAR(1000)**, and live revision `version` is **VARCHAR(255)** rather than the migration's integer. | Large contracts can fail snapshot insertion or truncate depending on SQL mode. Lexical version sorting is unsafe. | Compare production `SHOW CREATE TABLE` first. Align historical text capacity and version types through a reviewed migration; preserve the original imported values during conversion. |
| Medium | Revisions are **before-images**: each edit stores the old contract, while the newest state exists only in `contracts`. Zero advertiser/agency IDs are replaced from the incoming request before taking the snapshot. | The latest version is absent from revision history, and some snapshots are not faithful copies of the pre-edit record. | Adopt a clear immutable after-image model for version 1 and every subsequent accepted edit. Snapshot the exact predecessor before any repair when migrating existing history. |
| Medium | `employee_id` on snapshots is the contract owner, not the editing actor. `note` exists in the table, but update does not assign it, and the model's fillable list omits it. Reproduction confirmed supplied notes were lost. | Weak attribution and no reliable change reason. | Separate `executive_id`/owner from `created_by`/editor; record reason, created timestamp, predecessor ID, and changed fields. Do not infer historical editors from owners. |
| Medium | Both live tables have only their primary-key index. Revision table has no foreign keys or unique contract/version key. `ContractRevision::Sale()` defaults to `sales.contract_revision_id`, a column absent from the inspected sales schema. | Orphans, slow history lookups, duplicate versions, and a broken/undefined relationship if invoked. | Audit orphans first; add appropriate indexes, FKs with explicit retention behavior, unique version key; explicitly link sales to the applicable immutable contract version where the business needs that linkage. |
| Medium | Stations are delimited strings; cash/ex-deal/production values repeat across Manila/Cebu/Davao columns. Totals repeat stored component values. Parent relationship uses a BO-number string. | Adding a station requires schema/code edits; totals drift; parent links lack referential integrity. | Normalize station allocations and parent contract identity; compute totals from canonical amounts or verify intentional issued totals. Preserve the legal values of issued versions. |
| Medium | Snapshots reference live Agency/Advertiser/Employee rows, so later profile changes can change rendered historical names. Printed flags are changed during exports, without a version-specific print record. | A regenerated historical contract may differ from what was issued; printing history is ambiguous. | Preserve the names/legal details actually issued with each immutable version, and record print/export events against that version, optionally keeping artifact/hash metadata. |
| Medium | Contract `show` loads `Sale.Revision`, but not the contract's own `Revision` relation. The routes and Vue contract form do not expose a contract-version timeline/detail/compare flow. | Saved contract snapshots are not a usable review history in the application. | Add authorized read-only history/detail/compare and historical-print endpoints. If restore is required, create a new version from a chosen historical state; never overwrite the historical row. |

`ContractController.php` anchors: `update` at line 201, version branch at 220, mass update at 306, status at 328, PDF at 356, text export at 377. `ContractRevision.php` defines the fillable fields and relationships. Original schema files: `2022_03_08_030553_create_contracts_table.php` and `2022_03_08_030752_create_contract_revisions_table.php`. The read-only local schema inspection is summarized here without customer rows.

## Recommended normalized design

Full snapshots are useful for history. Duplication between different versions is intentional; normalize repeated structures within a version without replacing historical values with mutable current profiles.

| Table | Responsibility and important constraints |
| --- | --- |
| `contracts` | Stable identity: ID, unique generated contract number, nullable `parent_contract_id` FK, creator, current-version pointer, lifecycle/archive fields. Keep a parent FK instead of `parent_bo = 'none'`; prevent cycles. |
| `contract_versions` | Immutable complete business state: `contract_id`, integer `version_number`, predecessor, editor, executive owner, agency/advertiser references, dates, BO/CE numbers and order type, product/detail, reason, currency. Unique `(contract_id, version_number)`. Ensure a current pointer belongs to the same contract. |
| `stations` | Stable station IDs/codes and display names. |
| `contract_version_allocations` | `contract_version_id`, `station_id`, category (`cash`, `ex_deal`, `production`), amount; unique version/station/category. Adds stations without adding columns. |
| `contract_version_charges` | Where the present VAT/discount labels and rates have separate meaning: version, charge category, rate/value fields with defined units and decimal precision. Avoid packing accounting rules into arbitrary strings. |
| `contract_version_parties` | Immutable issued names/legal details plus optional current agency/advertiser/employee IDs. This preserves document history despite current-profile changes or archival. |
| `contract_events` | Actor, event type, timestamp, version ID where relevant, reason and print/export artifact metadata. Operational events do not rewrite issued versions. |
| `sales` | Keep stable contract identity; optionally add explicit version FK for the commercial terms used at posting. Historic sales with an unknown version must remain marked unknown until reconciled. |

Use exact decimal arithmetic for money and defined VAT/discount rounding rules. `DECIMAL(18,2)` is a candidate, not an automatic replacement for the current `(50,2)`: audit maximum amounts and required precision first. Prefer derived totals; if an issued contractual total must remain stored, retain it as a documented snapshot value and reconcile it to allocations.

Suggested write flow:

```text
Validate payload and authorize actor
BEGIN
  Lock stable contract row
  Compare submitted expected_version to current_version; conflict => rollback/409
  Build and validate a complete new version and station allocations
  Insert next immutable version and its issued party details
  Update current_version pointer
  Insert actor/reason audit event
COMMIT
Return new version and current contract representation
```

## Safe migration plan

1. Confirm business rules: which changes create a version, who can amend/approve, draft versus issued state, whether sales bind to the signing version, and how status/print events should behave.
2. Back up and compare actual production schema with migrations. Inventory zero/missing references, duplicate numbers and versions, overlength details, parent-BO ambiguity, inconsistent totals, and deleted profiles.
3. Add new tables alongside the existing ones. Preserve legacy revision IDs, raw version labels, original timestamps, and source identifiers. Do not renumber legacy rows destructively.
4. Reconstruct chronology where evidence permits; flag ambiguity. Duplicate version labels and equal timestamps do not prove an exact historical order. Do not invent actors or change reasons.
5. Backfill immutable versions from verified before-images and a cutover snapshot of the current row. Reconcile every monetary component and document field. Retain original tables for comparison/recovery.
6. Implement the transactional service and policy, then test real concurrent edits, failed writes, retries, idempotency, dates, long text, and financial rounding. Rebuild historical print previews and verify party names remain stable.
7. Cut over via a controlled deployment with read reconciliation and a rollback plan. Avoid uncontrolled dual writes. Production schema changes require a separately reviewed implementation.

## Isolated evidence

`ContractRevisionAssessmentTest.php` in this folder uses in-memory SQLite and synthetic accounts only. It has guard assertions against non-SQLite or non-memory connections. Its two passing characterization tests confirm existing defects; they are deliberately outside the normal regression suite and must be replaced when those defects are fixed.

Run through the app container with `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `DB_URL=` and separate temporary config/routes cache paths, passing this file explicitly to PHPUnit. The assessment run passed **2 tests / 13 assertions**. The regular implementation regression suite is separate.
