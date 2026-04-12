# Infrastructure Assessment: VM Hosting vs. OpenShift Migration

## Cost-Benefit Analysis for LSApp-5000 and KeplerLMS

| Field | Value |
|-------|-------|
| **Date** | April 2026 |
| **Author** | Allan Haggett |
| **Status** | DRAFT |
| **Scope** | Infrastructure hosting decision — responding to the OpenShift HA Feasibility Report (March 2026) |
| **Responds To** | KeplerLMS [OpenShift HA Feasibility Report](../../../keplerlms/keplerlms/docs/openshift-ha-feasibility.md) (March 2026) |

---

## Context

The following question prompted this assessment:

> This app is intended for use among a fairly small audience of considerably fewer than 30,000 BC Public Service employees (that number includes all agencies, boards, commissions, etc., so our actual audience is likely closer to 20k).
>
> While I understand the principles of deploying applications to internet scale using Kubernetes, I feel it is an over-engineered approach when, at most, 30k users will access an app at any given time, and that is in the **extreme** unlikely scenario.
>
> In the most optimistic scenario where we have a course or maybe two that are announced to the entire BCPS with expected completion time within 24 hours — where the app handles enrolment from ELM, serves 99% static course content, and sends completions back to ELM — our basic calculation is that we want the server to be able to support about 2,000 concurrent users.
>
> Is the idea that we don't really need or want the operational complexity that comes with hosting this application on OpenShift or otherwise cloud with high availability valid? I feel like the VM we're on now, the Windows 2016 box with 16GB RAM and the Xeon processors, is really quite capable of serving us reliably. We can do deployments outside of business hours on our own predictable terms rather than be at the whims of a giant platform where we have to engineer downtime into our daily operations.
>
> We already support the Moodle instance on OpenShift ([bcgov/moodle-nginx](https://github.com/bcgov/moodle-nginx/tree/950003-prod)) which is an HA PHP app on OpenShift, and I find dealing with split-brain databases and that level of infrastructure-as-code to be a significant operational burden. Should I be embracing that complexity for this application as well?

This assessment examines whether the OpenShift HA migration proposed in the March 2026 feasibility report is justified given the application's actual scale, criticality, and operational context. KeplerLMS is planned to merge into this application (LSApp-5000), making LSApp-5000 the consolidated platform — the infrastructure decision applies to the merged system.

---

## Executive Summary

The OpenShift HA Feasibility Report (March 2026) confirms that migration is *technically feasible*. This assessment does not dispute that finding. Instead, it asks the question the feasibility report did not: **should we?**

After analyzing the application's actual user base, traffic patterns, business criticality, operational costs, and the team's existing OpenShift experience with Moodle, this assessment concludes that **the current VM-based hosting is appropriate for this workload** and that the OpenShift migration introduces operational complexity disproportionate to the resilience benefit.

| Dimension | Finding |
|-----------|---------|
| **Scale justification** | No. 2,000 concurrent users is well within single-server capacity. |
| **Business criticality** | Low-to-moderate. System of record is ELM, not this application. |
| **HA benefit vs. cost** | The 6-10 week migration buys automatic failover for an app where an hour of downtime has minimal business impact. |
| **Operational complexity** | High. The team already operates Moodle on OpenShift and has direct experience with the ongoing burden. |
| **Recommendation** | Remain on VM hosting. Address the Windows Server 2016 end-of-life separately. Invest the 6-10 weeks of migration effort in learner-facing features instead. |

---

## 1. Scale Analysis

### Audience Size

| Metric | Value |
|--------|-------|
| BC Public Service total (incl. ABCs) | ~30,000 |
| Realistic audience (core ministries) | ~20,000 |
| Active users in a typical month | Estimated hundreds |
| Peak concurrent (all-hands course launch) | ~2,000 |

### What 2,000 Concurrent Users Actually Means

A single PHP process on modern hardware (Xeon CPU, SSD-backed SQLite) can serve a dynamic page in 5-20ms. At 10ms average response time, a single PHP worker handles 100 requests/second. With PHP-FPM or IIS running 16 worker processes (one per available thread), the server handles **1,600 requests/second**.

At 2,000 concurrent users, assuming each user makes a request every 10 seconds (generous for a course-viewing application), the server needs to handle **200 requests/second** — roughly 12% of its capacity.

| Parameter | Value |
|-----------|-------|
| Server capacity (16 workers at 100 req/s) | 1,600 req/s |
| Peak demand (2,000 users, 1 req per 10s) | 200 req/s |
| Utilization at peak | ~12% |
| Headroom | ~8x |

This is not a close call. The current hardware has substantial margin even in the extreme scenario.

### Course Content Is Static

The feasibility report's architecture diagram shows 3 PHP-Apache pods and 3 Nginx pods serving course content. But in the peak scenario — a mandatory course announced to the BCPS — the workload is:

1. **Enrolment**: Handled by ELM. The application receives enrollments via CData sync (every 5 minutes, batch process).
2. **Course content**: Static HTML/CSS/JS files served from disk. No database queries per page view.
3. **Completion**: A single POST per learner when they finish.

The heaviest operation (enrolment sync) is a background cron job. The user-facing load is overwhelmingly static file serving, which is the easiest possible workload for any web server.

---

## 2. Business Criticality Assessment

### What Happens If the Application Goes Down?

| Scenario | Impact |
|----------|--------|
| VM down during business hours | Users cannot browse the course catalog or access course content. |
| VM down during a course launch | Learners cannot access the course until restored. ELM enrollment records are unaffected. |
| VM down overnight/weekend | No user impact. |
| Database corruption | Restore from backup. Enrollment data lives in ELM. |

### The System of Record Is ELM, Not This Application

This is the critical point the feasibility report's risk analysis obscures. The application is a **delivery and convenience layer**. The authoritative records are:

- **Enrollment records**: PeopleSoft ELM
- **Completion records**: PeopleSoft ELM (the application posts completions back)
- **Employee data**: PeopleSoft HR / PSA Demographic API
- **Course catalog metadata**: LSApp-5000 (administrative catalog, backed up independently)

If the application is unavailable for an hour, zero records are lost. Learners check back later. The CData sync picks up where it left off. This is categorically different from a system like ELM itself, where downtime means payroll or HR processes stop.

### Downtime Cost Comparison

| System | Downtime cost per hour | HA justified? |
|--------|----------------------|---------------|
| PeopleSoft ELM | High — enrollment, HR processes blocked | Yes |
| Moodle (OpenShift) | Medium — active learners disrupted, quiz state at risk | Arguably |
| LSApp / KeplerLMS | Low — learners retry later, no data loss | No |

---

## 3. Operational Complexity Cost

### What the Migration Requires

From the feasibility report's own estimates:

| Item | Quantity |
|------|----------|
| Migration effort | 6-10 weeks |
| Code changes for PostgreSQL | ~52 locations |
| New authentication system (OIDC) | Full implementation |
| Session management rewrite | File-based to database |
| Kubernetes manifests to maintain | 16+ (see Appendix B of feasibility report) |
| New infrastructure components | CrunchyDB cluster, PgBouncer, Patroni, Sysdig, Kibana, CronJobs |
| Ongoing YAML/manifest maintenance | Indefinite |

### What We Already Know From Moodle

The team operates [bcgov/moodle-nginx](https://github.com/bcgov/moodle-nginx/tree/950003-prod) on OpenShift. This is not a hypothetical — it is lived experience. Known operational costs include:

- **Split-brain database management**: MariaDB replication issues requiring manual intervention
- **Pod scheduling failures**: Pods stuck in pending state due to resource constraints or node issues
- **PVC performance**: NFS-backed persistent volumes with latency spikes
- **Platform maintenance windows**: OpenShift cluster upgrades that require application-level preparation
- **Debugging complexity**: Multi-layer troubleshooting across pods, services, routes, and operators
- **CI/CD pipeline maintenance**: 9 GitHub Actions workflows for Moodle's OpenShift deployment

Every one of these costs would apply to this application on OpenShift. The feasibility report acknowledges "Team unfamiliar with OpenShift" as a high-likelihood risk — but the team *is* familiar with OpenShift, and that familiarity is precisely what informs this concern.

### SQLite vs. PostgreSQL for This Workload

The feasibility report frames the database migration as straightforward ("2-3 days of code changes"). It does not address why we would make this change.

| Factor | SQLite | PostgreSQL (CrunchyDB) |
|--------|--------|----------------------|
| Read performance (local) | Fastest possible — no network round-trip | Network hop to database pod |
| Write concurrency | Adequate for this workload (WAL mode, low write volume) | Better under heavy concurrent writes |
| Operational overhead | Zero — single file, backup with `cp` | Patroni, PgBouncer, pgBackRest, operator upgrades |
| Backup complexity | File copy, existing automated system with health monitoring | Continuous WAL archiving, PITR configuration |
| Failure modes | Disk failure (mitigated by backup) | Primary failure, replica lag, connection pool exhaustion, operator bugs |
| Appropriate for | Read-heavy apps with <100 concurrent writers | Write-heavy apps, multi-server deployments |

SQLite is not a limitation for this application. It is an advantage. The application is read-heavy with low write contention. SQLite eliminates an entire class of operational failure modes (network partitions, connection pool exhaustion, replication lag) that PostgreSQL introduces.

---

## 4. The SPOF Argument

The feasibility report's strongest argument is that the current VM is a single point of failure. This is true. Here is what it costs to mitigate that risk with and without OpenShift:

### Option A: OpenShift HA (Feasibility Report Proposal)

| Item | Effort |
|------|--------|
| PostgreSQL migration | 1-2 weeks |
| OIDC authentication | 1-2 weeks |
| Container/manifest development | 1-2 weeks |
| Content migration | 1 week |
| Integration testing | 1 week |
| Production cutover | 1 week |
| **Total** | **6-10 weeks** |
| **Ongoing**: Manifest maintenance, operator upgrades, platform coordination | Indefinite |

### Option B: VM-Based Resilience (Alternative)

| Item | Effort |
|------|--------|
| Upgrade to Windows Server 2022 or Linux VM | 1-2 days (OS install + config) |
| Automated SQLite backup to network share (already implemented) | 0 (done) |
| Documented restore procedure with tested RTO | 1 day |
| Cold standby VM with pre-configured environment | 1-2 days |
| Monitoring and alerting (uptime check + email) | 0.5 days |
| **Total** | **~1 week** |
| **RTO**: Restore to cold standby | < 2 hours |
| **RPO**: Last backup interval | < 1 hour (with current backup schedule) |

For an application where an hour of downtime means "learners check back later," a 2-hour RTO is entirely acceptable. Option B achieves 90% of the resilience benefit at 10% of the cost.

### What "High Availability" Actually Buys

| Benefit | Value for this application |
|---------|--------------------------|
| Automatic failover (seconds) | Low — no time-critical transactions |
| Zero-downtime deployments | Low — deployments can happen outside business hours |
| Horizontal scaling | Low — single server has 8x headroom at peak |
| Multi-node resilience | Low — cold standby achieves acceptable RTO |

HA is an engineering solution to a business problem. The business problem — "we cannot tolerate minutes of downtime" — does not exist for this application.

---

## 5. The Windows Server 2016 Question

Windows Server 2016 extended support ends in January 2027. This is a legitimate concern that must be addressed regardless of the OpenShift decision. However, it is an OS upgrade question, not a platform migration question.

| Option | Effort | Risk |
|--------|--------|------|
| Upgrade to Windows Server 2022 | 1-2 days | Low — IIS + PHP configuration is well-documented |
| Migrate to Linux VM (Ubuntu/RHEL) | 1-2 weeks | Low-medium — PHP stack is cross-platform, auth mechanism changes |
| Migrate to OpenShift | 6-10 weeks | Medium-high — full platform change |

The end-of-life concern supports an OS upgrade, not a platform migration.

---

## 6. Addressing the "Unwilling to Change" Perception

Advocating for appropriate infrastructure is not resistance to change. The relevant facts:

1. **The team already operates a PHP application on OpenShift** (Moodle). This is not a case of refusing to learn new technology — it is a case of applying that experience to make an informed judgment.

2. **The decision is based on cost-benefit analysis, not comfort**. The migration costs 6-10 weeks of effort and adds ongoing operational complexity. The benefit — automatic failover for a non-critical system — does not justify the cost.

3. **The alternative is not "do nothing"**. The recommendation includes addressing the Windows Server 2016 end-of-life, maintaining the existing backup and monitoring infrastructure, and investing the saved effort in features that serve learners.

4. **Organizational standardization is a valid consideration, but it should be explicit**. If the decision to migrate is driven by a policy that all applications must be on OpenShift, that should be stated as such — and the migration effort should be resourced as a platform initiative, not absorbed by the application team.

---

## 7. Where to Invest Instead

The 6-10 weeks the OpenShift migration would consume could instead deliver:

| Investment | Impact |
|------------|--------|
| KeplerLMS merge into LSApp-5000 (6 weeks estimated) | Unified platform with rich catalog + learner delivery features |
| Course content authoring improvements | Faster course development cycle |
| Enhanced reporting and analytics | Better data for program evaluation |
| Accessibility compliance | WCAG 2.1 AA across all course templates |
| ELM integration improvements | More reliable enrollment/completion sync |

Every week spent on infrastructure migration is a week not spent on features that serve the learning programs team and learners.

---

## 8. Risk Comparison Summary

| Risk | Current VM | OpenShift | Assessment |
|------|-----------|-----------|------------|
| Server failure | VM goes down, restore from backup (< 2 hr RTO) | Automatic failover (seconds) | Marginal improvement for non-critical system |
| Data loss | SQLite backup every hour, network share mirror | pgBackRest continuous backup, PITR | Marginal improvement — current backup is adequate |
| Scaling limits | 8x headroom at peak load | Horizontal pod autoscaling | No practical difference — we don't hit the ceiling |
| Deployment risk | Manual deployment outside business hours | Rolling updates, zero downtime | Nice-to-have, not needed for off-hours deploys |
| Platform dependency | Single VM, team controls fully | OpenShift platform team, cluster maintenance windows, operator upgrades | VM is *lower* risk — fewer external dependencies |
| Operational knowledge | PHP + IIS/Apache + SQLite (well-understood) | + Kubernetes, Patroni, PgBouncer, CrunchyDB, OIDC, Sysdig, Kibana | Significantly higher learning/maintenance burden |
| Security patching | OS-level patches on known schedule | Platform patches + operator patches + image rebuilds | More moving parts to patch on OpenShift |

---

## 9. Recommendation

**Remain on VM-based hosting.** Address the Windows Server 2016 end-of-life with an OS upgrade. Maintain and improve the existing backup, monitoring, and restore procedures. Document the cold standby restoration process. Invest the engineering effort saved in learner-facing features and the KeplerLMS merge into this application.

If a future business requirement changes the criticality assessment — for example, if the merged application becomes the sole delivery platform after Moodle is retired and serves compliance-mandatory training with regulatory deadlines — revisit the HA decision at that time with concrete requirements driving the architecture.

### Recommended Position

> We have evaluated the OpenShift HA migration and concluded that it is technically feasible but not cost-justified for this application's scale and criticality. The application serves fewer than 30,000 potential users, with realistic peak concurrency of approximately 2,000 — well within single-server capacity. The system of record for enrollments and completions is PeopleSoft ELM; this application is a delivery layer where brief downtime has minimal business impact.
>
> We already operate a PHP application (Moodle) on OpenShift and understand the operational costs firsthand: split-brain database management, pod scheduling issues, manifest maintenance, and platform coordination overhead. For a system that does not require sub-second failover, those costs are not justified.
>
> Our current hosting, with automated backups, health monitoring, and a documented restore procedure, provides an acceptable recovery posture (< 2 hour RTO, < 1 hour RPO). We will address the Windows Server 2016 end-of-life with an OS upgrade and invest the 6-10 weeks of engineering effort the migration would have consumed in features that directly serve learners and the learning programs team.
>
> If organizational policy requires all applications to be hosted on OpenShift regardless of individual cost-benefit analysis, we ask that the migration be treated as a platform initiative with dedicated resourcing.

---

## Appendix A: Capacity Estimates

### PHP Request Throughput (Single Server)

```
Hardware: Xeon CPU, 16GB RAM, SSD storage
PHP version: 8.4 (JIT-enabled)
Database: SQLite 3.43 (WAL mode, SSD-backed)

Per-worker throughput:
  - Static page (cached): ~500 req/s
  - Dynamic page (1-2 DB queries): ~100 req/s
  - Heavy page (10+ DB queries): ~30 req/s

Workers: 16 (one per CPU thread)

Server throughput:
  - Mostly static (course content): ~4,000-8,000 req/s
  - Mixed workload: ~1,000-1,600 req/s
  - All heavy pages: ~480 req/s

Peak demand at 2,000 concurrent users:
  - 1 request per 10 seconds: 200 req/s
  - 1 request per 5 seconds: 400 req/s
  - 1 request per 2 seconds: 1,000 req/s (unlikely sustained)
```

### SQLite Concurrency

```
Write throughput (WAL mode, SSD): ~5,000-10,000 writes/sec
Read throughput (concurrent): Effectively unlimited (readers don't block)

Concurrent write scenarios:
  - Completion posting (peak): ~100/hour → negligible
  - Enrollment sync: Batch process, single writer → no contention
  - Audit logging: ~1 write per admin action → negligible
  - Email queue: ~30 sends per batch run → negligible
```

---

## Appendix B: Documents Referenced

| Document | Location |
|----------|----------|
| OpenShift HA Feasibility Report | `keplerlms/docs/openshift-ha-feasibility.md` |
| PostgreSQL Migration Feasibility | `keplerlms/docs/database-postgresql-migration-feasibility.md` |
| CSS SSO Migration Feasibility | `keplerlms/docs/css-sso-migration-feasibility.md` |
| LSApp-KeplerLMS Merge Feasibility | `keplerlms/docs/merge-lsapp-feasibility.md` |
| KeplerLMS Architecture | `keplerlms/docs/architecture.md` |
| KeplerLMS Strategic Proposal | `keplerlms/docs/KeplerLMS_Strategic_Proposal.md` |
| KeplerLMS Decision Memo | `keplerlms/docs/decision-memo-keplerlms.md` |
| SQLite Backup Spec | `docs/assessments/operations-and-infrastructure/sqlite-backup-spec-2026-04-09.md` |

---

*Document Status: DRAFT — For internal discussion*
