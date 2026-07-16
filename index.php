<?php

/**
 * Dashboard — a thin dispatcher over the widget system (#264).
 *
 * Pre-#264 this file was 1,254 lines: ~36 queries in a prologue (7 of which
 * were dead — computed on every request and never rendered), then ~17 sections
 * hardcoded in a fixed order, identical for everyone. Widgets now live one per
 * file under includes/dashboard/, the person's layout comes from
 * people.dashboard_widgets, and only the enabled widgets' loaders run.
 *
 * Layers:
 *   includes/dashboard_widgets.php  pure registry + layout encode/decode/resolve
 *   includes/dashboard_service.php  persistence (the only toucher of the column)
 *   includes/dashboard_render.php   loader/partial dispatch + shared loaders
 *   includes/dashboard_editor.php   the layout editor form
 *   includes/dashboard/_<slug>.php  one load + one render function per widget
 */

require_once __DIR__ . '/includes/auth.php';
$page_title = 'Dashboard';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/class_calendar.php';
require_once __DIR__ . '/includes/vacation_service.php';
require_once __DIR__ . '/includes/dashboard_render.php';
require_once __DIR__ . '/includes/dashboard_service.php';
require_once __DIR__ . '/includes/dashboard_editor.php';

requireAuth();

$currentUser = getCurrentUser();
$base = APP_BASE_PATH;
$idir = (string)($currentUser['idir'] ?? '');

$ctx = [
    'base'       => $base,
    'user'       => $currentUser,
    'weekOffset' => (int)($_GET['week'] ?? 0),
    'tax'        => (string)($_GET['tax'] ?? 'audiences'),
];

// --- htmx fragment paths -------------------------------------------------
// Pre-#264 these ran the entire 28-query prologue and then threw the whole page
// away with ob_end_clean() to return a single card. Now they load and render
// exactly one widget, so no buffering is involved at all.
//
// The calendar is checked first deliberately: a request carrying both ?week=
// and ?tax= sets both flags, and pre-#264 the calendar won by virtue of being
// the earlier section in the file. Preserved rather than "fixed" — it is a real
// behaviour, and this refactor is not the place to change it.
if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
    if (isset($_GET['week'])) {
        dashboardRenderWidget($db, 'week-calendar', $ctx);
        exit;
    }
    if (isset($_GET['tax'])) {
        dashboardRenderWidget($db, 'course-taxonomy', $ctx);
        exit;
    }
}

// --- Layout editor actions ------------------------------------------------
$editorLayout = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    if (isset($_POST['reset'])) {
        $result = resetDashboardLayout($db, $idir);
        redirectWithFlash($base . '/', $result['message'], $result['type']);
    }

    // The editor form carries its own working set (every tile holds a hidden
    // widgets[] input, disabled in the palette), so each action recomputes from
    // the POST rather than from the database. Nothing is persisted until Save.
    // widgets[] submits in DOM order, so the working set already carries the
    // order — a chevron move and a drag are the same edit expressed the same way.
    // There is no separate position map for Save to apply or forget.
    $working = resolveDashboardLayout($_POST, null)['layout'];

    if (isset($_POST['save'])) {
        $result = saveDashboardLayout($db, $idir, $working);
        redirectWithFlash($base . '/', $result['message'], $result['type']);
    }

    // add / remove / move are intermediate steps for the no-JS path (with JS they
    // are DOM moves and never reach the server). They re-render rather than
    // redirect, which is not PRG — safe here because each is idempotent:
    // normalizeDashboardLayout() dedupes so a refresh re-adds nothing, removing an
    // absent widget is a no-op, and a move at either edge is a no-op.
    if (isset($_POST['remove_all'])) {
        $working = [];
    } elseif (isset($_POST['add']) && is_string($_POST['add'])) {
        $working[] = ['slug' => $_POST['add'], 'width' => null];
        $working = normalizeDashboardLayout($working);
    } elseif (isset($_POST['remove']) && is_string($_POST['remove'])) {
        $removed = $_POST['remove'];
        $working = array_values(array_filter(
            $working,
            static fn (array $item): bool => $item['slug'] !== $removed
        ));
    } elseif (isset($_POST['move_up']) && is_string($_POST['move_up'])) {
        $working = dashboardMoveWidget($working, $_POST['move_up'], 'up');
    } elseif (isset($_POST['move_down']) && is_string($_POST['move_down'])) {
        $working = dashboardMoveWidget($working, $_POST['move_down'], 'down');
    }

    $editorLayout = $working;
}

$flash = getFlash();

$layout = resolveDashboardLayout([], getDashboardLayoutRaw($db, $idir))['layout'];

// The editor renders full-page on ?edit=1 (the no-JS path and the <dialog>
// fallback) and after an intermediate POST. Otherwise it rides along inside a
// <dialog> on the dashboard, which costs no queries — only registry lookups.
$showEditorPage = $editorLayout !== null || isset($_GET['edit']);
$editorLayout = $editorLayout ?? $layout;

require_once 'includes/header.php';
?>

<div class="container-fluid mt-4">
    <?php if ($flash) : ?>
        <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible" role="alert">
            <?= htmlspecialchars($flash['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($showEditorPage) : ?>
        <?php renderDashboardEditor($editorLayout, dashboardAvailableWidgets($editorLayout), $ctx); ?>
    <?php else : ?>
        <div class="position-relative mb-3">
            <h1 class="mb-0 text-center">Corporate Learning Branch</h1>
            <div class="position-absolute top-0 end-0">
                <a href="<?= $base ?>/?edit=1" class="btn btn-sm btn-outline-secondary" data-dashboard-editor-open>
                    <i class="bi bi-gear me-1" aria-hidden="true"></i> Customize
                </a>
            </div>
        </div>

        <?php dashboardRenderLayout($db, $layout, $ctx); ?>

        <dialog id="dashboard-editor-dialog" class="dashboard-editor-dialog" aria-label="Customize dashboard">
            <?php renderDashboardEditor($editorLayout, dashboardAvailableWidgets($editorLayout), $ctx); ?>
        </dialog>
    <?php endif; ?>
</div>

<?php // Per-page, per assets/vendor/codemirror/README.md's rule: keep it scoped to its feature. ?>
<script src="<?= $base ?>/assets/js/dashboard-editor.js?v=<?= @filemtime(__DIR__ . '/assets/js/dashboard-editor.js') ?: '0' ?>" defer></script>

<?php require_once 'includes/footer.php'; ?>
