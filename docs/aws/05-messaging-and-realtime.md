# 05 — Application Integration, Queues & Realtime (Reverb, Redis vs. SQS, EventBridge)

> **Status:** `Proposed`

---

## 1. Current Local State (As-Is)

OrtoTraceability uses three asynchronous/realtime mechanisms today:
1. **Laravel Queues on Redis (`QUEUE_CONNECTION=redis`):** Processed by the `queue` container (`php artisan queue:work --tries=3 --timeout=90`). `laravel/horizon` is also present in `composer.json`.
2. **Laravel Reverb (`BROADCAST_CONNECTION=reverb`):** WebSocket server on port `:8080` pushing domain events (e.g., `MaterialUsed`, `MaterialLinked`) to connected clients.
3. **Scheduled Commands:** Artisan commands such as `CheckMaterialExpirations` that inspect upcoming/expired lots per tenant.

---

## 2. Proposed AWS Architecture (To-Be)

### 2.1. Realtime WebSockets — Laravel Reverb behind ALB
- Keep **Laravel Reverb** running as a dedicated ECS service (`reverb`) behind the ALB (`wss://`).
- Enable **Redis Pub/Sub scaling** (`REVERB_SCALING_ENABLED=true`) backed by ElastiCache so multiple `reverb` tasks synchronize channel broadcasts seamlessly.
- Preserve Laravel private channel authorization so tenants never receive cross-tenant broadcasts.

### 2.2. Asynchronous Queues — Redis (Phase 1) vs. Amazon SQS (Phase 2 Optional)
- **Phase 1 (Zero Refactor):** Keep `QUEUE_CONNECTION=redis` on ElastiCache. This works immediately with the existing codebase and Laravel Horizon.
- **Phase 2 (Optional Decoupling at Scale):** Move critical background jobs (e.g., batch audit execution, asynchronous export generation in `P0-11`+) to **Amazon SQS** (natively supported by Laravel's `sqs` queue driver) paired with a **Dead-Letter Queue (DLQ)** and CloudWatch alarms on `ApproximateNumberOfMessagesVisible` for guaranteed durability and automatic worker scaling.

### 2.3. Scheduled Tasks — Amazon EventBridge Scheduler
- Instead of running a permanent `cron` daemon inside a `web` container (which would execute duplicate jobs when `web` scales to 2+ tasks), use **Amazon EventBridge Scheduler** to trigger a lightweight ECS one-off task (`php artisan schedule:run` or specific commands like `CheckMaterialExpirations`) on a deterministic schedule.

```mermaid
flowchart LR
    Web["ECS: web"] -->|"Queue Job"| Q["ElastiCache Redis<br/>(or Amazon SQS + DLQ)"]
    Q --> Worker["ECS: worker"]

    Web -->|"Broadcast Event"| Reverb["ECS: reverb (:8080)"]
    Reverb <-->|"Pub/Sub Sync"| Redis["ElastiCache Redis"]
    ALB["ALB (WSS :443)"] <--> Reverb

    EB["EventBridge Scheduler"] -->|"Trigger Periodic Task"| Sched["ECS One-Off Task<br/>CheckMaterialExpirations"]
```

---

## 3. Alternatives & Trade-offs

| Capability | Chosen Option | Alternative(s) | Trade-off Summary |
| :--- | :--- | :--- | :--- |
| **WebSockets** | **Laravel Reverb on ECS + ALB** | Amazon API Gateway WebSockets + Lambda | Keeping Reverb avoids rewriting broadcasting/auth logic and preserves full Laravel Echo compatibility. API Gateway WebSockets is serverless-friendly but requires custom connection-state tables (DynamoDB) and custom auth Lambdas. |
| **Job Queues** | **ElastiCache Redis (initial) → SQS + DLQ (optional evolution)** | Database queue driver | Redis is already required for sessions/cache/Reverb; SQS adds durable managed message retention, native DLQs, and zero memory pressure if queue volume grows significantly. |
| **Scheduled Jobs** | **EventBridge Scheduler → ECS RunTask** | Dedicated always-on `scheduler` container | EventBridge Scheduler is serverless (pennies/free tier), avoids duplicate cron execution across replicas, and provides execution metrics. |

---

## 4. Official AWS References

- [Amazon SQS Developer Guide (Standard Queues & DLQs)](https://docs.aws.amazon.com/AWSSimpleQueueService/latest/SQSDeveloperGuide/welcome.html)
- [Amazon EventBridge Scheduler User Guide](https://docs.aws.amazon.com/scheduler/latest/UserGuide/what-is-scheduler.html)
- [ALB Support for WebSockets](https://docs.aws.amazon.com/elasticloadbalancing/latest/application/application-load-balancers.html#websocket-support)
