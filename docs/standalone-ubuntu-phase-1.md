# Beacon Standalone on Ubuntu — Phase 1 Architecture & Hardening Plan

**Status:** Proposed design; no runtime behavior is changed by this document.  
**Target:** Ubuntu Server 24.04 LTS, native installation, no Docker.  
**Product model:** One independent Beacon installation per customer/site.  
**Out of scope:** SaaS, multi-tenancy, centralized cloud control plane, mandatory outbound connectivity.

## 1. Product and deployment decisions

1. Beacon is a self-hosted, standalone product. Each installation owns its users, devices, configuration, event data, secrets, backups, and license state.
2. The supported first production target is Ubuntu Server 24.04 LTS on x86_64. ARM64 should remain build/test-compatible where dependencies support it, but should not be advertised as production-supported until installation and load tests pass.
3. Docker is not part of the deployment path. Services are installed as native Ubuntu packages and managed by systemd.
4. Core collection, parsing, search, alert evaluation, and license validation must work without a permanent connection to Beacon vendor infrastructure.
5. Updates may be downloaded from a release channel or imported as a signed offline release bundle. Runtime telemetry to a vendor cloud is not required.
6. No multi-tenant schema or SaaS-specific abstractions should be introduced for this phase.

## 2. Current architecture observed in main

- Backend: Laravel 13 / PHP 8.3.
- Frontend: Vue 3 / TypeScript / PrimeVue; theme and shell exist.
- Web: Nginx -> PHP-FPM.
- Metadata: MySQL.
- Initial queue/cache: Redis.
- Collection: a native systemd Syslog UDP/TCP receiver.
- Processing: a native systemd worker that parses, resolves devices, and writes events.
- Scheduler: cron invokes Laravel's scheduler.
- Installer: `deploy/install.sh`; update: `deploy/update.sh`; backup: `deploy/backup.sh`.
- Device and Source management APIs, Bearer-token authentication, role middleware, health endpoints, and an API-backed Log Explorer are present.
- The dashboard and device overview still use mock data. The frontend README explicitly documents this.
- `log_events` currently resides in MySQL. The `LogStore` abstraction is a useful seam for replacing it after benchmark.

## 3. Findings requiring attention

### P0 — before a production/pilot deployment

| Finding | Evidence in current implementation | Required outcome |
|---|---|---|
| Web console has no HTTPS setup | Nginx template listens on HTTP; installation guide warns HTTPS is not configured | Support supplied certificates and a safe HTTPS-first production configuration; redirect HTTP where appropriate |
| Redis persistence may not actually be enabled | Installer runs a substitution for an uncommented `appendonly` line; stock Redis configuration may have it commented | Explicitly set and verify AOF policy; test restart/reboot recovery |
| Queue acknowledgement is not per message | Redis queue uses a shared processing list; `acknowledge()` deletes the entire processing key | Per-message acknowledgement and ownership; no worker may acknowledge another worker's batch |
| Queue retry can duplicate events | DB insert can succeed before Redis acknowledgement fails; event rows have no ingestion idempotency key | At-least-once delivery with idempotent persistence and a dead-letter path |
| Backup is incomplete | Current backup script dumps only MySQL; restore needs application key/configuration and queue/data files | Encrypted, documented backup set and tested restore procedure |
| Update path has no safety checkpoint | Update performs `git pull --ff-only`, migrations and build without an automatic pre-update backup or release pin | Versioned release update, preflight, backup, migration, health check, and documented rollback |
| Production transport is plaintext | Web/API HTTP; Syslog UDP/TCP only | TLS for web and agent/API traffic; Syslog TLS as a supported secure transport; document UDP as best-effort |

### P1 — before calling the product feature-complete

| Finding | Current state | Required outcome |
|---|---|---|
| Dashboard is illustrative | Dashboard imports `src/mock/data.ts` | All KPI, trend, severity, and recent-event data comes from real APIs |
| Device view is illustrative | Mock device records remain in frontend | API-backed list, pagination, status and source counts |
| MySQL is temporary event storage | Text search uses `LIKE %query%`; event rows include large raw/message fields | Benchmark dedicated event stores and define a retention/partition strategy |
| Event lifecycle is underspecified | Retention pruning exists, but capacity and restore are not fully tested | Define retention, disk watermarks, archive/export, pruning safety and disk-full behavior |
| User lifecycle is CLI-heavy | Initial user creation is a CLI command; user administration UI is absent | Admin UI for users, roles, token revocation, password change/reset policy and audit |
| Audit trail is missing/incomplete | No comprehensive audit event model was observed in the reviewed paths | Record authentication, role/user changes, device/token changes, configuration and security-rule changes |
| Service isolation needs review | systemd units have basic non-root and capability settings | Add explicit filesystem, syscall, resource and writable-path restrictions, then test upgrades and log rotation |

