# OrtoTraceability — AWS Cloud & Solutions Architecture

> **Status:** `Proposed` (Reference Architecture & Study Portfolio)  
> **Important:** No AWS infrastructure is provisioned, no cloud costs are being incurred, and the application is currently operated locally with synthetic data only.

This directory documents how **OrtoTraceability**—a medical device traceability, chain-of-custody, evidence management, and deterministic operational audit platform—maps from its current local Docker Compose stack to **Amazon Web Services (AWS)**.

It serves two complementary purposes:
1. **Solutions Architecture Portfolio:** Connecting AWS architectural patterns, trade-offs, and the Well-Architected Framework to concrete engineering problems in a real Laravel 12 + MySQL 8.0 + Redis 7 + Reverb codebase.
2. **Incremental Learning Lab:** Providing a structured, domain-by-domain baseline that evolves as individual components are tested in low-cost lab environments and progressively promoted in maturity.

---

## Maturity Classification Legend

Every architectural decision across this directory is explicitly tagged to prevent overstating readiness:

| Status | Meaning |
| :--- | :--- |
| **`Proposed`** | Designed and documented against the real codebase, with trade-offs and official AWS references; not yet provisioned. |
| **`Lab-Validated`** | Provisioned and verified in an isolated, low-cost AWS sandbox/learning account with synthetic data, then torn down. |
| **`Implemented`** | Codebase adjustments and reproducible Infrastructure-as-Code (IaC) are committed and verified in CI/CD. |

---

## Current Local Stack (As-Is) vs. Target AWS Architecture (To-Be)

### As-Is (Local Docker Compose)
The repository currently runs via `docker-compose.yml` with:
- `app`: Laravel 12 / PHP 8.4 (`php artisan serve :8000`, healthcheck at `GET /up`)
- `queue`: Laravel background worker (`php artisan queue:work`)
- `reverb`: Laravel Reverb WebSocket server (`:8080`)
- `mysql`: MySQL 8.0 (`:3306`) with InnoDB row locks (`SELECT ... FOR UPDATE`), `DECIMAL(18,4)` monetary columns, and SQL `BEFORE UPDATE` / `BEFORE DELETE` append-only triggers
- `mysql_test`: Isolated `tmpfs` MySQL 8.0 (`127.0.0.1:3307`) with `--log-bin-trust-function-creators=1` for concurrency tests (`AT-05`)
- `redis`: Redis 7 (`:6379`) powering sessions, tenant-scoped cache, queues, and broadcast
- Local private filesystem (`storage/app/private`) for `evidence_objects` (`P0-07`, SHA-256 verified server-side)

### High-Level Target Architecture (To-Be — `Proposed`)

```mermaid
flowchart TB
    Client["Browser / API Client"]

    subgraph Edge["AWS Edge"]
        R53["Amazon Route 53"]
        WAF["AWS WAF (Optional)"]
        ACM["AWS Certificate Manager (TLS)"]
    end

    subgraph VPC["Amazon VPC (Multi-AZ Reference)"]
        subgraph Public["Public Subnets"]
            ALB["Application Load Balancer<br/>HTTPS :443 / WSS :443"]
            NAT["NAT Gateway (Optional / Cost Trade-off)"]
        end

        subgraph PrivateApp["Private Application Subnets"]
            Web["ECS Fargate: web<br/>Nginx + PHP-FPM 8.4"]
            Worker["ECS Fargate: worker<br/>php artisan queue:work"]
            Reverb["ECS Fargate: reverb<br/>Laravel Reverb :8080"]
            Migrate["ECS One-Off Task: migrate<br/>php artisan migrate --force"]
        end

        subgraph PrivateData["Isolated Data Subnets"]
            RDS[("Amazon RDS for MySQL 8.0<br/>InnoDB + Append-Only Triggers")]
            Redis[("Amazon ElastiCache<br/>Valkey / Redis 7")]
        end

        VPCE_S3["VPC Gateway Endpoint (S3)"]
    end

    subgraph AWSManaged["AWS Managed Services"]
        S3[("Amazon S3 Private Bucket<br/>Evidence + SSE-KMS + Object Lock")]
        SM["Secrets Manager / SSM Parameter Store"]
        KMS["AWS KMS"]
        CW["Amazon CloudWatch"]
        ECR["Amazon ECR"]
    end

    Client -->|"HTTPS / WSS"| R53 --> WAF --> ALB
    ACM -.-> ALB
    ALB -->|"HTTP"| Web
    ALB -->|"WebSocket"| Reverb

    Web -->|"MySQL TLS :3306"| RDS
    Worker -->|"MySQL TLS :3306"| RDS
    Migrate -->|"MySQL TLS :3306"| RDS

    Web -->|"Redis TLS :6379"| Redis
    Worker -->|"Redis TLS :6379"| Redis
    Reverb -->|"Redis Pub/Sub :6379"| Redis

    Web -->|"Private S3 API"| VPCE_S3 --> S3
    PrivateApp -.-> SM
    PrivateApp -.-> CW
    PrivateApp -.-> ECR
    KMS -.-> RDS
    KMS -.-> S3
```

