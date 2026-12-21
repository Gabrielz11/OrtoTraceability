# 03 — Databases & Caching (RDS MySQL 8.0 & ElastiCache)

> **Status:** `Proposed`

---

## 1. Current Local State (As-Is)

OrtoTraceability relies heavily on **MySQL 8.0 (InnoDB)** invariants verified in both SQLite (`:memory:`) and a dedicated MySQL 8.0 test container (`mysql_test`, port `3307`):
- **Deterministic row-level locking (`SELECT ... FOR UPDATE`)** in `CustodyLedgerService` to prevent negative inventory balances and race conditions (`AT-05`).
- **Database-level append-only triggers (`BEFORE UPDATE`, `BEFORE DELETE`)** on `custody_events`, `movement_lines`, `audit_logs`, and `security_audit_events`, plus `CHECK (quantity >= 0)` on `balance_projections`.
- **Fixed-precision monetary columns (`DECIMAL(18,4)`)** in `billing_observations` / `billing_observation_lines` (processed via `BCMath`, zero floating-point arithmetic).
- **Redis 7** (`predis/predis`) handling sessions (`SESSION_DRIVER=redis`), tenant-scoped cache (`CACHE_STORE=redis`), background queues (`QUEUE_CONNECTION=redis`), and Reverb pub/sub.

---

## 2. Proposed AWS Architecture (To-Be)

### Relational Database: Amazon RDS for MySQL 8.0
- **Engine:** MySQL 8.0 Community Edition on InnoDB—100% compatible with existing migrations, triggers, constraints, and `AT-05` concurrency guarantees.
- **Custom DB Parameter Group (Required):**
  Because RDS enables automated backups (which activates binary logging), creating SQL append-only triggers without `SUPER` privileges requires:
  ```text
  log_bin_trust_function_creators = 1
  require_secure_transport        = ON
  ```
  *(Already validated locally in `docker-compose.yml` on `mysql_test`.)*
- **High Availability & Recovery:**
  - **Low-Cost Lab:** Single-AZ `db.t4g.micro` (Free Tier eligible when applicable), encrypted with KMS, automated backups retained for 1–7 days.
  - **Production Reference:** **Multi-AZ DB Instance** with synchronous standby replication, automatic failover, KMS encryption, Enhanced Monitoring, Performance Insights, and Point-in-Time Recovery (PITR) up to 35 days.
- **Database Users (Least Privilege):** Separate the runtime application user (no `DROP`/`ALTER` DDL privileges) from the migration user used only by the `migrate` ECS task.

### In-Memory Store: Amazon ElastiCache (Valkey / Redis OSS)
- **Engine:** **Valkey** (AWS's open-source Redis-compatible engine with lower pricing) or **Redis 7**, fully compatible with Laravel's `predis` client.
- **Responsibilities:**
  - Stateless web sessions across multiple `web` tasks.
  - Tenant-prefixed dashboard and lookup caches (preserving tenant isolation).
  - Queue backend (or paired with SQS if decoupled later; see `05-messaging-and-realtime.md`).
  - Reverb pub/sub coordination.
- **Security:** Deployed in isolated data subnets with **encryption in transit (TLS)**, **encryption at rest**, and `AUTH` token stored in Secrets Manager.

---

## 3. Alternatives & Trade-offs

| Layer | Chosen Option | Alternative(s) | Trade-off Summary |
| :--- | :--- | :--- | :--- |
| **Primary Database** | **Amazon RDS for MySQL 8.0** | Amazon Aurora MySQL | Aurora offers faster storage scaling and sub-minute read-replica lag, but has a higher baseline minimum cost and no `t4g.micro` free-tier profile. RDS MySQL 8.0 is the optimal balance for current scale and preserves exact MySQL 8.0 semantics. |
| **Primary Database (Lab)** | **RDS `db.t4g.micro` Single-AZ** | Self-managed MySQL on EC2 | Self-managed MySQL on EC2 is slightly cheaper on a single box, but loses automated PITR, managed patching, and realistic RDS parameter-group practice. |
| **NoSQL?** | **Not Used** | Amazon DynamoDB | OrtoTraceability requires ACID multi-table transactions (custody event + movement lines + balance projection + audit log) and relational joins across authorizations, surgeries, and billing lines. DynamoDB would add complexity without solving a real bottleneck here. |
| **Cache / Session Engine** | **ElastiCache (Valkey / Redis)** | DynamoDB Sessions + Database Cache | ElastiCache matches the existing `docker-compose.yml` stack with zero code changes and supports Laravel Reverb pub/sub natively. *(In an ultra-low-cost single-EC2 lab, Redis can temporarily run as a local container before graduating to ElastiCache.)* |

---

## 4. Official AWS References

- [Amazon RDS for MySQL User Guide](https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/CHAP_MySQL.html)
- [Working with DB Parameter Groups in Amazon RDS](https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/USER_WorkingWithParamGroups.html)
- [Multi-AZ DB Instance Deployments for Amazon RDS](https://docs.aws.amazon.com/AmazonRDS/latest/Concepts/Concepts.MultiAZSingleStandby.html)
- [Amazon ElastiCache for Valkey / Redis OSS](https://docs.aws.amazon.com/AmazonElastiCache/latest/dg/WhatIs.html)
