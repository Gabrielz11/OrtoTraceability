# Architecture

Technical reference for OrtoTraceability. For the short version, see the [README](../README.md).

## 1. Overview

**OrtoTraceability** is an independent software engineering project in active development focused on **medical device traceability, chain-of-custody reconstruction, data integrity, and operational audit** across surgical material workflows.

Rather than functioning as a generic ERP or inventory CRUD application, OrtoTraceability is designed as a specialized traceability and reconciliation layer that connects device identifiers (product reference, lot, serial number, and UDI fields), surgical cases, versioned authorizations, physical custody movements, private documentary evidence, and observed billing lines. Its core goal is to make every operational step verifiable, auditable, and reconstructible from warehouse receipt to intraoperative use, return inspection, and post-procedural reconciliation.

> [!NOTE]
> This repository is an independent development project using **synthetic data only**. It is not in production, does not serve live patients or healthcare institutions, and does not claim regulatory certification or legal compliance.

---

## 2. Problem Statement

In surgical supply chains — particularly for high-value implantable medical devices (such as orthopedic prostheses, trauma plates, screws, and surgical kits) — operational records are frequently fragmented across separate teams and systems:

- **Pre-procedural authorizations** define which devices and quantities are covered for a surgical case, often arriving as separate documents or revisions.
- **Logistics and warehousing** ship complete surgical kits containing both essential implants and backup/contingency sizes to prevent intraoperative shortages.
- **Intraoperative capture** records which specific lots or serial numbers were actually implanted, opened unused, discarded, or returned.
- **Post-procedural billing observations** are submitted after the procedure and may diverge from what was authorized or physically consumed.

When these facts live in disconnected spreadsheets or mutable tables:
1. **Custody gaps appear**: teams cannot prove whether unconsumed items were returned, inspected, quarantined, or lost in transit.
2. **Silent overwrites erase history**: direct balance edits or mutable authorization/billing records destroy forensic context.
3. **Reconciliation becomes manual and error-prone**: comparing authorized (`A`), delivered (`D`), consumed (`U`), returned (`R`), discarded (`X`), and billed (`B`) quantities requires manual cross-checking, and missing data is often mistakenly treated as zero.

OrtoTraceability addresses this operational gap by modeling custody as an append-only event ledger, versioning every authorization and billing observation, securing supporting documents with server-side SHA-256 verification, and running deterministic reconciliation rules over point-in-time snapshots.

---

## 3. Project Objectives

- **End-to-end device traceability**: track devices by catalog reference, lot code, serial number (when applicable), and UDI attributes (`UDI-DI` / `UDI-PI`) across organizations, locations, and surgical cases.
- **Verifiable chain of custody**: record every physical state transition (receipt, dispatch, partial/full hospital delivery, consumption, disposal, return, inspection, quarantine, and compensating reversal) without direct balance editing.
- **Deterministic operational audit**: reconcile authorization, custody, consumption, return inspection, evidence, and observed billing using versioned, reproducible rules (`AUD-001` through `AUD-010`) without relying on black-box heuristics or AI.
- **Data integrity and explicit uncertainty**: preserve historical revisions, enforce database-level append-only rules, and report incomplete data explicitly as `UNKNOWN` rather than coercing missing values to `0` or false `PASS`.
- **Strict multi-tenant isolation**: derive tenant boundaries exclusively from authenticated identity across web routes, APIs, caches, queued listeners, and Artisan commands.

---

## 4. Core Capabilities

The table below distinguishes between **implemented and test-verified** capabilities, **partially implemented** capabilities, and **planned** capabilities. "Implemented & Verified" means that at least one automated test exercises the capability over HTTP:

