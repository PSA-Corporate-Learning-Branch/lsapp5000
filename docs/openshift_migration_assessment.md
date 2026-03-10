# Migration Assessment: Windows Server / IIS to OpenShift (BC Gov Private Cloud)

**Date:** 2026-03-04
**Prepared by:** Corporate Learning Branch, Learning Solutions
**Status:** Research / Discovery

---

## 1. Executive Summary

This document assesses the effort required to migrate the Corporate Learning web infrastructure from a Windows Server 2016 / IIS environment to the BC Gov Private Cloud (OpenShift) platform. The current environment hosts three tightly coupled web properties that share a filesystem, a PHP runtime, and an Active Directory-integrated authentication layer. The migration involves significant architectural decisions beyond simply containerizing the application code.

The primary application, **lsapp5000**, is a PHP 8.4 / SQLite course management system that will replace the legacy **lsapp** application. lsapp5000 will serve the same role as the legacy app: managing course data, publishing content to both authenticated and public-facing directories, and providing forms and tools that integrate across all three web properties.

---

## 2. Current Environment

### 2.1 Server Infrastructure

- **Platform:** Windows Server 2016 with IIS
- **Authentication:** IIS integrated Windows Authentication against Active Directory
- **Auth mechanism:** HTTP Basic Auth; IIS sets `$_SERVER["REMOTE_USER"]` in `IDIR\USERNAME` format (e.g., `IDIR\AHAGGETT`)
- **Disk usage:** Approximately 100 GB, predominantly video files served as eLearning course content

### 2.2 Web Properties

The server hosts three distinct web properties differentiated by hostname and IIS Application Pool:

| Property                 | URL                                               | Auth                        | Purpose                                                        |
| ------------------------ | ------------------------------------------------- | --------------------------- | -------------------------------------------------------------- |
| **lsapp** (management)   | `https://gww.bcpublicservice.gov.bc.ca/lsapp/`    | AD + allowlist              | Course management application; restricted to authorized staff  |
| **learning** (protected) | `https://gww.bcpublicservice.gov.bc.ca/learning/` | AD (any authenticated user) | eLearning course content, partner forms, resource review tools |
| **learn** (public)       | `https://learn.bcpublicservice.gov.bc.ca/`        | None                        | Public-facing course catalog and open-access content           |

All three properties run on the same physical server and share a single filesystem. IIS App Pools provide process-level isolation and hostname separation, but the PHP runtime can read and write across all three directory trees.

### 2.3 Authentication Model

Authentication is handled entirely by IIS at the server level:

