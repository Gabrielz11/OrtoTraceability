# 09 — Cloud Readiness Checklist & Incremental Lab Roadmap

> **Status:** `Proposed`

This document tracks the concrete gap between today's local codebase and AWS readiness, plus a step-by-step lab progression to promote components from `Proposed` → `Lab-Validated` → `Implemented` as AWS skills grow.

---

## 1. Codebase Cloud-Readiness Audit (Based on Actual Files)

### Already Cloud-Ready
- [x] **Healthcheck endpoint:** `GET /up` configured in `bootstrap/app.php`.
- [x] **Stateless session/cache/queue config:** `docker-compose.yml` already uses `SESSION_DRIVER=redis`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`.
- [x] **Separated container roles:** Single Docker image already supports `app`, `queue`, and `reverb` roles (`Dockerfile`, `docker/entrypoint.sh`).
- [x] **S3 filesystem configuration stub:** `config/filesystems.php` already declares the `s3` disk block.
- [x] **Tenant-partitioned evidence keys:** `EvidenceService` stores objects under `evidence/t{tenantId}/{uuid}.{ext}` with server-side SHA-256 verification.
- [x] **RDS-compatible MySQL triggers:** `log_bin_trust_function_creators=1` already verified on `mysql_test` with all append-only triggers.
- [x] **Audit log redaction:** `SecurityAuditService` masks sensitive keys before persisting payloads.
- [x] **Core functional P0 MVP complete (`P0-00` to `P0-14`, Gate G3):** Findings Center with author ≠ reviewer segregation (`P0-10`), Traceability Explorer (`P0-11`), staged CSV import (`P0-12`), persisted metrics dashboard & CSV-injection-safe export (`P0-13`), and official E2E acceptance suite (`AT-30`, `P0-14`) are implemented and verified locally.

### Required Application Adjustments Before First AWS Deployment
- [ ] **Production web server stage in `Dockerfile`:** Replace `php artisan serve` (local dev only) with **Nginx + PHP-FPM 8.4** (or Laravel Octane/FrankenPHP) in a dedicated `production` build target.
- [ ] **Decouple migrations and seeding from container boot:** Remove automatic `db:seed` in production and run `php artisan migrate --force` exclusively via an isolated one-off migration task.
- [ ] **Add Flysystem S3 adapter:** Install `league/flysystem-aws-s3-v3` in `composer.json` (requires maintainer approval before adding a dependency).
- [ ] **Make evidence disk configurable:** Update `app/Modules/Evidence/Application/Services/EvidenceService.php` to read `config('filesystems.evidence_disk', 'local')` instead of hardcoded `Storage::disk('local')`.
- [ ] **Configure `TrustProxies` for ALB:** Ensure Laravel trusts `X-Forwarded-For`, `X-Forwarded-Proto`, and `X-Forwarded-Port` from the ALB so HTTPS URLs and `SESSION_SECURE_COOKIE=true` work reliably.
- [ ] **Production cache warming:** Run `config:cache`, `route:cache`, and `view:cache` in production builds instead of `config:clear`.

---

## 2. Incremental AWS Learning & Validation Roadmap

Use this roadmap to validate one AWS domain at a time in a low-cost sandbox account (synthetic data only) and update each document's status badge as milestones are completed:

| Lab Milestone | AWS Services Practiced | Validation Criteria | Target Status |
| :--- | :--- | :--- | :--- |
| **Lab 01 — Evidence on S3** | S3, IAM Role, SSE-KMS, Block Public Access, Object Lock | Upload/download synthetic evidence via `EVIDENCE_DISK=s3`; verify SHA-256 check (`AT-16`) and confirm direct public URL returns `403`. | `Lab-Validated` |
| **Lab 02 — RDS MySQL 8.0** | VPC Private Subnet, RDS MySQL 8.0, DB Parameter Group, Security Groups | Run migrations with `log_bin_trust_function_creators=1`; verify append-only triggers reject `UPDATE`/`DELETE` and `AT-05` concurrency passes. | `Lab-Validated` |
| **Lab 03 — Single-Node EC2 + SSM** | EC2, SSM Session Manager, ECR, CloudWatch Logs | Run containerized stack with zero SSH port `22`; verify `GET /up`, RDS connectivity, and JSON logs in CloudWatch; tear down afterward. | `Lab-Validated` |
| **Lab 04 — ECS Fargate + ALB** | ECS Fargate, ALB (HTTPS/WSS), ACM, Route 53, ElastiCache | Separate `web`, `worker`, `reverb`, and one-off `migrate` task; verify Reverb WebSocket via `wss://` and ECS rollback on failed healthcheck. | `Lab-Validated` |
| **Lab 05 — Infrastructure as Code** | Terraform or AWS CDK + GitHub Actions OIDC | Provision and destroy the full lab stack reproducibly from `infra/aws/` with zero manual console clicks. | `Implemented` |

---

## 3. Official AWS References

- [AWS Free Tier Details](https://aws.amazon.com/free/)
- [AWS Skill Builder & Solutions Architect Exam Guides](https://aws.amazon.com/certification/certified-solutions-architect-associate/)
- [Terraform AWS Provider Documentation](https://registry.terraform.io/providers/hashicorp/aws/latest/docs)
