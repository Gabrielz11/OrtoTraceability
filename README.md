<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="public/images/brand/logo-dark.svg">
    <img alt="OrtoTraceability" src="public/images/brand/logo-transparent.svg" width="340">
  </picture>
</p>

# OrtoTraceability

A Laravel application that records the chain of custody of surgical devices in an append-only ledger and reconciles authorization, consumption and billing for each surgical case.

[![CI](https://github.com/Gabrielz11/OrtoTraceability/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Gabrielz11/OrtoTraceability/actions/workflows/ci.yml)
![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![Laravel 12](https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white)
![MySQL 8.0](https://img.shields.io/badge/MySQL-8.0-4479A1?logo=mysql&logoColor=white)

It runs on synthetic data only and is not in production. The technical detail behind this page is in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## The problem

For an implantable device, four facts are usually recorded in four places: what was **authorized** for a surgery, where the device **physically went**, what was **consumed**, and what was **billed**.

When those records are separate and editable:

- nobody can show whether an unused item came back, was inspected, was quarantined or was lost;
- a correction overwrites the previous value, and the history needed to trace a lot or serial number disappears;
- comparing the four is manual work, and missing data is easily read as zero.

For medical devices that means a lot or serial number cannot be followed reliably from the warehouse to the case where it was used.

## What it does today

| Capability | State |
|---|---|
| Surgeries, stock, surgical kits, signed-URL kiosk display | Available in the UI |
| Billing records, evidence files and deterministic audit per surgery | Available in the UI |
| Review of audit findings, lot/serial explorer, CSV import and export, dashboard | Available in the UI |
| Authorizations | Draft entry in the UI; confirmation and revisions at service level only |
| Custody ledger: receipt, dispatch, hospital receipt, consumption, return, inspection, reversal | Service level only (the explorer reads it) |
| Organizations, locations, lots and serialized units | Service level only |
| Stock intake and kits writing to the custody ledger; custody screen per surgery | Planned |

The stock and kit screens still use their own records and do not feed the ledger.

## Engineering decisions

### 1. Append-only ledger with derived balances
- **Context:** the question is not only how many units exist, but how they got there.
- **Choice:** each movement inserts an event and its lines; [balances are a projection](app/Modules/Traceability/Application/Services/ProjectionRebuilder.php) that can be rebuilt from them. SQL triggers reject `UPDATE` and `DELETE` on the ledger.
- **Rejected:** editable balance columns with a separate history log, which can drift from each other.
- **Cost:** a mistake needs a compensating reversal event, and schema changes to the projections need a rebuild migration.

### 2. Custody belongs to one surgery
- **Context:** two surgeries can hold the same lot at the same hospital.
- **Choice:** in transit, case custody, inspection, consumed and discarded balances are [keyed by surgery](app/Modules/Traceability/Domain/Models/BalanceProjection.php).
- **Rejected:** one balance per location and state, which lets one case consume another's material.
- **Cost:** more balance rows, and every case movement must name its surgery.

### 3. Idempotency before validation
- **Context:** a client that lost the response sends the same command again, after the lot or surgery may have changed.
- **Choice:** the [idempotency key and request hash](app/Modules/Traceability/Application/Services/CustodyLedgerService.php) are claimed first; a replay returns the original events.
- **Rejected:** validating first, which answers a successful command with an error on retry.
- **Cost:** one extra row per keyed operation; the same key with different content is refused.

### 4. One fixed lock order
- **Context:** concurrent movements touch overlapping balances, lots and serials.
- **Choice:** tenant, idempotency record, reversed event, surgery, lots, serials, then balances sorted by key.
- **Rejected:** locking in request-line order and relying on deadlock retries.
- **Cost:** every movement takes a shared tenant lock, so a balance rebuild blocks them all; automatic retry only applies to the outermost transaction.

### 5. `UNKNOWN` is not `FAIL`
- **Context:** an audit often lacks a confirmed authorization or complete data.
- **Choice:** [rules return](app/Modules/AuditEngine/Application/Services/DeterministicAuditEngineService.php) `PASS`, `FAIL`, `UNKNOWN` or `NOT_APPLICABLE`, over a hashed snapshot and an explicit reference time.
- **Rejected:** treating missing values as zero, or as a failure.
- **Cost:** reports and screens must handle four outcomes, and some cases stay undecided.

### 6. Tenant scope from the authenticated user
- **Context:** several organizations share one database.
- **Choice:** a [global scope](app/Traits/BelongsToTenant.php) filters reads and sets `tenant_id` on creation from the user, never from input.
- **Rejected:** a database per tenant.
- **Cost:** commands and queued jobs have no user and must scope explicitly; product codes are still unique across tenants.

### 7. The author of a resolution cannot approve it
- **Context:** an exception to an audit finding is a judgement someone has to answer for.
- **Choice:** the [review service](app/Modules/AuditEngine/Application/Services/FindingReviewService.php) refuses self-review, even for admins, and decisions are append-only.
- **Rejected:** a role check alone.
- **Cost:** closing a finding takes two users.

## Reliability evidence

Tests named `MySql…` start several processes against a disposable MySQL 8.0 instance.

| Failure mode | Safeguard | Test |
|---|---|---|
| Retry duplicates a movement | Key claimed before validation | [LedgerIdempotencyTest](tests/Feature/LedgerIdempotencyTest.php) |
| Same key sent concurrently | Unique index and locking read | [MySqlLedgerConcurrencyTest](tests/Feature/MySqlLedgerConcurrencyTest.php) |
| Concurrent dispatches oversell | Balance row locks | [MySqlConcurrencyTest](tests/Feature/MySqlConcurrencyTest.php) |
| Deadlock between multi-line movements | Sorted lock order | [MySqlLedgerConcurrencyTest](tests/Feature/MySqlLedgerConcurrencyTest.php) |
| An event is reversed twice | Lock on the original event | [MySqlLedgerConcurrencyTest](tests/Feature/MySqlLedgerConcurrencyTest.php) |
| A case consumes another case's material | Balances keyed by surgery | [CaseScopedCustodyTest](tests/Feature/CaseScopedCustodyTest.php) |
| A serialized unit is consumed twice | Unit lock and status check | [CaseCustodyAndReversalTest](tests/Feature/CaseCustodyAndReversalTest.php) |
| Failure halfway through a movement | Event, balance and serial status in one transaction | [ConsumptionOutcomeTest](tests/Feature/ConsumptionOutcomeTest.php) |
| Blocked or expired lot is used silently | Justification and lot snapshot required | [LotExceptionConsumptionTest](tests/Feature/LotExceptionConsumptionTest.php) |
| Raw SQL rewrites history | Database triggers | [PersistenceAndConcurrencyTest](tests/Feature/PersistenceAndConcurrencyTest.php) |
| Balances in an old format | Rebuild from events | [RebuildProjectionsTest](tests/Feature/RebuildProjectionsTest.php) |
| A surgery or user with history is deleted | Deletion refused; accounts are deactivated | [SurgeryDeletionGuardTest](tests/Feature/SurgeryDeletionGuardTest.php), [UserDeactivationTest](tests/Feature/UserDeactivationTest.php) |
| One tenant reads another's records | Global scope | [TenantIsolationTest](tests/Feature/TenantIsolationTest.php) |
| Security log entry is altered or removed | Hash chain verification | [EvidenceAndSecurityAuditTest](tests/Feature/EvidenceAndSecurityAuditTest.php) |

## Architecture

A modular monolith: the domain modules live in [`app/Modules`](app/Modules).

```mermaid
flowchart LR
    Client["Web UI and REST API"] --> Guard["Authentication, roles, tenant scope"]
    Guard --> Cases["Surgery, authorization, billing, evidence"]
    Guard --> Ledger["Custody ledger and balances"]
    Cases --> Audit["Deterministic audit and findings review"]
    Ledger --> Audit
    Cases --> DB[("MySQL 8.0")]
    Ledger --> DB
    Audit --> DB
```

Redis holds cache, sessions and queues; Laravel Reverb feeds the kiosk display.

## Walkthrough: case OT-DEMO-001

The [demo seeder](database/seeders/AcceptanceDemoSeeder.php) receives 1 plate and 20 screws, authorizes 1 and 6, sends 1 and 10 to the hospital, records 1 and 7 as consumed, returns 3 screws through inspection and records a bill for 10 screws. The first audit run fails on two rules: one screw consumed above the authorization (`AUD-002`) and three billed above consumption (`AUD-003`, BRL 1,050.00). In the [acceptance test](tests/Feature/AcceptanceDemoE2ETest.php), corrected revisions make a second run pass while the first remains on record.

![Dashboard with open findings and potential impact by currency](docs/images/dashboard.png)

![Audit result for OT-DEMO-001 with two failed rules](docs/images/audit-result.png)

![Custody timeline of the screw lot in the explorer](docs/images/explorer-timeline.png)

## Run it

With Docker:

```bash
docker compose up -d --build
```

Open `http://localhost:8000`. The first start migrates and seeds the database.

| Account | Role | Tenant |
|---|---|---|
| `admin@demo.com` | Admin | A |
| `instrumentador@demo.com` | Instrumentator | A |
| `auditor@demo.com` | Auditor | A |
| `admin.b@demo.com` | Admin | B |

The password for all of them is `password`. There is no public sign-up.

Tests, with PHP 8.4 or newer:

```bash
composer install && npm install && npm run build
cp .env.example .env && php artisan key:generate
php artisan test                                            # SQLite; MySQL-only tests are skipped
docker compose up -d --wait mysql_test
php vendor/phpunit/phpunit/phpunit -c phpunit.mysql.xml     # full suite
```

## Limitations

- Synthetic data only. Not in production, and no certification or legal compliance is claimed.
- Custody movements have no screen yet.
- The ledger does not check that a lot or serial number belongs to the product on the line, and accepts a second receipt of the same serial.
- `GET /api/surgeries` and `GET /api/surgeries/{id}` return the patient name, the doctor and the case notes by design, to any authenticated user of the surgery's tenant, whatever the role ([resource](app/Http/Resources/SurgeryResource.php)).
- Free text and imported CSV rows are returned as entered, extra columns included: nothing redacts them. The import only trims surrounding spaces and drops a `tenant_id` column ([import service](app/Modules/Import/Application/Services/CsvImportService.php)).
- A kiosk link opens without login for 12 hours and shows the patient's initials, the procedure and the hospital, not the patient's or the doctor's name ([screen](resources/views/display/surgery.blade.php), [test](tests/Feature/DivergenceAndKioskExposureTest.php)).
- The interface is only partly translated to English.
- Triggers cover the ledger, audit logs, security events and review decisions. They do not stop a database administrator from dropping them, truncating a table or editing balances (which can be rebuilt).
- The hash chain covers security events, not custody events. It has no external anchor, so removing the newest entries or rewriting the whole chain goes undetected.

## Author and related publications

Gabriel Vaz Aires: author and maintainer, responsible for the domain model, architecture decisions and review. [LinkedIn](https://linkedin.com/in/gabriel-vaz-aires)

- *Engenharia de Software e Rastreabilidade de Dispositivos Médicos na Gestão da Cadeia de Materiais Cirúrgicos.* RCMOS, 2026. DOI [10.51473/rcmos.v1i1.2026.3044](https://doi.org/10.51473/rcmos.v1i1.2026.3044)
- *Governança Tecnológica e Gestão de Projetos na Implantação de Sistemas de Informação para Saúde.* RCMOS, 2026. DOI [10.51473/rcmos.v1i2.2026.3045](https://doi.org/10.51473/rcmos.v1i2.2026.3045)
