# 01 — Networking & Content Delivery (VPC, ALB, Route 53, Endpoints)

> **Status:** `Proposed`

---

## 1. Current Local State (As-Is)

In `docker-compose.yml`, all containers (`app`, `queue`, `reverb`, `mysql`, `redis`) share a single Docker bridge network (`app-network`) with host port bindings (`8000`, `8080`, `3306`, `6379`) exposed on `localhost` for development convenience. There is no TLS termination, WAF, or network tier separation.

---

## 2. Proposed AWS Architecture (To-Be)

OrtoTraceability handles sensitive operational traceability records and private documentary evidence (`evidence_objects`). Network isolation enforces that **only the edge load balancer is publicly reachable**, while compute and data layers reside in private subnets.

### Network Tiering
- **Public Subnets (2 AZs in Reference / 1–2 AZs in Lab):** Host the **Application Load Balancer (ALB)** and, only when outbound internet access is required, a NAT Gateway (or NAT Instance in low-cost lab mode).
- **Private Application Subnets:** Host ECS tasks (`web`, `worker`, `reverb`, `migrate`) with no public IP addresses.
- **Isolated Data Subnets:** Host **Amazon RDS for MySQL 8.0** and **Amazon ElastiCache (Valkey/Redis)** with no route to an Internet Gateway.
- **VPC Gateway Endpoint for S3:** Provides private, zero-data-transfer-fee connectivity from private subnets to Amazon S3 for evidence upload/download without traversing the public internet or a NAT Gateway.

```mermaid
flowchart LR
    Internet(("Internet")) --> IGW["Internet Gateway"]
    IGW --> ALB["ALB (Public Subnets)<br/>HTTPS :443 / WSS :443"]

    subgraph AZ1["Availability Zone A"]
        PubA["Public Subnet A"]
        AppA["Private App Subnet A<br/>ECS web / worker / reverb"]
        DataA["Isolated Data Subnet A<br/>RDS Primary / Redis Primary"]
    end

    subgraph AZ2["Availability Zone B (Reference Multi-AZ)"]
        PubB["Public Subnet B"]
        AppB["Private App Subnet B<br/>ECS web / reverb"]
        DataB["Isolated Data Subnet B<br/>RDS Standby / Redis Replica"]
    end

    ALB --> AppA
    ALB --> AppB
    AppA --> DataA
    AppB --> DataA
    DataA -.->|"Synchronous / Async Replication"| DataB
    AppA --> VPCE["VPC Gateway Endpoint (S3)"] --> S3[("Amazon S3 Private")]
    AppB --> VPCE
```

### Routing & TLS
- **Amazon Route 53:** Resolves `app.<domain>` (HTTPS web/API) and `ws.<domain>` (or path-based `/app/*` routing for Laravel Reverb WebSockets) to the ALB via Alias records.
- **AWS Certificate Manager (ACM):** Issues and auto-renews TLS 1.2+ certificates attached directly to the ALB HTTPS listener.
- **Application Load Balancer (ALB):**
  - Listener `:80` redirects permanently (`301`) to `:443`.
  - Listener `:443` terminates TLS and forwards HTTP to the `web` Target Group (healthcheck: `GET /up`) and WebSocket upgrade requests to the `reverb` Target Group (`:8080`).

---

## 3. Alternatives & Trade-offs

| Decision | Chosen Option | Alternative(s) | Trade-off Summary |
| :--- | :--- | :--- | :--- |
| **Load Balancer** | **ALB (Layer 7)** | Network Load Balancer (NLB), API Gateway | ALB natively supports HTTPS termination, path/host routing for both Laravel HTTP and Reverb WebSockets, and ACM integration at lower complexity than API Gateway for Blade + API monoliths. |
| **Outbound AWS API Traffic (S3)** | **VPC Gateway Endpoint (S3)** | NAT Gateway | S3 Gateway Endpoints have **no hourly or per-GB charge** and keep evidence traffic strictly inside the AWS backbone. |
| **Outbound AWS API Traffic (ECR, Secrets, CloudWatch)** | **NAT Gateway** (Reference) vs. **Public Subnet + Restricted SG** (Low-Cost Lab) vs. **VPC Interface Endpoints** | — | NAT Gateway costs ~$32+/month per AZ plus data processing; Interface Endpoints cost per-AZ per-service. For a **low-cost learning lab**, running a single EC2 or Fargate task in a public subnet with strict Security Groups (while keeping RDS/Redis private) avoids NAT Gateway fees during study sessions. |
| **Static Assets (Vite builds)** | Served by Nginx in `web` initially; optional **Amazon CloudFront** later | S3 + CloudFront from day one | Vite already compiles static assets into `public/build`. Adding CloudFront later is straightforward once traffic justifies CDN caching. |

---

## 4. Official AWS References

- [Amazon VPC — Subnets and Route Tables](https://docs.aws.amazon.com/vpc/latest/userguide/configure-subnets.html)
- [Gateway Endpoints for Amazon S3](https://docs.aws.amazon.com/vpc/latest/privatelink/vpc-endpoints-s3.html)
- [Application Load Balancers — Target Groups and WebSockets](https://docs.aws.amazon.com/elasticloadbalancing/latest/application/introduction.html)
- [AWS Certificate Manager (ACM) User Guide](https://docs.aws.amazon.com/acm/latest/userguide/acm-overview.html)
- [Amazon Route 53 — Routing Traffic to an ELB](https://docs.aws.amazon.com/Route53/latest/DeveloperGuide/routing-to-elb-load-balancer.html)