---

## Domain Index

| # | Document | AWS Knowledge Domain | Current Status |
| :--- | :--- | :--- | :--- |
| 01 | [01-networking-and-vpc.md](./01-networking-and-vpc.md) | Networking & Content Delivery (VPC, Subnets, ALB, Route 53, Endpoints) | `Proposed` |
| 02 | [02-compute-and-containers.md](./02-compute-and-containers.md) | Compute & Containers (EC2 vs. ECS Fargate vs. App Runner, Migration Tasks) | `Proposed` |
| 03 | [03-databases-and-caching.md](./03-databases-and-caching.md) | Databases & Caching (RDS MySQL 8.0, Parameter Groups, ElastiCache) | `Proposed` |
| 04 | [04-storage-and-evidence.md](./04-storage-and-evidence.md) | Storage & Data Integrity (S3 Private, SSE-KMS, Object Lock, Lifecycle) | `Proposed` |
| 05 | [05-messaging-and-realtime.md](./05-messaging-and-realtime.md) | Application Integration & Realtime (Reverb, Redis Queues vs. SQS, EventBridge) | `Proposed` |
| 06 | [06-security-iam-and-compliance.md](./06-security-iam-and-compliance.md) | Security, Identity & Compliance (IAM Roles, SGs, Secrets, KMS, Boundaries) | `Proposed` |
| 07 | [07-observability-and-cicd.md](./07-observability-and-cicd.md) | Observability & DevOps (CloudWatch, CI/CD with MySQL `AT-05`, ECR, Rollouts) | `Proposed` |
| 08 | [08-cost-optimization-and-well-architected.md](./08-cost-optimization-and-well-architected.md) | Cost Optimization & Well-Architected (Low-Cost Lab Tier vs. Production Tier) | `Proposed` |
| 09 | [09-cloud-readiness-roadmap.md](./09-cloud-readiness-roadmap.md) | Codebase Readiness Checklist & Incremental Lab Progression | `Proposed` |

---

## Guiding Principles

- **Cloud-Agnostic Domain Logic:** Application services (`CustodyLedgerService`, `AuthorizationService`, `EvidenceService`, `DeterministicAuditEngineService`) remain decoupled from AWS-specific SDKs, relying on standard Laravel drivers (`mysql`, `redis`, `s3`) and environment configuration.
- **Honest Compliance Boundaries:** AWS managed services strengthen encryption, availability, and access control, but **do not automatically confer LGPD, HIPAA, ANVISA, or FDA compliance**.
- **Cost-Conscious Learning First:** Every domain document distinguishes between a **Low-Cost Lab/Learning configuration** and a **Production Multi-AZ Reference configuration**.

---

## Official AWS References

- [AWS Well-Architected Framework](https://docs.aws.amazon.com/wellarchitected/latest/framework/welcome.html)
- [AWS Architecture Center](https://aws.amazon.com/architecture/)
- [AWS Shared Responsibility Model](https://aws.amazon.com/compliance/shared-responsibility-model/)