| Capability | Status | Verified Implementation Evidence |
|---|---|---|
| **Multi-tenant isolation & RBAC** (`P0-01`) | Implemented & Verified | `tenants`, `BelongsToTenant` global scope, `RequireRole` (`admin`, `instrumentator`, `auditor`), Laravel Sanctum API auth, tenant-scoped dashboard cache, queue listeners, and Artisan commands (`TenantIsolationTest`, `RbacAndApiSecurityTest`). |
| **Catalog, organizations, locations, lots & serials** (`P0-02`) | Implemented; verified at service level only (no HTTP test) | `ProductTemplate` (UDI-DI), `StockItem` (UDI-PI), `Organization`, `Location` (`warehouse`, `transit`, `hospital_case`, `return_inspection`, `quarantine`), `DeviceLot` (unique per tenant+product+lot), `SerializedUnit` (unique per tenant+product+namespace+serial) (`TraceabilityLedgerTest`). |
| **Append-only custody ledger, projections & idempotency** (`P0-03`) | Implemented; verified at service level only (no HTTP test) | `CustodyLedgerService`, `custody_events`, `movement_lines`, `balance_projections` with deterministic `SELECT ... FOR UPDATE` lock ordering, `idempotency_records` with SHA-256 request hashing, SQL append-only/non-negative triggers, and real multi-process MySQL 8.0 concurrency verification (`MySqlConcurrencyTest`, `MySqlLedgerConcurrencyTest`, `LedgerIdempotencyTest`, `PersistenceAndConcurrencyTest`). |
| **Versioned authorizations & `UNKNOWN` handling** (`P0-04`) | Implemented & Verified: draft, item from catalog (code and description always taken from it), confirm with a time-zoned effective date, revise and discard on the surgery screen (`AuthorizationScreenTest`, `BillingAndAuthorizationHttpFlowTest`) | `AuthorizationService` with `revision`, `supersedes_id`, `document_state`, `completeness_status`, immutable confirmed revisions, point-in-time snapshot lookup, and explicit `UNKNOWN` / `NOT_APPLICABLE` outcomes (`AuthorizationRevisionTest`). |
| **Dispatch, partial receipt, consumption & return/reversal workflows** (`P0-05`, `P0-06`) | Implemented at service level; not yet available in the UI | `CaseCustodyWorkflowService`: `dispatchToCase`, `receiveAtHospital` (partial/full), `recordConsumption` / `recordOutcome` (bounded by the custody of that surgery, single-use serial enforcement, separated dispositions, justification required for blocked, quarantined or expired lots), `recordReturn`, `inspectReturn` (approved → `available`; damaged, blocked or expired → `quarantine`), `cancelSurgeryPreservingCustody`, and `reverseEvent` (`CaseCustodyAndReversalTest`, `CaseScopedCustodyTest`, `ConsumptionOutcomeTest`, `LotExceptionConsumptionTest`). |
| **Private evidence management & hash-chained security audit** (`P0-07`) | Implemented & Verified | `EvidenceService` (private local storage, server-side SHA-256 on store & retrieve, extension/MIME allowlist, path-traversal and executable payload blocking), `SecurityAuditService` (deterministic SHA-256 hash chain per tenant/stream with head-row locking and PHI redaction), `EvidenceController` (`EvidenceAndSecurityAuditTest`). |
| **Observed/simulated billing revisions** (`P0-08`) | Implemented & Verified | `BillingObservationService`, `billing_observations`, `billing_observation_lines` with strict `BCMath` decimal arithmetic (zero floats), explicit ISO-4217 currency, `credit_reversal` lines, `supersedes_id`, and persisted `null` vs. `0.0000` distinction (`BillingObservationTest`). Multi-line entry and correction on the surgery screen; one current revision per surgery and document, and resending the same content adds none (`BillingAndAuthorizationHttpFlowTest`). |
| **Deterministic audit engine (`AUD-001`–`AUD-010`)** (`P0-09`) | Implemented & Verified | `DeterministicAuditEngineService`, `rule_versions`, `audit_runs`, `findings`, `finding_occurrences` over immutable snapshots with explicit `reference_time`, deterministic re-execution without duplicate findings, and full `PASS` / `FAIL` / `UNKNOWN` / `NOT_APPLICABLE` classification (`DeterministicAuditEngineIntegratedTest`). |
| **Surgical workflow UI, Kits & Real-time OR Display** | Partially verified: surgery, evidence, billing and audit screens and the kiosk link have HTTP tests; kits do not | Blade + Tailwind + Alpine.js interface for surgeries (`procedimento`, `plano_saude`, live stock search, medical disclaimer modal for out-of-authorization use, integrated **Evidence & Billing** and **Deterministic Audit** tabs with role-aware UI), surgical kit templates, stock management, and a Laravel Reverb kiosk display (`/display/surgery/{id}`) opened by a temporary signed URL: it needs no login, lasts 12 hours (`config/kiosk.php`), and shows the patient's initials, the procedure and the hospital, without the patient's or the doctor's name. Signed URLs without an expiration are refused (`SurgeryStockAndAuthorizationFlowTest`, `SurgeryAuditAndEvidenceUiTest`, `DivergenceAndKioskExposureTest`, `KioskDataTest`). |
| **Findings review center & human exception workflow** (`P0-10`) | Implemented & Verified | `FindingReviewService`, `FindingController`, `finding_resolutions`, `review_decisions` with database append-only triggers, mandatory evidence, author ≠ reviewer segregation of duties (`403` on self-review), exception approval without altering calculated deltas, and automatic reopening on fingerprint changes (`FindingReviewAndReopenTest`). |
| **Traceability Explorer UI (direct & reverse lot/serial lookup)** (`P0-11`) | Implemented & Verified | `TraceabilityExplorerService`, `TraceabilityExplorerController` (Web UI + `/api/traceability/explore`) returning full custody timeline, bucket balances, impacted surgical cases, linked evidence, and audit findings strictly scoped to the authenticated tenant (`TraceabilityExplorerTest`). |
| **Staged CSV import pipeline** (`P0-12`) | Implemented & Verified | `CsvImportService`, `CsvSecurityValidator`, `ImportController`, `import_batches`, `source_records` with private staging, per-row validation preview, binary/script/formula-injection blocking, and idempotent transactional commit (`CsvImportStagingTest`). A billing file never replaces a current invoice silently: the batch screen lists each replacement, and the commit needs an explicit authorization and a reason (`CsvInvoiceReplacementTest`). |
| **Persisted metrics dashboard, safe CSV export, dark mode & i18n** (`P0-13`) | Implemented & Verified | `AuditMetricsService`, `ReportExportService`, `DashboardController`, `ReportExportController`, `SetLocale` middleware with explicit `FAIL` vs. `UNKNOWN` separation, `calculated_at` metadata, CSV formula-injection neutralization (`=`, `+`, `-`, `@`), dark mode, and `PT/EN` i18n (`DashboardMetricsAndCsvExportTest`). |
| **Official E2E demo seeder & full acceptance verification** (`P0-14`) | Implemented & Verified | Idempotent `AcceptanceDemoSeeder` (`OT-DEMO-001`, Tenant A/B, 3 RBAC roles) and end-to-end acceptance suite `AcceptanceDemoE2ETest` (`AT-30`) verifying balance reconstruction, Run 1 divergences, human review segregation, explorer isolation, CSV export, and v2 correction + Run 2 (`PASS` preserving Run 1). |

