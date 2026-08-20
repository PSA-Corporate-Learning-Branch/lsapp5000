# Corporate Learning Branch — Systems Map

**Date**: March 2026
**Author**: Corporate Learning Branch

## Overview

This document maps the systems that Corporate Learning Branch (CLB) relies on to deliver learning programs, highlighting who supports each system and how they interconnect.

To edit the diagram, paste the Mermaid code block into the [Mermaid Live Editor](https://mermaid.live) and export as SVG, PNG, or PDF. The diagram also renders natively on GitHub.

---

## Systems Diagram

```mermaid
graph TB
    %% ── Styling ──
    classDef clb fill:#2563eb,stroke:#1d4ed8,color:#fff,stroke-width:2px
    classDef partner fill:#7c3aed,stroke:#6d28d9,color:#fff,stroke-width:2px
    classDef external fill:#059669,stroke:#047857,color:#fff,stroke-width:2px
    classDef shared fill:#d97706,stroke:#b45309,color:#fff,stroke-width:2px
    classDef unknown fill:#dc2626,stroke:#b91c1c,color:#fff,stroke-width:2px
    classDef users fill:#64748b,stroke:#475569,color:#fff,stroke-width:2px
    classDef keplerBox fill:#f1f5f9,stroke:#94a3b8,color:#334155,stroke-width:2px

    %% ── Other PSA Systems (top-left) ──
    PDP["<b>Performance Development<br/>Platform &lpar;PDP&rpar;</b><br/>&lpar;architecture map separate&rpar;<br/><br/><i>Support: TES</i><br/><i>Host: OpenShift</i><br/><i>⚠️ Bitnami Legacy Images</i>"]:::partner

    %% ── Users ──
    Users["👤 Learners & Staff<br/><i>BC Public Service employees</i>"]:::users
    ABCs["👥 ABCs<br/><i>Agencies, Boards & Commissions<br/>e.g. LDB &lpar;no IDIR&rpar;</i>"]:::users

    %% ── Core Learning Systems ──
    ELM["<b>PeopleSoft ELM</b><br/>Course Registration Portal<br/><br/><i>Support: TES, Oracle</i><br/><i>Host: Oracle Cloud</i><br/><i>Some SCORM content stored on server</i>"]:::external
    Moodle["<b>Moodle LMS</b><br/>Learning Management System<br/><br/><i>Support: CLB + TES</i><br/><i>Host: OpenShift</i><br/><i>⚠️ Bitnami Legacy Images</i>"]:::partner
    Hub["<b>LearningHUB</b><br/>Public Learning Catalog<br/>&lpar;WordPress&rpar;<br/><br/><i>Support: PSA &lpar;not CLB&rpar;</i><br/><i>Host: OpenShift</i>"]:::external

    %% ── Kepler Server ──
    subgraph Kepler["🖥️ Kepler"]
        direction TB
        KInfo["Windows/IIS VM — Kamloops DC — Support: CLB + ADSL"]
        style KInfo fill:#475569,stroke:none,color:#f8fafc,border-radius:4px
        PublicSite["<b>Public Site</b><br/>learn.bcpublicservice.gov.bc.ca<br/>Open access content"]:::clb
        Content["<b>/learning/</b><br/>IDIR-protected content<br/>48GB, 260K+ files"]:::clb
        LSApp["<b>LSApp</b> &lpar;/lsapp/&rpar;<br/><br/>Course management<br/>ETL &amp; data sync<br/>API publishing<br/>Newsletters &amp; email<br/>Resource reviews<br/>Content inventory"]:::clb
    end

    %% ── Data/API Layer ──
    CData["<b>CData / ODS / Datamart</b><br/>API Bridge &lpar;ELM ↔ Moodle ↔ LSApp&rpar;<br/><br/><i>Support: TES</i><br/><i>Host: OpenShift ❓</i>"]:::partner

    %% ── Developer Services ──
    GitHub["<b>GitHub</b><br/>Source Control & CI/CD<br/><br/>PSA CLB org &lpar;43+ repos&rpar;<br/>bcgov org &lpar;public&rpar;<br/><br/><i>Support: Microsoft &lpar;SLA&rpar;</i>"]:::external

    %% ── Common Components ──
    subgraph CommonComponents["🔧 BC Gov Common Components — Shared Services"]
        direction LR
        CSS["<b>CSS</b><br/>Single Sign-On"]:::shared
        CHES["<b>CHES</b><br/>Email Service"]:::shared
        CHEFS["<b>CHEFS</b><br/>Forms Service"]:::shared
    end

    %% ── Connections ──
    Users -->|"register for courses"| ELM
    Users -->|"take courses"| Moodle
    Users <-->|"browse catalog"| Hub
    Users -->|"access protected content"| Content
    Users -->|"access public content"| PublicSite
    ABCs -->|"public content only"| PublicSite

    ELM <-->|"enrolments &<br/>completions"| CData
    CData -->|"demographics &<br/>enrolments"| Moodle
    CData -->|"demographics &<br/>enrolments"| LSApp

    Moodle -->|"completions"| CData
    Moodle -.->|"auth"| CSS

    LSApp -->|"JSON feed"| Hub
    LSApp -->|"email"| CHES
    LSApp -->|"pulls form data"| CHEFS
    LSApp -->|"source control"| GitHub
    LSApp -->|"demographics API"| CData

    Content -.->|"assets referenced<br/>by Moodle courses"| Moodle
    Moodle ~~~Content
    Moodle -->|"source control"| GitHub
```

---

## Legend

| Color | Meaning |
|-------|---------|
| 🟦 Blue | **CLB owned and operated** |
| 🟪 Purple | **CLB + partner support** |
| 🟩 Green | **External vendor or PSA-managed** |
| 🟧 Orange | **BC Gov shared services** |
| 🟥 Red | **Support ownership unclear** |

---

## Systems at a Glance

| System | Purpose | Supported By | Hosted On |
|--------|---------|-------------|-----------|
| **PeopleSoft ELM** | Course registration portal | TES, Oracle | Oracle Cloud (managed) |
| **Moodle LMS** | Learning management system | CLB + TES (HA) | BC Gov Private Cloud (OpenShift) — Bitnami legacy images |
| **Kepler** | Document server + LSApp | CLB + ADSL | Windows/IIS VM, Kamloops DC |
| **LearningHUB** | Public learning catalog | PSA (not CLB) | BC Gov Private Cloud (OpenShift) |
| **CData/ODS/Datamart** | API bridge Endpoints (ELM ↔ Moodle) | TES | OpenShift (?) |
| **PDP** | Performance Development Platform | TES | BC Gov Private Cloud (OpenShift) — Bitnami legacy images |
| **GitHub** | Source control, CI/CD | Microsoft (enterprise SLA) | GitHub Cloud |
| **CHES** | Email sending service | Common Components team | BC Gov shared services |
| **CHEFS** | Form builder (evals, signups) | Common Components team | BC Gov shared services |
| **CSS** | Authentication (SSO) | Common Components team | BC Gov shared services |

---

## Detailed System Profiles

### PeopleSoft ELM

- **Role**: Primary course registration portal for all BC Public Service employees
- **What it does**: Manages learner registrations, waitlists, completions, and learning history
- **What it doesn't do**: Does not serve or manage most course content* — though some SCORM completion components are stored directly on the ELM server
- **Support**: TES and Oracle
- **Hosting**: Oracle Cloud (managed service)
- **Integrations**: CData/ODS/Datamart API (enrolment and completion data flows to/from Moodle and LSApp)

*\*Most course content is served by Moodle, Kepler, or external platforms — ELM primarily handles registration, tracking, and some SCORM completion components.*

### Moodle LMS

- **Role**: Self-hosted learning management system for delivering online courses
- **Support**: CLB (administration, content) + TES (high availability, infrastructure)
- **Hosting**: BC Gov Private Cloud (OpenShift)
- **Authentication**: Common Single Sign-on (CSS)
- **Key integration**: Custom plugin that bridges enrolments from ELM and sends completion information back to ELM
- **Content dependencies**: Many courses utilize Kepler to serve common document assets (PDFs, videos, SCORM packages)
- **Risk — Bitnami legacy images**: The Moodle deployment on OpenShift uses Bitnami container images that are no longer actively maintained. This creates a significant risk for security patching, PHP version updates, and long-term supportability

### Kepler (Windows/IIS VM)

- **Role**: Document server hosting course content and the LSApp course management application
- **Support**: CLB (internal) + ADSL (infrastructure, out of Kamloops Datacentre)
- **Hosting**: Windows Server 2016, IIS, 16GB RAM, Kamloops DC
- **Two sides**:
  - **Public**: Unrestricted access to general learning content
  - **IDIR-restricted**: Protected content for authenticated government employees
- **Key components**:
  - `/learning/` — 48GB of course content files (HTML courses, media, documents)
  - `/lsapp/` — LSApp (lsapp5000) course management application
- **LSApp connects to**: GitHub, CHES, CHEFS, Datamart API, LearningHUB (JSON feed)
- **Migration note**: Being assessed for migration to OpenShift (see [OpenShift migration assessment](../migration-and-platform/openshift-migration.md))

### CData / ODS / Datamart API

- **Role**: API connection between PeopleSoft ELM and downstream systems (Moodle, LSApp)
- **Support**: TES
- **Hosting**: OpenShift (unconfirmed)
- **Provides**: Employee demographics, course enrolment data, completion data
- **Consumers**: Moodle (via custom plugin), LSApp (people audit, team assignment, onboarding)
- **Note**: Hosting platform not yet confirmed — believed to be OpenShift

### LearningHUB

- **Role**: Public-facing learning catalog (WordPress)
- **Support**: PSA — **not supported by CLB**
- **Hosting**: BC Gov Private Cloud (OpenShift)
- **Data source**: Consumes a JSON feed published by LSApp

### GitHub

- **Role**: Source control, CI/CD, issue tracking
- **Support**: Microsoft (enterprise-level SLA)
- **Organizations**:
  - **PSA CLB** — 43+ private repositories for CLB-specific applications
  - **bcgov** — Public repositories for applications running on OpenShift

### Common Components (BC Gov Shared Services)

| Service | Purpose | Used By |
|---------|---------|---------|
| **CSS** (Common SSO) | IDIR/BCeID authentication | Moodle, LSApp |
| **CHES** (Common Hosted Email) | Sending emails | LSApp (newsletters, notifications, admin alerts) |
| **CHEFS** (Common Hosted Forms) | Online forms | Evaluation forms, newsletter subscriptions |

---

## Support Responsibility Summary

| Responsibility Level | Systems |
|---------------------|---------|
| **CLB owns and operates** | LSApp, Kepler content, Moodle (admin/content) |
| **CLB + partner support** | Moodle (TES for HA), Kepler (ADSL for infra), CData/ODS (TES), PDP (TES) |
| **PSA but not CLB** | LearningHUB |
| **External vendor** | PeopleSoft ELM (Oracle), GitHub (Microsoft) |
| **BC Gov shared services** | CSS, CHES, CHEFS |

---

## Open Questions

1. **CData/ODS/Datamart hosting**: Confirmed TES supports this service. Hosting believed to be OpenShift but not yet verified.
2. **Kepler migration**: As Kepler moves to OpenShift, how do the `/learning/` folder dependencies (Moodle course links, direct browser access) get maintained?
3. **LearningHUB coordination**: Since PSA supports LearningHUB but CLB publishes the JSON feed it consumes, who is the escalation path when data issues arise?
