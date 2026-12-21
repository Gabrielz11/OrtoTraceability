# 08 — Cost Optimization & AWS Well-Architected Alignment

> **Status:** `Proposed`

---

## 1. Two-Tier Sizing Strategy (Learning Lab vs. Production Reference)

A common mistake in cloud architecture portfolios is designing only an expensive Multi-AZ enterprise topology that is impractical to test while learning. OrtoTraceability defines **two explicit deployment tiers**:

| Component | Tier A — Low-Cost Lab / Learning | Tier B — Production Reference (Multi-AZ) |
| :--- | :--- | :--- |
| **Purpose** | Hands-on AWS study, lab validation with synthetic data, tear-down after session | Continuous multi-tenant operation with high availability |
| **Compute** | Single EC2 (`t4g.small` / Free Tier `t3.micro`) running Docker Compose, **or** 1 Fargate Spot task per service | ECS Fargate across 2+ AZs (`web` min 2 tasks, dedicated `worker` and `reverb`) |
| **Database** | RDS MySQL 8.0 Single-AZ (`db.t4g.micro`), stopped when idle | RDS MySQL 8.0 **Multi-AZ** with PITR & Performance Insights |
| **Cache / Queue** | Local Redis container on EC2 (or single `cache.t4g.micro` during ElastiCache lab) | ElastiCache Multi-AZ Replication Group with automatic failover |
| **Storage** | Amazon S3 Private Bucket + SSE-KMS (pennies/month for synthetic files) | Amazon S3 Private + SSE-KMS + Versioning + **Object Lock (WORM)** + Lifecycle |
| **Networking** | Public subnet + strict SG (avoiding NAT Gateway hourly fees during study) + free S3 Gateway Endpoint | Multi-AZ Public/Private/Isolated subnets + NAT Gateways / Interface Endpoints + ALB + WAF |
| **Secrets** | SSM Parameter Store (`SecureString` — Standard tier free) | AWS Secrets Manager with scheduled rotation |

> **Cost Hygiene Rule:** Never rely on static price estimates in documentation—AWS pricing varies by region (e.g., `us-east-1` vs. `sa-east-1`). Before running any lab, configure **AWS Budgets** with a strict low-dollar alert (e.g., $5/month) and destroy lab stacks via IaC (`terraform destroy` / CloudFormation delete) after validation.

---

## 2. Biggest Hidden Cost Drivers to Watch

1. **NAT Gateway:** Often the #1 surprise bill in learning VPCs (~$32+/month per AZ even with zero traffic). Avoid in study labs unless specifically practicing private-subnet egress.
2. **Idle RDS & ElastiCache:** RDS instances can be stopped for up to 7 days at a time (storage still bills modestly); destroy lab databases completely when finished.
3. **CloudWatch Logs Retention:** Never leave log groups set to "Never Expire"; set explicit retention (e.g., 7–14 days in lab).
4. **Unattached EBS Volumes & Elastic IPs:** Clean up unused Elastic IPs and snapshots after tearing down lab environments.

---

## 3. AWS Well-Architected Framework Summary (6 Pillars)

| Pillar | How OrtoTraceability Aligns (Proposed) |
| :--- | :--- |
| **1. Operational Excellence** | Automated CI/CD running both SQLite and MySQL `AT-05` suites; IaC-reproducible environments; decoupled `migrate` task; structured JSON logs. |
| **2. Security** | Three-tier VPC isolation; IAM Task Roles without static keys; KMS encryption at rest; TLS in transit; S3 Block Public Access + Object Lock; tenant isolation (`BelongsToTenant`) and hash-chained `security_audit_events`. |
| **3. Reliability** | Multi-AZ RDS with PITR; stateless `web` tier behind ALB `/up` healthchecks; ECS Circuit Breaker rollbacks; idempotent ledger writes (`idempotency_keys`) surviving network retries. |
| **4. Performance Efficiency** | ARM64 Graviton instances (`t4g`, Fargate ARM64) for PHP 8.4/MySQL workloads; ElastiCache offloading session/cache reads; independent scaling of `web`, `worker`, and `reverb`. |
| **5. Cost Optimization** | Clear Low-Cost Lab tier; S3 Gateway Endpoint (zero transfer fees); S3 Lifecycle tiering for aging audit evidence; AWS Budgets guardrails. |
| **6. Sustainability** | Right-sized Graviton/Fargate compute; EventBridge Scheduler replacing idle cron containers; tearing down non-production environments outside study/test windows. |

---

## 4. Official AWS References

- [AWS Well-Architected Framework — Six Pillars](https://docs.aws.amazon.com/wellarchitected/latest/framework/the-pillars-of-the-framework.html)
- [AWS Budgets — Managing Costs](https://docs.aws.amazon.com/cost-management/latest/userguide/budgets-managing-costs.html)
- [AWS Pricing Calculator](https://calculator.aws/)
- [AWS Graviton Getting Started](https://github.com/aws/aws-graviton-getting-started)