---

## 5. Medical Device Traceability Lifecycle

OrtoTraceability models device identity at three complementary levels:

1. **Product Catalog (`ProductTemplate`)**: canonical product code, manufacturer, category, unit of measure (`uom`), tracking requirements (`requer_lote`, `requer_numero_serie`), and `UDI-DI` / issuing agency metadata.
2. **Production Lot (`DeviceLot`)**: uniquely scoped to `(tenant_id, product_template_id, lot_code)` — allowing two distinct products to share the same manufacturer lot code without collision, while explicitly preserving nullable `expiry_date` and lot status (`active`, `blocked`, `quarantined`, `expired`).
3. **Serialized Unit (`SerializedUnit`)**: uniquely scoped to `(tenant_id, product_template_id, namespace, serial_number)` with canonical quantity `1`, preventing double consumption across surgical cases.

```mermaid
stateDiagram-v2
    [*] --> available : Receipt (Warehouse)
    available --> in_transit : Dispatch to Surgical Case
    in_transit --> case_custody : Partial / Full Hospital Receipt
    case_custody --> consumed : Confirmed Intraoperative Use
    case_custody --> discarded : Opened Unused / Discarded
    case_custody --> return_inspection : Unconsumed Return
    return_inspection --> available : Inspection Approved
    return_inspection --> quarantine : Inspection Failed (Damaged)
    consumed --> [*]
    discarded --> [*]
```

- **State separation**: for lot-tracked devices, quantities can simultaneously exist across multiple buckets (for example, `10` in `warehouse/available`, `4` in `transit/in_transit`, and `6` in `hospital_case/case_custody`). A single status is never forced onto an entire lot.
- **Expiry and quarantine enforcement**: normal operational dispatches reject lots that are expired, blocked, or quarantined (`BR-005`).

---

## 6. Chain of Custody

All custody changes flow through [`CustodyLedgerService`](../app/Modules/Traceability/Application/Services/CustodyLedgerService.php) and [`CaseCustodyWorkflowService`](../app/Modules/Traceability/Application/Services/CaseCustodyWorkflowService.php):