1. **Server-wide AD integration:** Any request to the `gww.bcpublicservice.gov.bc.ca` host triggers IIS Windows Authentication. Once authenticated, the user can access any resource under that host without re-authenticating.
2. **lsapp access control:** The management app reads `$_SERVER["REMOTE_USER"]`, strips the `IDIR\` prefix, and checks the resulting username against an allowlist to determine whether the user has management access.
3. **learning/ access:** Protected by the same server-wide AD auth. Any authenticated government employee can access course content. No additional access checks are applied to the content itself.
4. **learn (public):** Served under a separate hostname with no authentication. Accessible to anyone on the internet.
5. **Static content:** The eLearning courses in `learning/` are a mix of static HTML and PHP. The static HTML courses cannot have authentication logic injected into them. Auth is enforced at the IIS layer, not the application layer.

### 2.4 Filesystem Coupling

The three properties are deeply intertwined via the shared filesystem:

```
E:\WebSites\Prod\BCPSA\Intranet\wwwroot\
├── lsapp/                        ← management app (lsapp5000 will replace this)
│   ├── inc/lsapp.php             ← core bootstrap, defines LOGGED_IN_IDIR
│   ├── data/                     ← CSV/JSON data files
│   ├── course-feed/              ← publishing scripts
│   └── ...
│
├── learning/                     ← protected eLearning content
│   ├── hub/
│   │   ├── partners/
│   │   │   ├── course-form.php   ← includes ../../../lsapp/inc/lsapp.php
│   │   │   └── process.php       ← writes to lsapp/data/partners.json
│   │   ├── courses/              ← generated HTML by lsapp publishing scripts
│   │   └── templates/
│   ├── coursework/
│   │   ├── includes/header.php   ← shared coursework includes
│   │   └── courses/              ← PHP-based courses using local includes
│   ├── resource-review/          ← includes ../../lsapp/inc/lsapp.php
│   └── [dozens of course folders with static HTML, video, SCORM packages, etc.]
│
E:\WebSites\lsapp-data\           ← intermediate staging directory
│   ├── *.json                    ← published JSON feeds
│   └── openaccess/*.php          ← generated PHP pages with access code checks
│
E:\WebSites\NonSSOLearning\       ← public site root (learn.bcpublicservice.gov.bc.ca)
    └── learning-hub/             ← symlinked to lsapp-data content
        ├── *.json                ← public course/partner JSON feeds
        ├── *.xml                 ← RSS feeds
        └── openaccess/*.php      ← public course pages (generated by lsapp)
```

### 2.5 Cross-Property Dependencies

| Dependency                      | Description                                                                                                                                                                                 |
| ------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **learning → lsapp**            | PHP files in `learning/` include lsapp core functions via relative paths (e.g., `require('../../../lsapp/inc/lsapp.php')`). These includes provide authentication, layout, and data access. |
| **lsapp → learning**            | lsapp publishing scripts generate HTML/PHP files and write them into `learning/hub/courses/` using `file_put_contents()` and `mkdir()`.                                                     |
| **lsapp → learn (public)**      | lsapp generates JSON feeds and PHP pages, copies them to an intermediate directory (`lsapp-data/`), and the public site symlinks to that directory.                                         |
| **learning forms → lsapp data** | The partner course request form at `learning/hub/partners/course-form.php` writes directly to lsapp's data store (courses table / CSV).                                                     |
| **Shared PHP includes**         | Coursework pages use `$_SERVER['DOCUMENT_ROOT']` to resolve paths to shared includes across directories (e.g., `$_SERVER['DOCUMENT_ROOT'] . '\learning\coursework\includes\\'`).            |
| **$_SERVER["REMOTE_USER"]**     | Used throughout all three properties for user identification. Every PHP file that needs to know who the user is reads this IIS-provided variable.                                           |

### 2.6 Content Profile

The `learning/` directory contains:

- **Several dozen eLearning course folders** with extreme variance in structure
- **Static HTML courses** — cannot be modified to add auth checks
- **PHP-based courses** (~12) — use `include`/`require` to pull in shared headers, footers, and lsapp core functions
- **Video files** — the bulk of the ~100 GB disk usage
- **SCORM packages, PDFs, images, and other course assets**

The `learn/` (public) directory contains:

- **Generated JSON feeds** — course catalog and partner data, consumed by external systems
- **Generated PHP pages** — open-access course pages with embedded access code validation
- **RSS/XML feeds** — course changes, requested courses, partner requests
- All content in this directory is **generated or copied by lsapp**, not manually maintained

---

## 3. Target Environment

### 3.1 BC Gov Private Cloud (OpenShift)

- **Platform:** Red Hat OpenShift Container Platform (Silver or Gold cluster)
- **Storage:** NetApp-backed Persistent Volume Claims (PVCs); supports ReadWriteMany (RWX) access mode
- **Authentication:** BC Gov Common Single Sign-On (Keycloak) via OIDC/OAuth2
- **Networking:** OpenShift Routes for ingress; can map custom hostnames

### 3.2 Authentication on OpenShift

IIS integrated Windows Authentication has no direct equivalent on OpenShift. The replacement is **BC Gov Common SSO (Keycloak)**, which provides:

- OIDC/OAuth2 authentication against the BC Gov IDIR identity provider
- Browser-based login flow (redirect to Keycloak login page, return with token)
- JWT tokens containing user identity (IDIR username, email, roles)

The `$_SERVER["REMOTE_USER"]` variable will no longer be populated by the web server. A replacement mechanism is required (see Section 4.3).

---

## 4. Migration Challenges

### 4.1 Challenge: Protecting Static Content Behind Authentication

**Problem:** The `learning/` directory contains static HTML courses that cannot be modified. On IIS, authentication is enforced at the server level before content is served. On OpenShift, there is no equivalent "server-wide auth gate" unless one is explicitly configured.

**Options:**

| Option                    | Approach                                                                                                                                                                                                     | Pros                                                                                                                                | Cons                                                       |
| ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------- |
| **A. oauth2-proxy**       | Deploy [oauth2-proxy](https://github.com/oauth2-proxy/oauth2-proxy) as a reverse proxy in front of nginx. All requests to `learning/` must pass through oauth2-proxy, which handles the Keycloak login flow. | Well-established pattern on BC Gov OpenShift. Content is never modified. "Log in once, access everything" works via session cookie. | Adds a container to manage. Slightly more complex routing. |
| **B. nginx auth_request** | nginx `auth_request` directive makes a subrequest to lsapp5000 before serving any file from `learning/`. lsapp5000 checks the session and returns 200 or 401.                                                | Single auth mechanism for both the app and the content. Closer to current IIS model.                                                | Couples content availability to lsapp5000 uptime.          |
| **C. Shared cookie**      | lsapp5000 handles Keycloak login and sets a signed session cookie. nginx checks for the cookie before serving `learning/` content using a Lua module or similar.                                             | Single login flow.                                                                                                                  | Requires custom cookie validation logic in nginx.          |

**Recommendation:** Option A (oauth2-proxy) is the most proven approach on the BC Gov platform and does not require custom code. It can be configured to use the same Keycloak realm as lsapp5000, so users who log into the management app are already authenticated for the content.

### 4.2 Challenge: Shared Filesystem Across Three Properties

**Problem:** lsapp needs to write files into both the `learning/` and `learn/` (public) directories using PHP file functions (`file_put_contents`, `copy`, `mkdir`). On the current server this works because everything is on one disk. On OpenShift, separate deployments do not share filesystems by default.

**Approach:** Use **ReadWriteMany (RWX) PVCs** (available on BC Gov Silver/Gold clusters via NetApp Trident storage). Mount the same PVCs into multiple pods:

```
PVC: learning-content (RWX, ~5-8 GB with video offloaded to COMS/S3)
  ├── Mounted read-write in lsapp5000 pod (for publishing/writing)
  └── Mounted read-only in content-server pod (for serving)

PVC: public-content (RWX, ~1-2 GB with video offloaded to COMS/S3)
  ├── Mounted read-write in lsapp5000 pod (for publishing/writing)
  └── Mounted read-only in public-server pod (for serving)
```

**Considerations:**

- With video files offloaded to COMS/S3 (see Section 4.6), PVC storage requirements drop to an estimated 5-10 GB total, well within default OpenShift quotas.
- The intermediate staging directory (`lsapp-data/`) and symlink pattern used on Windows can be simplified on OpenShift — lsapp5000 can write directly to the public content PVC.

### 4.3 Challenge: Replacing $_SERVER["REMOTE_USER"]

**Problem:** Every PHP file that needs user identity reads `$_SERVER["REMOTE_USER"]`, which is populated by IIS Windows Authentication. This variable will not exist on OpenShift.

**Approach for lsapp5000:** Integrate directly with Keycloak via OAuth2/OIDC in the application. After the Keycloak login flow completes, the user's IDIR is available from the JWT token claims. Store it in the PHP session:

```php
// After OAuth2 callback:
$_SESSION['REMOTE_USER'] = $keycloakTokenClaims['idir_username'];

// Compatibility shim for legacy code:
$_SERVER['REMOTE_USER'] = $_SESSION['REMOTE_USER'];
```

**Approach for PHP courses in learning/:** If using oauth2-proxy (Option A above), configure it to pass the authenticated user's identity as a request header (e.g., `X-Forwarded-User`). Then nginx passes this header to PHP-FPM, and a shared PHP include maps it:

```php
// In a shared bootstrap included by all PHP courses:
$_SERVER['REMOTE_USER'] = $_SERVER['HTTP_X_FORWARDED_USER'] ?? '';
```

This preserves backward compatibility with existing course PHP code that reads `$_SERVER["REMOTE_USER"]`.

### 4.4 Challenge: PHP Courses with Cross-Directory Includes

**Problem:** PHP-based courses in `learning/` include lsapp core functions via relative paths (e.g., `require('../../../lsapp/inc/lsapp.php')`) or `$_SERVER['DOCUMENT_ROOT']`-based absolute paths. These paths must resolve correctly inside the container.

**Approach:** Structure the container filesystem to mirror the current server layout:

```
Container filesystem:
/var/www/html/                    ← DOCUMENT_ROOT
├── lsapp/                       ← lsapp5000 app code (from image or volume)
│   └── includes/                ← core includes
├── learning/                    ← mounted from learning-content PVC
│   ├── hub/partners/form.php    ← can include ../../lsapp/includes/...
│   └── coursework/includes/     ← shared coursework includes
└── learn/                       ← mounted from public-content PVC
```

If the relative path structure inside the container matches the production server, existing `require()` and `include()` statements will resolve without modification. The key is preserving the directory hierarchy rather than changing the PHP code.

**Considerations:**

- Windows-style path separators (`\`) in existing code (e.g., `$_SERVER['DOCUMENT_ROOT'] . '\lsapp\inc\lsapp.php'`) will need to be changed to forward slashes for Linux. This affects a small number of files.
- `$_SERVER['DOCUMENT_ROOT']` will need to be set correctly in the nginx/PHP-FPM configuration.

### 4.5 Challenge: Publishing to the Public Site

**Problem:** lsapp currently generates PHP files (with embedded access code validation), JSON feeds, and RSS/XML feeds, then copies them to an intermediate directory. The public site symlinks to that directory. This two-step process exists because of IIS App Pool permission limitations.

**Approach on OpenShift:** The intermediate directory and symlink pattern are no longer necessary. lsapp5000 can write directly to the public content PVC:

```php
// Current (Windows, two-step):
file_put_contents('E:/WebSites/lsapp-data/openaccess/' . $slug . '.php', $content);
// Then a separate process copies from lsapp-data/ to the public root.

// OpenShift (direct):
file_put_contents('/var/www/html/learn/openaccess/' . $slug . '.php', $content);
```

The publishing paths in lsapp5000 need to be configurable rather than hardcoded to Windows paths. This is a code change in lsapp5000's publishing features (as they are implemented).

### 4.6 Challenge: Disk Space and Video Content

**Problem:** ~100 GB of content, predominantly video files, must be stored and served. PVC storage on OpenShift is more constrained and less performant for large media delivery than dedicated solutions.

**Recommended approach: Offload video to COMS / S3, keep everything else on PVC.**

The BC Gov [Common Object Management Service (COMS)](https://digital.gov.bc.ca/bcgov-common-components/common-object-management-service/) is a free common component that provides access-controlled S3 object storage. [BCBox](https://github.com/bcgov/bcbox) is its web UI for managing files and permissions. COMS is not a web hosting platform — it cannot serve HTML pages as a website — but it is well-suited for hosting video assets that are referenced by URL from course HTML.

**How this would work:**

1. Upload video files from `learning/` and `learn/` to COMS/S3 (organized by course folder).
2. Update `<video>` and `<source>` tags in course HTML to point to S3 URLs (either public URLs for open-access content, or presigned URLs for authenticated content).
3. Keep HTML, PHP, CSS, JS, images, PDFs, and other small course assets on the PVC where the web server can serve them normally.

**Impact on PVC sizing:** Video files are the bulk of the ~100 GB. With video offloaded, the PVC storage requirement drops to an estimated 5-10 GB — well within default OpenShift quotas and unlikely to require a quota increase.

**Access control for videos:** COMS supports per-file permissions. Videos for authenticated courses can be served via presigned S3 URLs (time-limited, generated by lsapp5000 or COMS API), while public course videos can be marked public in COMS for direct access. This maintains the current auth posture: authenticated content requires login, public content does not.

**Migration approach:** This can be done incrementally, course by course. Each course's video files are moved to S3 and the HTML references updated, while the course structure and all non-video assets remain on the PVC unchanged.

**Open questions:**
- COMS/S3 storage quotas are not publicly documented. Confirm with the [NRS Common Services team](https://bcgov.github.io/common-service-showcase/services/coms.html) that ~80-90 GB of video storage is within acceptable limits.
- Determine whether presigned URLs (time-limited) or COMS API-mediated access is the right model for authenticated video content.
- Some older courses may embed video paths in ways that are harder to update (e.g., Flash-based players, SCORM packages with hardcoded paths). An audit of video embedding patterns is needed before estimating the HTML update effort.

### 4.7 Challenge: Three Hostnames, Three Auth Postures

**Problem:** The current server uses IIS App Pools to serve three different hostnames with different authentication requirements from the same filesystem. On OpenShift, each hostname is typically a separate Route.

**Approach:** Deploy as either one pod with three Routes, or two/three pods sharing PVCs:

**Option A — Single pod, three Routes (recommended for initial migration):**

```
Pod: lsapp-all-in-one
├── Container: php-fpm     (PHP 8.4, serves all three sites)
├── Container: nginx       (routes requests based on hostname)
├── Container: oauth2-proxy (handles Keycloak auth for gww hostnames)
├── Volume: learning-pvc   (mounted at /var/www/html/learning/)
├── Volume: public-pvc     (mounted at /var/www/html/learn/)
└── Volume: app-storage    (SQLite DB, sync files, uploads)

Routes:
├── gww.../lsapp/     → nginx → oauth2-proxy → php-fpm (allowlist check in app)
├── gww.../learning/  → nginx → oauth2-proxy → php-fpm/static (any authenticated user)
└── learn.../         → nginx → php-fpm/static (no auth)
```

**Option B — Separate pods (more cloud-native, more complex):**

```
Pod 1: lsapp5000       (PHP app, writes to shared PVCs)
Pod 2: content-server   (PHP-FPM + nginx + oauth2-proxy, serves learning/)
Pod 3: public-server    (nginx + PHP-FPM, serves learn/, no auth)

All pods share: learning-pvc (RWX), public-pvc (RWX)
```

**Recommendation:** Option A for the initial migration. It most faithfully reproduces the current server architecture and avoids the complexity of coordinating shared PHP includes across separate pods. Decompose into separate pods later if scaling or resilience requirements demand it.

---

## 5. Effort Estimate

### 5.1 Work Breakdown

| Work Item                                | Effort                    | Complexity        | Notes                                                                                                                                                                           |
| ---------------------------------------- | ------------------------- | ----------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Keycloak SSO realm setup**             | 2-4 hrs                   | Low               | Request via BC Gov SSO self-service. Configure IDIR identity provider, create client(s).                                                                                        |
| **OAuth2/OIDC integration in lsapp5000** | 8-12 hrs                  | Moderate          | Implement OAuth2 login flow, session management, replace `$_SERVER["REMOTE_USER"]` usage. Must provide a compatibility shim for PHP courses that read this variable.            |
| **Container image build**                | 4-6 hrs                   | Moderate          | PHP 8.4 + extensions, nginx config with three virtual hosts, oauth2-proxy sidecar configuration.                                                                                |
| **OpenShift deployment manifests**       | 4-6 hrs                   | Moderate          | DeploymentConfig/Deployment, Services, Routes (three hostnames), PVC claims, ConfigMaps, Secrets.                                                                               |
| **Filesystem layout and PVC setup**      | 2-3 hrs                   | Low               | Create PVCs (~5-10 GB with video offloaded). Mirror directory structure from Windows server.                                                                                    |
| **Content migration (non-video)**        | 2-4 hrs                   | Low               | Copy HTML/PHP/CSS/JS/image/PDF assets from Windows server to PVCs via `oc rsync` or similar. ~5-10 GB without video.                                                            |
| **Video migration to COMS/S3**           | 4-8 hrs                   | Moderate          | Upload ~80-90 GB of video to COMS/S3 buckets. Update video `src` URLs in course HTML. Audit embedding patterns (some older courses may use non-standard video references).      |
| **Windows path separator fixes**         | 1-2 hrs                   | Low               | Find and replace `\` path separators with `/` in PHP courses that use `$_SERVER['DOCUMENT_ROOT']`-based paths. Limited to ~12 PHP courses.                                      |
| **Publishing path refactoring**          | 2-4 hrs                   | Low               | Replace hardcoded Windows paths (`E:\WebSites\...`) with configurable paths in lsapp5000 publishing features. Eliminate the intermediate staging directory and symlink pattern. |
| **nginx routing configuration**          | 3-4 hrs                   | Moderate          | Configure per-hostname auth behavior (oauth2-proxy for gww, passthrough for learn), PHP-FPM routing, static file serving.                                                       |
| **Testing and QA**                       | 8-12 hrs                  | Moderate          | Verify all three sites function correctly. Test auth flows, course content rendering, PHP includes, publishing workflows, file uploads.                                         |
| **DNS and certificate configuration**    | 2-3 hrs                   | Low               | Work with platform team and DNS administrators to point hostnames to OpenShift Routes. TLS certificates via OpenShift or external CA.                                           |
| **Total**                                | **~44-72 hrs (6-9 days)** | **Moderate-High** |                                                                                                                                                                                 |

### 5.2 Sequencing

```
Phase 1: Foundation (Week 1)
├── Request Keycloak realm from BC Gov SSO service
├── Request PVC quota increase from platform team
├── Build container image (PHP 8.4 + nginx)
└── Create OpenShift deployment manifests

Phase 2: Application (Week 2)
├── Implement OAuth2/OIDC login in lsapp5000
├── Implement $_SERVER["REMOTE_USER"] compatibility shim
├── Configure nginx routing for three hostnames
└── Configure oauth2-proxy sidecar

Phase 3: Content (Week 2-3)
├── Fix Windows path separators in PHP courses
├── Refactor publishing paths to be configurable
├── Migrate content from Windows server to PVCs
└── Verify course content rendering

Phase 4: Cutover (Week 3-4)
├── DNS cutover (or parallel running with split traffic)
├── Full QA across all three properties
├── Monitor and resolve issues
└── Decommission Windows server
```

---

## 6. Risk Assessment

| Risk                                                                  | Severity | Likelihood | Mitigation                                                                                                                                       |
| --------------------------------------------------------------------- | -------- | ---------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| **PHP course breakage** due to path differences                       | Medium   | Medium     | Mirror the directory structure exactly. Test every PHP course individually.                                                                      |
| **Auth disruption** for existing course links                         | High     | Medium     | Ensure oauth2-proxy session cookies work correctly for deep-linked course URLs. Test with bookmarked and externally-linked course URLs.          |
| **Video URL updates** break in older courses                          | Medium   | Medium     | Audit video embedding patterns before migration. Some SCORM packages or Flash-based players may have hardcoded paths that are difficult to update. |
| **COMS/S3 quota** insufficient for ~80-90 GB of video                 | Low      | Low        | Confirm with NRS Common Services team early. S3 has no practical per-object size limit; the question is the per-ministry bucket allocation.       |
| **$_SERVER["REMOTE_USER"] compatibility** breaks in unexpected places | Medium   | Medium     | Search all PHP files in `learning/` directory for REMOTE_USER references and test each one.                                                      |
| **External systems** linking to current URLs break                    | High     | High       | Coordinate DNS changes. Run old and new in parallel if possible. Set up redirects on the old server.                                             |
| **Content drift** during migration window                             | Low      | Medium     | Freeze content changes during cutover. Or implement a final rsync just before DNS switch.                                                        |

---

## 7. Decisions Required

Before migration work can begin, the following decisions need to be made:

1. **OpenShift cluster and namespace:** Silver or Gold? New namespace or existing?
2. **Single pod or multi-pod architecture:** Recommendation is single pod initially, but the platform team may have preferences.
3. **COMS/S3 for video:** Confirm storage quota with NRS Common Services team. Determine access model (presigned URLs vs. public) for authenticated vs. public video content.
4. **DNS transition strategy:** Hard cutover, or parallel running?
5. **Keycloak realm:** Standard realm, or custom realm with specific IDIR attribute mappings?
6. **Content freeze window:** How long can content updates be paused during cutover?
7. **lsapp5000 feature parity:** Which publishing features need to be implemented in lsapp5000 before migration, vs. which can be built after?

---

## 8. Assumptions

- lsapp5000 will replace the legacy lsapp application and will be used in the same way — managing course data, publishing content to both authenticated and public directories, and providing integrated forms and tools across all three web properties.
- The SQLite database remains the data store (PostgreSQL migration is assessed separately in `docs/postgresql_migration_assessment.md`).
- The BC Gov Common SSO (Keycloak) service is available and supports IDIR authentication.
- The platform team will grant PVC quota sufficient for ~100 GB of content.
- The `learning/` content (courses, videos, assets) is migrated as-is; no course content is rewritten or restructured as part of this migration.
- The ~12 PHP-based courses in `learning/` are maintained and will continue to function with minimal path fixes.

---

## 9. Conclusion

The migration is feasible but involves more than containerizing a single application. The core challenge is reproducing the shared-filesystem, multi-hostname, multi-auth-level architecture that IIS provides out of the box. On OpenShift this requires explicit configuration of PVCs, routing, and an authentication proxy — but all the necessary components are available and well-established on the BC Gov platform.

The recommended approach is a **single-pod deployment** that mirrors the current server layout, using **oauth2-proxy for authentication**, **RWX PVCs for shared content**, and a **$_SERVER["REMOTE_USER"] compatibility shim** to minimize changes to existing PHP course code. This preserves the tight coupling between lsapp5000 and the content directories while moving to a containerized, Keycloak-authenticated environment.

The estimated effort is **5-8 working days**, with the OAuth2 integration in lsapp5000 and the content migration / QA being the largest work items. The publishing path refactoring is minimal since lsapp5000 is still in active development and these features can be built with OpenShift-compatible paths from the start.
