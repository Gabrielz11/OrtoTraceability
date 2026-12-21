# 04 — Storage & Evidence Integrity (Amazon S3)

> **Status:** `Proposed`

---

## 1. Current Local State (As-Is)

Implemented in `P0-07` (`app/Modules/Evidence/Application/Services/EvidenceService.php` and `EvidenceController`):
- Files (PDF, PNG, JPG, CSV, TXT, JSON up to `10 MB`) are validated for extension, MIME type, path traversal, and executable payloads.
- A server-side **SHA-256** digest is calculated before writing, re-verified immediately after writing, and verified again on every download (`AT-16`).
- Files are stored privately on the `local` disk (`storage/app/private`) under tenant-partitioned keys:
  ```text
  evidence/t{tenant_id}/{uuid}.{ext}
  ```
- Updates never overwrite previous files; revisions create a new `EvidenceObject` linked via `supersedes_id`.
- Every upload and download is recorded in the hash-chained `security_audit_events` table (`AT-17`).
- `config/filesystems.php` already declares an `s3` disk definition, but `EvidenceService` currently hardcodes `Storage::disk('local')` and `composer.json` does not yet include `league/flysystem-aws-s3-v3`.

---

## 2. Proposed AWS Architecture (To-Be)

Local container storage is ephemeral in ECS Fargate and cannot be shared safely across multiple `web` tasks. **Amazon S3** is the natural, durable, private object store for documentary evidence.

### Bucket Architecture & Controls
1. **Strict Privacy:** Enable **S3 Block Public Access** at both account and bucket levels. Attach a Bucket Policy denying non-HTTPS requests (`aws:SecureTransport: false`).
2. **Encryption at Rest:** Default **SSE-KMS** using a dedicated Customer Managed Key (CMK) with automatic annual key rotation.
3. **S3 Versioning + Optional S3 Object Lock (WORM):**
   - Enable **Versioning** to protect against accidental overwrites.
   - In production environments requiring stronger evidentiary retention, enable **S3 Object Lock** (*Governance* or *Compliance* mode) so stored evidence objects cannot be deleted or overwritten during the retention period—even by privileged IAM roles.
4. **Access Pattern (Authorized Streaming vs. Short-Lived Pre-Signed URLs):**
   - Because `EvidenceService` validates tenant ownership, RBAC permissions, SHA-256 integrity, and logs `evidence.downloaded` in `security_audit_events`, downloads continue passing through the authenticated Laravel endpoint (`GET /evidence/{evidence}/download`), streaming from S3 over the **VPC Gateway Endpoint**.
   - Pre-signed URLs should only be considered later if large file volumes justify offloading bandwidth, and even then only with very short TTLs (e.g., 60 seconds) after RBAC + audit logging.
5. **Lifecycle Management:** Transition older, cold audit evidence (e.g., > 90 days) to **S3 Standard-IA** or **S3 Glacier Instant Retrieval** to reduce storage costs while keeping immediate audit access.

```mermaid
sequenceDiagram
    participant U as Authenticated User
    participant W as ECS Web (EvidenceService)
    participant S3 as Amazon S3 (Private + KMS)
    participant DB as RDS MySQL 8.0

    U->>W: POST /evidence (multipart upload)
    W->>W: Validate MIME, ext, size <= 10MB, safe payload, SHA-256
    W->>S3: PutObject evidence/t{tenant}/{uuid}.{ext} (via VPC Endpoint)
    W->>S3: Verify stored object SHA-256
    W->>DB: INSERT evidence_objects + security_audit_events (hash chain)
    W-->>U: 201 Created (metadata + SHA-256)
```

---

## 3. Alternatives & Trade-offs

| Option | Pros | Cons | Verdict |
| :--- | :--- | :--- | :--- |
| **Amazon S3 (Private + SSE-KMS + Object Lock)** | 11 nines durability; pay-per-GB (pennies in lab); native versioning, WORM Object Lock, and lifecycle tiering; zero-cost VPC Gateway Endpoint; minimal Laravel change (`EVIDENCE_DISK=s3`). | Requires installing `league/flysystem-aws-s3-v3` and parameterizing the disk in `EvidenceService`. | **Recommended (Lab & Production)** |
| **Amazon EFS (Shared NFS)** | Drop-in POSIX filesystem across ECS tasks without changing `local` disk code. | ~10x more expensive per GB than S3 Standard; no native Object Lock (WORM), versioning, or Glacier lifecycle policies. | **Not Recommended** |
| **Database BLOBs (MySQL)** | Single backup unit with relational data. | Bloats RDS storage, slows backups/failover, increases RDS IOPS cost. | **Rejected** |

---

## 4. Official AWS References

- [Amazon S3 — Blocking Public Access](https://docs.aws.amazon.com/AmazonS3/latest/userguide/access-control-block-public-access.html)
- [Amazon S3 — Protecting Data with SSE-KMS](https://docs.aws.amazon.com/AmazonS3/latest/userguide/UsingKMSEncryption.html)
- [Amazon S3 Object Lock Overview](https://docs.aws.amazon.com/AmazonS3/latest/userguide/object-lock-overview.html)
- [Amazon S3 Lifecycle Configuration](https://docs.aws.amazon.com/AmazonS3/latest/userguide/object-lifecycle-mgmt.html)