## 4. Target standalone architecture

```text
                  Administrator / Analyst
                           |
                     HTTPS (Nginx)
                           |
                  Laravel API + Vue UI
                           |
          +----------------+----------------+
          |                |                |
      Identity         Device/Source     Configuration
      & RBAC            Inventory         & Audit
          |                |                |
          +----------------+----------------+
                           |
   Syslog UDP/TCP/TLS   Agent/API/File Receivers (future)
             \              /
              \            /
              Ingestion Gateway
                     |
             Durable Local Queue
                     |
             Processing Pipeline
       Validate -> Parse -> Normalize -> Enrich
                     |
             Idempotent Event Writer
                     |
          Dedicated Log Storage/Search
                     |
         Explorer / Dashboards / Rules / Alerts

    MySQL: users, roles, devices, sources, settings, audit metadata
    Redis: cache, ephemeral coordination, health counters
    systemd: web, receiver, workers, scheduler, maintenance
```

This is a logical target, not a claim that every box already exists. The first release can remain a single Ubuntu host with local services. Components should communicate through explicit interfaces so a future large installation can separate services without requiring SaaS or multi-tenancy.

### Data boundaries

- **MySQL:** identity, RBAC, devices, sources, application configuration, license metadata, audit records, and references to event data.
- **Redis:** cache and short-lived coordination. It must not be the only durable copy of accepted events.
- **Event store:** separate implementation behind `LogStore`. Do not choose the final engine from preference alone. Benchmark at least the existing MySQL path, ClickHouse, and OpenSearch against the same representative dataset and query suite.
- **Raw event:** preserve raw payload subject to explicit size limits and retention policy; normalize common fields for cross-vendor queries and SIEM rules.
- **Time:** store timestamps in UTC; distinguish event time from receive time.

### Queue delivery contract

The ingestion pipeline should guarantee **at-least-once delivery**, not claim impossible end-to-end exactly-once transport (especially for UDP).

- Give every accepted envelope a stable ingestion identifier.
- Claim messages with per-consumer ownership and acknowledgement.
- Acknowledge only after durable event-store commit.
- Make event writes idempotent on the ingestion identifier.
- Recover stale claims after worker crash.
- Route poison messages to a bounded dead-letter queue with inspect/replay controls.
- Apply explicit backpressure and expose received, stored, retried, rejected, dropped and queue-age metrics.
- Test one and multiple workers, Redis restart, DB outage, worker kill during write, and acknowledgement failure.

Redis Streams consumer groups are a candidate for the first native implementation, but should be validated against a small durable-queue interface and failure tests before adoption.

## 5. Phase 1 execution plan

Phase 1 is **Standalone Foundation & Operational Reliability**. It is not the SIEM feature phase and does not include SaaS or multi-tenancy.

### Work package 1 — installation and release lifecycle

- Make installer preflight explicit: supported OS/version/architecture, disk/RAM, ports, existing services, permissions and dependency availability.
- Make every configuration edit idempotent and verify the resulting effective MySQL/Redis/Nginx/systemd configuration.
- Provide safe non-interactive and interactive install modes.
- Generate and protect secrets; never print them in logs.
- Install a versioned release artifact rather than relying on an arbitrary working Git branch for production.
- Make update steps: verify signature/checksum, pre-update backup, maintenance mode, dependency install, migration, frontend build, service restart, health verification, rollback guidance.
- Do not silently remove or replace unrelated Nginx sites or user configuration.

**Acceptance criteria**
- Fresh Ubuntu 24.04 install succeeds on a clean VM.
- Re-running installer is safe and preserves database, application key, passwords and user data.
- Install and update failures leave enough state to recover.
- A release can be installed from a locally supplied artifact without GitHub access.

### Work package 2 — secure-by-default network and service configuration

