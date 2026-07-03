<?php

/**
 * Site Map & Access Audit (super-only).
 *
 * Renders every routable page grouped by area, with the access level each page
 * enforces for itself — derived live from the code by includes/sitemap_service.php.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sitemap_service.php';

// Super users only — this exposes the full route + access surface.
requireAuth(true);

$map = buildAccessSiteMap();
$summary = $map['summary'];
$unguarded = $map['unguarded'];

// Order the summary chips by access rank so they read least → most privileged.
$summaryOrder = ['unguarded', 'user', 'admin', 'super', 'partner', 'public', 'onboarding', 'cli', 'fragment', 'infra'];

$page_title = 'Site Map & Access Audit';
include __DIR__ . '/../includes/header.php';
$base = APP_BASE_PATH;
?>
<div class="container-fluid py-4">
    <div class="row justify-content-center">
        <div class="col-xxl-10">

            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div>
                        <h1 class="mb-2"><i class="bi bi-diagram-3"></i> Site Map &amp; Access Audit</h1>
                        <p class="text-body-secondary mb-0">
                            Every page in the app, grouped by area, with the access level it enforces for itself.
                        </p>
                    </div>
                    <a href="<?= $base ?>/settings/" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-arrow-left"></i> Settings
                    </a>
                </div>
                <details class="mt-3">
                    <summary class="text-body-secondary small">How this is derived</summary>
                    <p class="text-body-secondary small mt-2 mb-0">
                        Access is enforced <strong>per file</strong> in this codebase — there is no central route registry.
                        This map reads each page's own guard directly: its top-level <code>requireAuth()</code> level,
                        or the auth realm its sub-app uses (partner login, access code, bearer token, CLI-only, etc.).
                        Because it reads the source of truth, it cannot drift from what is actually enforced.
                        "Notes" flag stricter pockets inside a page (e.g. super-only actions on an otherwise user-level page).
                        Scanned <?= htmlspecialchars($map['scanned_at']) ?>.
                    </p>
                </details>
            </div>

            <?php if (!empty($unguarded)) : ?>
                <div class="alert alert-danger" role="alert">
                    <h2 class="h6 alert-heading"><i class="bi bi-exclamation-triangle-fill"></i> <?= count($unguarded) ?> page(s) with no guard found</h2>
                    <p class="mb-2 small">These routable pages declared no <code>requireAuth()</code> or other recognised guard. Review each — it may be an intentional public endpoint or a missing check.</p>
                    <ul class="mb-0 small">
                        <?php foreach ($unguarded as $u) : ?>
                            <li><code><?= htmlspecialchars($u) ?></code></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <!-- Legend + counts -->
            <div class="card mb-4">
                <div class="card-body">
                    <h2 class="h6 card-title text-body-secondary text-uppercase mb-3">Access levels</h2>
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach ($summaryOrder as $kind) :
                            if (empty($summary[$kind])) {
                                continue;
                            }
                            $meta = SITEMAP_KINDS[$kind]; ?>
                            <span class="badge rounded-pill <?= $meta['badge'] ?> fw-normal py-2 px-3">
                                <?= htmlspecialchars($meta['label']) ?>
                                <span class="ms-1 opacity-75">&times; <?= (int) $summary[$kind] ?></span>
                            </span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Per-area tables -->
            <?php foreach ($map['groups'] as $group) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><?= htmlspecialchars($group['label']) ?></h2>
                        <span class="badge bg-body-secondary text-body-secondary rounded-pill"><?= count($group['pages']) ?></span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="text-body-secondary">
                                <tr>
                                    <th scope="col" class="ps-3" style="width: 40%;">Page</th>
                                    <th scope="col" style="width: 22%;">Access</th>
                                    <th scope="col">Notes</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($group['pages'] as $p) :
                                    $muted = in_array($p['kind'], ['fragment', 'infra', 'cli'], true); ?>
                                    <tr<?= $muted ? ' class="text-body-secondary"' : '' ?>>
                                        <td class="ps-3">
                                            <code class="<?= $muted ? 'text-body-secondary' : 'text-body' ?>"><?= htmlspecialchars($p['path']) ?></code>
                                        </td>
                                        <td>
                                            <span class="badge rounded-pill <?= $p['badge'] ?> fw-normal">
                                                <?= htmlspecialchars($p['access']) ?>
                                            </span>
                                        </td>
                                        <td class="small text-body-secondary">
                                            <?= $p['notes'] ? htmlspecialchars(implode(' · ', $p['notes'])) : '<span class="opacity-50">—</span>' ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>

        </div>
    </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
