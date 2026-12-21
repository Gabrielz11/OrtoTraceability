# 06 — Security, Identity & Compliance Boundaries

> **Status:** `Proposed`

---

## 1. Current Local State (As-Is)

Security controls already implemented in the OrtoTraceability application layer:
- **Multi-Tenant Isolation:** `BelongsToTenant` global scope and automatic `tenant_id` derivation from the authenticated identity across models, queries, caches, listeners, and APIs (`TenantIsolationTest`).
- **Authentication & RBAC:** Session auth + Laravel Sanctum token auth (`HasApiTokens`), role middleware (`RequireRole`), and policy checks (`RbacAndApiSecurityTest`).
- **Tamper-Evident Audit Chain:** Hash-chained `security_audit_events` (`SHA-256`), SQL append-only triggers on ledger/audit tables, and automatic PHI/secret redaction in `SecurityAuditService`.

---

## 2. Proposed AWS Security Controls (To-Be)

### 2.1. Security Group Matrix (Least-Privilege Network Access)

| Resource | Security Group | Allowed Inbound Source | Port / Protocol |
| :--- | :--- | :--- | :--- |
| ALB | `sg-alb` | `0.0.0.0/0` (or restricted corporate CIDRs in lab) | `443/TCP` (HTTPS / WSS) |
| ECS `web` | `sg-ecs-web` | `sg-alb` only | `80/TCP` (Nginx) |
| ECS `reverb` | `sg-ecs-reverb` | `sg-alb`, `sg-ecs-web`, `sg-ecs-worker` | `8080/TCP` |
| ECS `worker` | `sg-ecs-worker` | None | — |
| RDS MySQL 8.0 | `sg-rds` | `sg-ecs-web`, `sg-ecs-worker`, `sg-ecs-migrate` | `3306/TCP` |
| ElastiCache | `sg-redis` | `sg-ecs-web`, `sg-ecs-worker`, `sg-ecs-reverb` | `6379/TCP` |

### 2.2. IAM Least Privilege (No Static Access Keys)
Never store `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` inside `.env` or container images. Assign distinct **ECS IAM Task Roles**:
- **Task Execution Role:** Pull images from ECR, read specific Secrets Manager ARNs, push logs to CloudWatch.
- **`web` Task Role:** `s3:PutObject`, `s3:GetObject`, `s3:HeadObject` scoped strictly to `arn:aws:s3:::<evidence-bucket>/evidence/*` + `kms:Encrypt` / `kms:Decrypt` / `kms:GenerateDataKey` on the evidence CMK. **Explicitly deny `s3:DeleteObject` in production** (revisions use `supersedes_id`).
- **`worker` Task Role:** Read-only S3 access only if needed for future report/audit jobs; zero IAM or RDS control-plane permissions.
- **`reverb` Task Role:** No S3 or KMS permissions.

### 2.3. Secrets & Encryption
- **Secrets Manager vs. SSM Parameter Store:**
  - Store sensitive rotating secrets (`DB_PASSWORD`, `APP_KEY`, `REVERB_APP_SECRET`, Redis `AUTH` token) in **AWS Secrets Manager** (or **SSM Parameter Store SecureString** in low-cost lab mode to avoid the $0.40/secret/month fee).
  - Store non-sensitive configuration (`APP_URL`, `REVERB_APP_ID`, `AWS_BUCKET`) in **SSM Parameter Store** (Standard tier — free).
- **AWS KMS:** Dedicated Customer Managed Keys (CMKs) with annual rotation encrypting RDS volumes/snapshots, ElastiCache, S3 evidence bucket, and CloudWatch Log Groups.
- **AWS CloudTrail:** Enabled at the account level to audit all AWS API calls (IAM changes, KMS key usage, S3 policy changes, RDS modifications).
- **AWS WAF (Production Tier):** Attached to the ALB with AWS Managed Rule Groups (Common Rule Set, SQLi, Known Bad Inputs) and rate limiting on authentication/API endpoints.

---

## 3. Honest Compliance & Tamper-Evidence Boundaries

In alignment with the **AWS Shared Responsibility Model** and `AGENTS.md`:
1. **Not Absolute Immutability:** MySQL append-only triggers and SHA-256 hash chains in `security_audit_events` provide strong **tamper-evidence** against application bugs and unauthorized users, but a privileged AWS account root or RDS administrator could still modify database state unless root hashes are periodically anchored externally (e.g., exported to a separate AWS audit account with S3 Object Lock in Compliance mode).
2. **No Automatic Regulatory Certification:** Deploying on AWS does **not** automatically make OrtoTraceability compliant with **LGPD**, **HIPAA**, **ANVISA**, or **FDA 21 CFR Part 11**. Compliance requires organizational governance, BAAs (where applicable), operational SOPs, access reviews, human-in-the-loop segregation of duties (`P0-10`), and formal third-party audits.
3. **Synthetic Data Only:** Any future AWS learning lab must use strictly synthetic data—never real patient records, hospital data, or production credentials.

---

## 4. Official AWS References

- [AWS Shared Responsibility Model](https://aws.amazon.com/compliance/shared-responsibility-model/)
- [IAM Best Practices](https://docs.aws.amazon.com/IAM/latest/UserGuide/best-practices.html)
- [Amazon ECS Task IAM Roles](https://docs.aws.amazon.com/AmazonECS/latest/developerguide/task-iam-roles.html)
- [AWS Secrets Manager vs. Parameter Store](https://docs.aws.amazon.com/secretsmanager/latest/userguide/intro.html)
- [AWS Key Management Service (KMS) Best Practices](https://docs.aws.amazon.com/kms/latest/developerguide/best-practices.html)
- [AWS CloudTrail User Guide](https://docs.aws.amazon.com/awscloudtrail/latest/userguide/cloudtrail-user-guide.html)
