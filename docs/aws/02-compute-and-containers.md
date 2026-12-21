# 02 — Compute & Containers (EC2 vs. ECS Fargate vs. App Runner)

> **Status:** `Proposed`

---

## 1. Current Local State (As-Is)

The repository already ships a multi-stage `Dockerfile` (`node:20-alpine` for Vite assets → `php:8.4-cli-alpine`) and `docker/entrypoint.sh` supporting three service roles from the same image:
1. `app` — runs `php artisan serve --host=0.0.0.0 --port=8000` (development server only) and auto-runs `migrate` + `db:seed`.
2. `queue` — runs `php artisan queue:work --tries=3 --timeout=90 --verbose`.
3. `reverb` — runs `php artisan reverb:start --host=0.0.0.0 --port=8080`.

Additionally, `bootstrap/app.php` already exposes a lightweight healthcheck endpoint at `GET /up`.

---

## 2. Proposed AWS Architecture (To-Be)

### Reference Architecture: Amazon ECS on AWS Fargate
Because OrtoTraceability is already containerized into three independent long-running processes (`web`, `worker`, `reverb`) sharing one codebase and one container image, **Amazon ECS on Fargate** is the cleanest managed fit:

- **Single Immutable Image in Amazon ECR:** Built in CI/CD with a production stage replacing `php artisan serve` with **Nginx + PHP-FPM 8.4** (or Laravel Octane/FrankenPHP).
- **Three Independent ECS Services:**
  - `ortotraceability-web`: Attached to ALB Target Group (`GET /up` healthcheck), stateless (sessions in Redis), auto-scales on CPU/ALB RequestCount.
  - `ortotraceability-worker`: No ALB attachment; consumes Redis queue jobs; scales independently based on queue backlog.
  - `ortotraceability-reverb`: Attached to ALB WebSocket Target Group (`:8080`), scales horizontally via Redis Pub/Sub.
- **One-Off Migration Task (`ortotraceability-migrate`):** Executed once per deployment via `ecs:RunTask` (`php artisan migrate --force`) **before** rolling out updated `web` and `worker` tasks, eliminating concurrent migration race conditions.

```mermaid
flowchart TB
    ECR["Amazon ECR<br/>Immutable App Image (SHA Tag)"]

    subgraph ECS["Amazon ECS Cluster (Fargate)"]
        Mig["One-Off Task: migrate<br/>php artisan migrate --force"]
        Web["Service: web (2+ tasks)<br/>Nginx + PHP-FPM 8.4"]
        Worker["Service: worker (1+ tasks)<br/>php artisan queue:work"]
        Reverb["Service: reverb (1+ tasks)<br/>php artisan reverb:start"]
    end

    ECR --> Mig
    ECR --> Web
    ECR --> Worker
    ECR --> Reverb
```

### Low-Cost Learning / Lab Option: Single Amazon EC2 Instance
For hands-on study and low-cost validation (e.g., AWS Free Tier / `t4g.small` ARM64):
- Run the containerized stack (`web`, `worker`, `reverb`) on a single **EC2 instance** managed via **AWS Systems Manager Session Manager** (no SSH port `22` exposed), paired with RDS and S3.
- Stop the EC2 instance when not studying to keep compute spend near zero.

---

## 3. Alternatives & Trade-offs

| Option | Pros for OrtoTraceability | Cons / Limitations | Verdict |
| :--- | :--- | :--- | :--- |
| **Amazon ECS on Fargate** | Zero EC2 OS patching; native multi-service model (`web` + `worker` + `reverb` + one-off `migrate`); per-service IAM Task Roles; seamless ALB + CloudWatch integration. | Slightly higher per-vCPU cost than reserved EC2; requires VPC endpoints or NAT when in private subnets. | **Recommended (Reference)** |
| **Amazon EC2 (Single Node)** | Lowest cost for personal labs; easy to inspect containers directly; Free Tier eligible (`t3.micro` / `t4g.small`). | Manual OS/Docker patching; single point of failure; no native rolling container orchestration. | **Recommended (Low-Cost Lab)** |
| **AWS App Runner** | Very simple HTTP container deployment with managed TLS. | Poor fit for side-by-side non-HTTP `queue` workers, dedicated Reverb WebSocket processes, and one-off migration tasks. | **Not Recommended** |
| **AWS Lambda (Bref)** | Pay-per-request serverless compute. | Cold starts, execution time limits, and poor fit for persistent WebSockets (Reverb) and long-running queue daemons without rewriting architecture. | **Not Recommended** |
| **Amazon EKS (Kubernetes)** | Industry-standard orchestration for large multi-team platforms. | High control-plane cost (~$72+/month just for the cluster) and operational complexity unjustified for a single modular Laravel platform. | **Rejected (Over-engineering)** |

---

## 4. Official AWS References

- [Amazon ECS on AWS Fargate](https://docs.aws.amazon.com/AmazonECS/latest/developerguide/AWS_Fargate.html)
- [Amazon ECS — Running Standalone Tasks (Migrations)](https://docs.aws.amazon.com/AmazonECS/latest/developerguide/ecs_run_task.html)
- [Amazon ECR User Guide](https://docs.aws.amazon.com/AmazonECR/latest/userguide/what-is-ecr.html)
- [AWS Systems Manager Session Manager](https://docs.aws.amazon.com/systems-manager/latest/userguide/session-manager.html)