1. **Append-only movement ledger**: every physical movement inserts an immutable `CustodyEvent` and its associated `MovementLine` records (`receipt`, `transfer`, `dispatch`, `receive`, `consume`, `discard`, `return`, `inspect_approve`, `inspect_quarantine`, `reversal`).
2. **Derived balance projections**: `balance_projections` stores current quantities per deterministic `bucket_key` (`t:{tenant}|p:{product}|l:{lot}|s:{serial}|loc:{location}|st:{custody_state}`). The case states (`in_transit`, `case_custody`, `return_inspection`, `consumed`, `discarded`) belong to one surgery and add `|c:{surgery}`. Balances are never edited directly via CRUD; `php artisan custody:rebuild-projections` recreates them from the events.
3. **Concurrency and deadlock prevention**: every movement locks, in a fixed order, the tenant, the idempotency record, the reversed event, the surgery, the lots, the serials and then all balance rows sorted by `bucket_key`, to avoid lock-order deadlocks and negative balances under concurrent requests (verified in MySQL 8.0 via `AT-05` and `MySqlLedgerConcurrencyTest`).
4. **Idempotency with conflict detection**: critical commands accept an `Idempotency-Key` stored in `idempotency_records` with a SHA-256 `request_hash`. The key is checked before lot, serial, surgery or reversal validation, so replaying the same key and payload returns the original event without duplicating movements, even if those changed since; reusing the same key with a different payload raises `IdempotencyConflictException`.
5. **Mathematical reconstruction**: `CustodyLedgerService::reconstructBalances($tenantId)` replays the entire append-only ledger from scratch; tests compare the result with `balance_projections`.
6. **Compensating reversals**: correcting a confirmed event creates a new `reversal` event linked via `reversal_of_event_id`. Reversals are rejected if the original event was already reversed or if subsequent events have already consumed/moved the target bucket balance.
7. **Post-dispatch cancellation**: cancelling a surgical case after dispatch never erases custody; it preserves balances and explicitly reports pending quantities still in `in_transit` or `case_custody`.

---

## 7. Auditability and Data Integrity

### Deterministic Audit Engine (`AUD-001`–`AUD-010`)
[`DeterministicAuditEngineService`](../app/Modules/AuditEngine/Application/Services/DeterministicAuditEngineService.php) evaluates surgical cases against a frozen, hashed point-in-time snapshot (`input_snapshot` + `input_snapshot_hash`) using an explicit `reference_time` parameter (never depending on wall-clock time during rule calculation):

| Rule | Scope | Outcomes |
|---|---|---|
| `AUD-001` | Required lot/serial identification per product | `PASS`, `FAIL`, `UNKNOWN`, `NOT_APPLICABLE` |
| `AUD-002` | Confirmed consumption (`U`) vs. effective authorization (`A`) — `delta_auth = max(U - A, 0)` | `PASS`, `FAIL`, `UNKNOWN`, `NOT_APPLICABLE` |
| `AUD-003` | Observed billing (`B`) vs. confirmed consumption (`U`) — `delta_bill = max(B - U, 0)` with explicit decimal potential amount & currency | `PASS`, `FAIL`, `UNKNOWN`, `NOT_APPLICABLE` |
| `AUD-004` | Custody reconciliation — `delta_custody = D - U - R - X - H` | `PASS`, `FAIL`, `UNKNOWN`, `NOT_APPLICABLE` |
| `AUD-005` | Duplicate serialized unit in confirmed consumption/disposal | `PASS`, `FAIL` |
| `AUD-006` | Device expiration at occurrence date (`occurred_at > expiry_date`) | `PASS`, `FAIL`, `UNKNOWN` |
| `AUD-007` | Required documentary evidence linked to the case | `PASS`, `FAIL`, `UNKNOWN`, `NOT_APPLICABLE` |
| `AUD-008` | Source version conflicts & unmapped product references | `PASS`, `FAIL`, `UNKNOWN` |
| `AUD-009` | Return inspection completeness & direct-to-available violation | `PASS`, `FAIL`, `UNKNOWN`, `NOT_APPLICABLE` |
| `AUD-010` | Duplicate billing detection via `business_line_key` | `PASS`, `FAIL`, `UNKNOWN` |

The current rule set version is `1.1.0`; runs recorded under `1.0.0` keep their version and results.

`AUD-002` only counts covered authorization lines mapped to a product of the tenant: by `product_template_id`, or by a code equal to a catalog code ignoring case and outer spaces (compared in PHP by `CatalogCodeIndex`, so MySQL and SQLite agree). Lines of the same product add up, and a product absent from the authorization counts as authorized zero. When consumption exceeds the authorized quantity, a line marked as not covered for that product (matched the same way) settles it: the guide refused the product, so no line without a product can cover it. Otherwise each excess is compared on its own with the total of the covered lines without a product:

| Consumption of the product | Outcome |
|---|---|
| Within its authorized quantity | `PASS` |
| Above it, with a not-covered line for the product, whatever the unit of any line without a product | `FAIL` |
| Excess fits in the unmapped total, same unit | `UNKNOWN`, with those lines in `missing_inputs` |
| Excess above that total, or no covered line without a product | `FAIL` |
| Units differ, so the excess cannot be compared | `UNKNOWN` |

