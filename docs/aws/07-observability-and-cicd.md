# 07 — Observability, CI/CD & Safe Rollouts

> **Status:** `Proposed`

---

## 1. Current Local State (As-Is)

- **Testing Suite:** Two verified test profiles:
  - Fast unit/feature suite on SQLite `:memory:` (`php artisan test` — 79 passed).
  - Full integration & real multi-connection concurrency suite on dedicated MySQL 8.0 (`php vendor/phpunit/phpunit/phpunit -c phpunit.mysql.xml` — 80 passed, including `AT-05`).
- **Healthcheck:** `GET /up` already configured in `bootstrap/app.php`.
- **Container Boot (`docker/entrypoint.sh`):** Currently runs `php artisan migrate --force` and conditional `db:seed` inside the `app` container startup, which is convenient locally but unsafe for multi-replica cloud deployments.

---

## 2. Proposed AWS Architecture (To-Be)

### 2.1. CI/CD Pipeline (GitHub Actions or AWS CodePipeline + CodeBuild)

```mermaid
flowchart LR
    Commit["Git Push / PR"] --> CI["CI Pipeline"]
    subgraph CI["Automated Verification"]
        T1["SQLite Suite<br/>php artisan test"]
        T2["Dedicated MySQL 8.0<br/>phpunit.mysql.xml (AT-05)"]
        Build["Docker Build (Prod Target)<br/>Vite + Nginx + PHP-FPM 8.4"]
    end

    T1 --> Build
    T2 --> Build
    Build --> ECR["Push Image (Git SHA)<br/>Amazon ECR + Image Scan"]
    ECR --> Mig["ECS One-Off Task<br/>php artisan migrate --force"]
    Mig -->|"Success Only"| Deploy["ECS Rolling Update<br/>worker → reverb → web"]
    Deploy -->|"ALB /up Healthcheck Fails"| Rollback["ECS Circuit Breaker<br/>Automatic Rollback"]
```

Key deployment safety rules:
- **Never auto-run `db:seed` or `migrate:fresh`** in cloud environments.
- **OIDC Federation (No Long-Lived Keys):** CI/CD authenticates to AWS using GitHub OIDC (`sts:AssumeRoleWithWebIdentity`) rather than static IAM user credentials.
- **ECS Deployment Circuit Breaker:** Automatically rolls back `web` tasks if `GET /up` fails during rollout.

### 2.2. Observability (Amazon CloudWatch)
- **Structured Logging (`LOG_CHANNEL=stderr`):** Containers emit JSON logs to `stdout`/`stderr`, collected by the ECS `awslogs` driver into CloudWatch Log Groups with explicit retention policies (e.g., 14 days in lab, 90–365 days in production) and KMS encryption.
- **PHI-Free Logs:** Application logging follows the same redaction discipline as `SecurityAuditService`—never log patient identifiers, tokens, or raw credentials.
- **Core CloudWatch Alarms:**
  - ALB `HTTPCode_Target_5XX_Count > 0` and elevated `TargetResponseTime` (`p95`).
  - RDS `CPUUtilization`, `FreeStorageSpace`, `DatabaseConnections`, and InnoDB deadlocks.
  - ECS `RunningTaskCount < DesiredCount` for `web`, `worker`, or `reverb`.
  - Queue backlog growth (`failed_jobs` or SQS DLQ depth > 0).

---

## 3. Alternatives & Trade-offs

| Area | Chosen Option | Alternative(s) | Trade-off Summary |
| :--- | :--- | :--- | :--- |
| **CI/CD Orchestrator** | **GitHub Actions + AWS OIDC → ECR/ECS** | AWS CodePipeline + CodeBuild | GitHub Actions integrates directly with PR checks (running SQLite + MySQL `AT-05` service containers) at zero AWS pipeline overhead. CodePipeline is a strong native AWS alternative for organizations standardizing inside AWS. |
| **Log & Metrics Stack** | **Amazon CloudWatch Logs & Metrics** | Self-hosted Prometheus/Grafana or Datadog | CloudWatch requires zero extra infrastructure to maintain and fits within Free Tier for small labs. Datadog/Grafana add richer APM traces if needed at higher scale. |
| **Deploy Strategy** | **ECS Rolling Update + Circuit Breaker** | Blue/Green (CodeDeploy) | Rolling updates with healthchecks and circuit breaker are native to ECS and simpler to operate; Blue/Green is worth adding when zero-downtime traffic shifting is required. |

---

## 4. Official AWS References

- [Amazon ECS Deployment Circuit Breaker](https://docs.aws.amazon.com/AmazonECS/latest/developerguide/deployment-type-ecs.html)
- [Amazon ECR Image Scanning](https://docs.aws.amazon.com/AmazonECR/latest/userguide/image-scanning.html)
- [Amazon CloudWatch Logs for ECS (`awslogs`)](https://docs.aws.amazon.com/AmazonECS/latest/developerguide/using_awslogs.html)
- [Configuring OpenID Connect in AWS IAM (GitHub Actions)](https://docs.aws.amazon.com/IAM/latest/UserGuide/id_roles_providers_create_oidc.html)