- Provide HTTPS using a customer-supplied certificate/key; optional ACME automation can be added separately.
- Restrict MySQL and Redis to loopback/private local sockets and verify from the host.
- Keep the Syslog receiver's privileged bind capability limited to that service.
- Add TLS support for supported secure collection paths; document UDP limitations and firewall allowlisting.
- Harden systemd units and define resource limits.
- Add security headers, rate limits and safe session/cookie settings for the web console.
- Add a documented first-admin bootstrap and secure credential rotation process.

**Acceptance criteria**
- No management endpoint is exposed over plaintext HTTP in the production profile.
- MySQL/Redis are not reachable from an external host.
- Service processes run unprivileged except for narrowly scoped capabilities.
- Security configuration tests run in CI.

### Work package 3 — durable ingestion and recovery

- Replace global processing-list acknowledgement with per-message claims/acks.
- Add idempotency key to accepted events.
- Define retry/backoff and dead-letter behavior.
- Configure and verify Redis persistence if Redis remains in the queue path; document that AOF alone does not replace backup.
- Add integration/failure tests for process crashes and dependency outages.
- Surface queue age and dropped-event counters in health endpoints.

**Acceptance criteria**
- No batch-wide acknowledgement can delete another worker's messages.
- A worker crash before commit causes retry; crash after commit does not create duplicate stored rows.
- Queue and receiver recover after service/host restart according to the documented durability contract.
- Backpressure and dropped events are observable.

### Work package 4 — backup, restore and operations

- Back up MySQL, application configuration/secrets, license state, required local data, and event-store data once selected.
- Encrypt backups and restrict file permissions.
- Add retention, integrity verification and restore validation.
- Document RPO/RTO and disk-space requirements.
- Add operational commands for status, diagnostics, backup, restore, update and support bundle generation.

**Acceptance criteria**
- Restore to a clean Ubuntu VM produces a working Beacon instance with users, devices, settings and retained events.
- A scheduled backup failure is visible and alertable.
- A documented restore drill passes in CI or a repeatable VM test.

### Work package 5 — real operational UI

- Replace mock dashboard metrics with API-backed aggregates.
- Connect device inventory to the existing API and implement server-side pagination.
- Add empty, loading, stale and error states.
- Show collection pipeline health, queue depth/age, receiver/worker heartbeat and disk usage.
- Keep Log Explorer API-backed and add query limits/timeouts.

**Acceptance criteria**
- No production dashboard metric is sourced from `src/mock/data.ts`.
- UI numbers reconcile with API/database fixtures.
- Viewer/operator/admin permissions are enforced server-side and reflected in the UI.

## 6. Work deliberately deferred

- SaaS, tenants, central cloud control plane.
- Windows/Linux endpoint agents beyond the interfaces needed by the gateway.
- Advanced SIEM correlation, threat intelligence, UEBA and detection content.
- High availability and multi-node clustering.
- Commercial plan catalogue and online license portal.

An offline signed license can be designed after core installation identity and upgrade behavior stabilize. It should not be a prerequisite for the reliability work in Phase 1.

## 7. Recommended implementation order

1. **P0.1:** Installer/configuration correctness, Redis durability verification, HTTPS profile, and systemd hardening.
2. **P0.2:** Queue ownership, idempotent writes, retry/dead-letter behavior and failure tests.
3. **P0.3:** Complete backup/restore and safe versioned updates.
4. **P1.1:** Real dashboard and device inventory.
5. **P1.2:** Event-store benchmark and decision record.
6. **P1.3:** Admin user management and audit trail.

Keep each work package in a separate branch/PR. Do not merge until GitHub Actions is green and the acceptance criteria are reviewed.

## 8. Open decisions to settle with measurements

- Expected EPS (average and peak), daily GB, event size, retention period and search concurrency.
- Whether initial secure collection should prioritize Syslog TLS, an agent gateway over HTTPS, or both.
- Event-store choice based on ingest, search, compression, disk, RAM, backup/restore and commercial license constraints.
- Minimum/typical/recommended VM sizing after load tests.
- Certificate provisioning policy for isolated networks.
- Backup destination and encryption-key custody at customer sites.

## 9. Current repository coordination

At the time this plan was prepared, `main` was at `b7f8d1d` (Log Explorer API work). PR #14, `Separate device reachability from Syslog activity`, was open on its own feature branch. Its latest observed CI run failed in Laravel Pint and Laravel tests while frontend build, PHP syntax, MySQL/Redis integration and deployment ShellCheck passed. This plan is intentionally isolated from that PR and does not modify its branch.