Each snapshot line records `mapped` and `catalog_code`. Both are derived from the catalog, so they stay out of the finding fingerprint and do not reopen accepted exceptions of other rules (`UnmappedAuthorizationAuditTest`).

Since billing keeps a single confirmed revision per surgery and document, the `AUD-008` `FAIL` for conflicting confirmed versions can only come from records written before that guarantee. The rule itself is unchanged.

- **Non-destructive & reproducible**: audit runs never modify operational tables and never label discrepancies as fraud. Re-running with identical inputs produces identical fingerprints without creating duplicate `Finding` records.
- **Strict decimal money math**: billing totals and divergence amounts use `BCMath` string arithmetic (`scale = 4`) with explicit ISO-4217 currency codes; currencies are never mixed.

### Persistence-Layer Integrity & Evidence Protection
- **SQL triggers (MySQL 8.0 and SQLite)**: database triggers enforce `BEFORE UPDATE` and `BEFORE DELETE` rejections on `custody_events`, `movement_lines`, `audit_logs`, `security_audit_events`, and `finding_review_decisions`, plus `quantity >= 0` guards on `balance_projections`, protecting integrity even if Eloquent models are bypassed.
- **Private evidence storage**: uploaded documents are stored privately outside `public/` under generated UUID keys, validated against an extension/MIME allowlist and executable-content checks, hashed with server-side SHA-256 on write, and re-verified on every download.
- **Hash-chained security audit**: `security_audit_events` maintains a per-tenant, per-stream sequential SHA-256 hash chain (`previous_hash` → `event_hash`) with `lockForUpdate()` on the stream head and a `verifyStream()` verifier that detects mid-chain tampering, deletions, or sequence gaps.

> [!IMPORTANT]
> **Integrity Boundaries (Not Absolute Immutability / Not Blockchain):** Application guards, SQL triggers, and local hash chains detect accidental or application-level tampering and mid-stream edits, but they **cannot** prevent final truncation or full-table rewrites by an attacker holding database `root`/`SUPER` privileges who drops triggers and rewrites the entire table. External checkpoint anchoring is scoped as a future phase (`P1-05`).

---

## 8. Security and Multi-Tenant Architecture

- **Tenant isolation (`BR-001`)**: `BelongsToTenant` applies a global Eloquent scope to all tenant-owned models and always derives `tenant_id` from the authenticated user on creation, rejecting client-side tenant spoofing. Cross-tenant ID lookups return `404` without leaking record existence.
- **Cross-cutting isolation**:
  - **Web & API**: session auth (Laravel Breeze) + token auth (Laravel Sanctum `^4.5` on `/api/*`).
  - **Cache**: dashboard KPI cache keys are partitioned by tenant (`dashboard.kpis.tenant.{id}`).
  - **Async queues & CLI**: `RecordLifecycleEventListener` resolves `tenant_id` from the persisted entity, and `materials:check-expirations` iterates active tenants explicitly.
- **RBAC**: `RequireRole` enforces profile boundaries (`admin`, `instrumentator`, `auditor`) so operational staff cannot access audit/divergence panels and read-only auditors cannot mutate surgical/stock records. `GET /api/divergences` requires `admin` or `auditor`, like the `/divergences` screen.
- **Privacy & PHI minimization**: `SecurityAuditService` replaces a fixed list of patient/clinical keys with `[REDACTED]` before writing security logs; demo scenarios use pseudonymized references (`P-DEMO-001`).

---

## 9. System Architecture

OrtoTraceability is structured as a **modular monolith** in Laravel 12, organized across 13 bounded contexts under `app/Modules/` (`Audit`, `AuditEngine`, `Authorization`, `Billing`, `Evidence`, `Identity`, `Import`, `Kit`, `Material`, `Stock`, `Surgery`, `Traceability`, `Validation`):

```mermaid
flowchart LR
    UI["Web UI (Blade + Tailwind + Alpine.js + PT/EN + Dark Mode)"] --> Auth["Auth / Sanctum / RBAC / Tenant Scope"]
    API["REST API (/api/*)"] --> Auth
    Auth --> CaseMod["Surgery, Kits & Authorization (Versioned)"]
    Auth --> TraceMod["Traceability (Ledger + Projections + Explorer)"]
    Auth --> EvidMod["Evidence & Security Audit (SHA-256 + Hash Chain)"]
    Auth --> BillMod["Billing Observations (BCMath + Currency)"]
    Auth --> ImpMod["CSV Staging Import (Preview + Idempotent Commit)"]
    CaseMod --> Engine["Deterministic Audit Engine (AUD-001..010) & Findings Review"]
    TraceMod --> Engine
    EvidMod --> Engine
    BillMod --> Engine
    ImpMod --> CaseMod
    ImpMod --> BillMod
    Engine --> Export["Metrics Dashboard & Safe CSV Export"]
    CaseMod --> DB[("MySQL 8.0 / SQLite (Tests)")]
    TraceMod --> DB
    EvidMod --> DB
    BillMod --> DB
    ImpMod --> DB
    Engine --> DB
    EvidMod --> PrivDisk["Private Local Storage"]
    Auth --> Redis["Redis 7 (Queues + Cache + Sessions)"]
    CaseMod --> Reverb["Laravel Reverb (OR Real-Time Display)"]
```

---

## 10. Technology Stack

| Layer | Technology (Verified in Repository) |
|---|---|
| **Backend** | PHP `8.4+` (Docker) / `8.5` (host), Laravel Framework `^12.0` |
| **Relational Database** | MySQL `8.0` (development & dedicated `mysql_test` instance in `tmpfs`); SQLite `:memory:` for fast unit/feature runs |
| **Cache, Sessions & Queues** | Redis `7-alpine`, Predis `^3.4`; Laravel Horizon `^5.46` is installed, while the Compose worker runs `queue:work` |
| **Authentication & API** | Laravel Breeze `^2.3`, Laravel Sanctum `^4.5` |
| **Real-Time Broadcasting** | Laravel Reverb `^1.10`, Laravel Echo, Pusher.js |
| **Frontend** | Blade Templates, Tailwind CSS, Alpine.js, Vite `7.3.2` |
| **Testing & Code Style** | PHPUnit `11.5.55`, Laravel Pint `^1.24` |
| **Containerization** | Docker & Docker Compose (`app`, `queue`, `reverb`, `mysql`, `mysql_test`, `redis`) |

---

## 11. Domain Model

```mermaid
erDiagram
    TENANT ||--o{ ORGANIZATION : owns
    TENANT ||--o{ PRODUCT_TEMPLATE : owns
    TENANT ||--o{ SURGERY : owns
    ORGANIZATION ||--o{ LOCATION : operates
    PRODUCT_TEMPLATE ||--o{ DEVICE_LOT : "identified by"
    DEVICE_LOT ||--o{ SERIALIZED_UNIT : contains
    SURGERY ||--o{ AUTHORIZATION : "versioned revisions"
    AUTHORIZATION ||--o{ AUTHORIZATION_ITEM : lists
    SURGERY ||--o{ CUSTODY_EVENT : "tracks movements"
    CUSTODY_EVENT ||--o{ MOVEMENT_LINE : contains
    LOCATION ||--o{ BALANCE_PROJECTION : holds
    DEVICE_LOT ||--o{ BALANCE_PROJECTION : projected
    SURGERY ||--o{ BILLING_OBSERVATION : "observed billing"
    BILLING_OBSERVATION ||--o{ BILLING_OBSERVATION_LINE : contains
    EVIDENCE_OBJECT ||--o{ EVIDENCE_LINK : "supports entities"
    SURGERY ||--o{ AUDIT_RUN : "evaluated by"
    AUDIT_RUN ||--o{ FINDING_OCCURRENCE : produces
    FINDING ||--o{ FINDING_OCCURRENCE : groups
    FINDING ||--o{ FINDING_RESOLUTION : "reviewed via"
    FINDING_RESOLUTION ||--o{ REVIEW_DECISION : "decided by"
    TENANT ||--o{ IMPORT_BATCH : stages
    IMPORT_BATCH ||--o{ SOURCE_RECORD : validates
```

- **Catalog & Stock (`ProductTemplate`, `StockItem`, `KitTemplate`, `SurgeryKit`)**: defines available catalog items, physical shelf stock, and surgical kit checklists by criticality (`essencial`, `sobressalente`, `condicional`).
- **Custody Ledger (`Organization`, `Location`, `DeviceLot`, `SerializedUnit`, `CustodyEvent`, `MovementLine`, `BalanceProjection`, `IdempotencyRecord`)**: tracks exact movement history and derived bucket balances.
- **Case Governance & Audit (`Surgery`, `Authorization`, `BillingObservation`, `EvidenceObject`, `AuditRun`, `Finding`, `FindingOccurrence`, `FindingResolution`, `ReviewDecision`)**: ties documents, evidence, deterministic audit results, and segregated human review decisions to each surgical procedure.
- **Staged Ingestion (`ImportBatch`, `SourceRecord`)**: isolates external CSV uploads in private staging with row-level validation before idempotent commit.

---

## 12. Demonstration Scenario

The official acceptance seeder ([`AcceptanceDemoSeeder.php`](../database/seeders/AcceptanceDemoSeeder.php)) and end-to-end validation suites ([`DeterministicAuditEngineIntegratedTest.php`](../tests/Feature/DeterministicAuditEngineIntegratedTest.php), [`AcceptanceDemoE2ETest.php`](../tests/Feature/AcceptanceDemoE2ETest.php)) execute the complete synthetic scenario (`OT-DEMO-001`, pseudonymized patient `P-DEMO-001`, currency `BRL`, expiry `2030-01-01`):

| Step | `PLATE` (Lot `P001`, BRL 1,200.00) | `SCREW` (Lot `S001`, BRL 350.00) | Operational Result |
|---|---:|---:|---|
| 1. Warehouse Receipt | 1 | 20 | `warehouse/available`: `1` PLATE, `20` SCREW |
| 2. Authorization v1 (Confirmed) | 1 | 6 | Effective snapshot authorization |
| 3. Dispatch & Hospital Receipt | 1 | 10 | `hospital_case/case_custody`: `1` PLATE, `10` SCREW |
| 4. Confirmed Consumption | 1 | 7 | `consumed`: `1` PLATE, `7` SCREW |
| 5. Return & Approved Inspection | 0 | 3 | `warehouse/available` returns to `13` SCREW (`0` PLATE) |
| 6. Observed Billing v1 | 1 | 10 | Observed billing exceeds consumption by `+3` SCREW |
| 7. Evidence Linked | — | — | Private consumption sheet hashed with SHA-256 |
| 8. **Audit Run 1** | `PASS` | `FAIL` | `AUD-002 FAIL` (`+1` SCREW over auth), `AUD-003 FAIL` (`+3` SCREW, potential `BRL 1,050.00`), `AUD-004 PASS` (`10 - 7 - 3 = 0`), `AUD-007 PASS`, `AUD-009 PASS` |
| 9. **Correction v2 & Re-Audit (Run 2)** | 1 | 7 (Auth v2 & Billing v2) | `overall_outcome = PASS`; Run 1 `FAIL` history preserved intact |

Additional verified scenarios in the same suite cover **missing/incomplete data (`UNKNOWN`)**, **explicitly non-applicable policies (`NOT_APPLICABLE`)**, **unmapped SKUs (`AUD-008 UNKNOWN`)**, and **duplicate billing keys (`AUD-010 FAIL`)**.

---

## 13. Getting Started

### Option 1: Docker Compose (Recommended)
Start the full stack (`app`, `queue`, `reverb`, `mysql`, `redis`) with automatic migrations and synthetic demo seeding:

```bash
docker compose up -d --build
```

Access the web application at `http://localhost:8000` (WebSockets at `ws://localhost:8080`).

The first start seeds the demo data, including the official acceptance scenario (`OT-DEMO-001`: custody ledger, authorization v1, evidence SHA-256, billing v1 and Audit Run 1) and a second tenant used to check isolation.

**Synthetic local demo accounts** (password `password`; there is no public sign-up):

| Account | Role | Tenant |
|---|---|---|
| `admin@demo.com` | Admin | A |
| `instrumentador@demo.com` | Instrumentator | A |
| `auditor@demo.com` | Auditor | A |
| `admin.b@demo.com` | Admin | B |

**Deactivating accounts.** Users are never deleted, because custody and security events point to them. A deactivated account cannot log in, loses its sessions and API tokens, and can be reactivated. The last active admin of a tenant cannot be deactivated:

```bash
docker compose exec app php artisan user:deactivate someone@demo.com
docker compose exec app php artisan user:activate someone@demo.com
```

**Resetting the local demo database.** This erases every record in the database. It only runs with `APP_ENV=local` and asks you to type the database name:

```bash
docker compose exec app php artisan demo:reset    # or: composer demo:reset
```

### Option 2: Local Host Development
```bash
composer install
npm install && npm run build
cp .env.example .env
php artisan key:generate
docker compose up -d mysql redis
php artisan migrate --seed
composer dev
```

---

## 14. Testing and Validation

To prevent accidental wipes of the development database (`ortotraceability`), [`tests/TestCase.php`](../tests/TestCase.php) enforces a strict runtime guard allowing tests **only** on `sqlite (:memory:)` or the dedicated disposable MySQL test instance (`127.0.0.1:3307`, database `ortotraceability_test`, user `test_runner`).

Pages are rendered with the Vite build, so run `npm run build` once before the suites.

Current results are in the [CI workflow runs](https://github.com/Gabrielz11/OrtoTraceability/actions/workflows/ci.yml), which execute the SQLite suite, the MySQL suite and the browser test.

### Fast Suite (SQLite In-Memory)
```bash
php artisan test
```
The concurrency tests require MySQL and are skipped here.

### Full Suite Including Real Concurrency (`AT-05`) on Dedicated MySQL 8.0
Start the isolated `mysql_test` container (`tmpfs`, no access to development data) and run PHPUnit with `phpunit.mysql.xml`:

```bash
docker compose up -d --wait mysql_test
php vendor/phpunit/phpunit/phpunit -c phpunit.mysql.xml
```

### Browser Smoke Test
Uses its own disposable SQLite database and checks the kiosk and the main layout in Chromium:

```bash
npx playwright install chromium   # once
npm run build && npm run test:browser
```

---

## 15. Project Status and Roadmap

Detailed execution logs and gap matrices are maintained in local workspace documentation (excluded from public commits via `.gitignore`). The summary below reflects the verified repository state:

### Phase P0 — Local Demonstrable MVP
- [x] `P0-00` — Repository audit, baseline, and gap matrix (**Gate G0**)
- [x] `P0-01` — Multi-tenant isolation, RBAC, and Laravel Sanctum API authentication
- [x] `P0-02` — Organizations, locations, lots, and serialized units
- [x] `P0-03` — Append-only custody ledger, balance projections, idempotency, SQL triggers, and real MySQL concurrency (`AT-05`) (**Gate G1**)
- [x] `P0-04` — Versioned authorizations and explicit `UNKNOWN` / `NOT_APPLICABLE` semantics
- [x] `P0-05` — Dispatch, partial/full hospital receipt, and custody-bounded consumption (implemented at service level; not yet available in the UI)
- [x] `P0-06` — Returns, inspection, quarantine, post-dispatch cancellation, and compensating reversals (implemented at service level; not yet available in the UI)
- [x] `P0-07` — Private evidence storage (SHA-256) and hash-chained security audit trail
- [x] `P0-08` — Observed/simulated billing revisions with `BCMath` decimals and explicit currencies
- [x] `P0-09` — Deterministic audit engine (`AUD-001`–`AUD-010`) and integrated validation
- [x] `P0-10` — Findings center, human review with author ≠ reviewer segregation, and reopening
- [x] `P0-11` — Traceability Explorer UI (direct and reverse lot/serial lookup)
- [x] `P0-12` — Staged CSV import pipeline with preview and idempotent commit
- [x] `P0-13` — Consolidated audit metrics dashboard (`FAIL` vs `UNKNOWN`), CSV-injection-safe report export, dark mode, and `PT/EN` i18n
- [x] `P0-14` — Official acceptance demo seeder (`OT-DEMO-001`), full E2E suite (`AT-30`), and Gate G3 completion (**Gate G3**)

### Future Phases (`P1` / `P2`)
- **P1**: Recall/quarantine impact reporting, consignment & reusable instrument tracking, pilot integration adapters, explicit multi-organization sharing, external hash-chain checkpoint anchoring, and operational security gates.
- **P2**: Jurisdiction-validated interoperability adapters, cloud production architecture, and human-reviewed assistive analytics.

---

## 16. References

The following official regulatory and standards portals are referenced strictly as technical investigation resources for medical device identification and healthcare data governance (this project does not claim certification or compliance with any of these frameworks):

- **FDA — Unique Device Identification System (UDI System)**: https://www.fda.gov/medical-devices/device-advice-comprehensive-regulatory-assistance/unique-device-identification-system-udi-system
- **AccessGUDID (FDA / NLM Public Device Database)**: https://accessgudid.nlm.nih.gov/
- **GS1 Healthcare — Unique Device Identification (UDI)**: https://www.gs1.org/industries/healthcare/udi
- **ANVISA (Brazilian Health Regulatory Agency)**: https://www.gov.br/anvisa/
- **HHS — HIPAA for Professionals**: https://www.hhs.gov/hipaa/index.html
- **Brazil LGPD (Law No. 13.709/2018)**: https://www.planalto.gov.br/ccivil_03/_ato2015-2018/2018/lei/l13709compilado.htm

### Project Architecture Documentation
- **AWS Cloud & Solutions Architecture Portfolio (`Proposed`)**: [aws/README.md](aws/README.md)
