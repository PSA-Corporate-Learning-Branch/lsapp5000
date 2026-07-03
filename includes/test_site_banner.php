<?php

/*
 * =============================================================================
 * TEST-SITE DATA-RESET BANNER  —  TEMPORARY, REMOVE BEFORE GO-LIVE
 * -----------------------------------------------------------------------------
 * Site-wide notice warning testers that settings/data-import.php ("Live Legacy
 * Import") periodically wipes this instance back to legacy production, erasing
 * anything added or changed here. It reads the timestamp that page records in
 * app_settings (which the importer deliberately never touches, so the record
 * survives the very reset it describes).
 *
 * TO REMOVE BEFORE GO-LIVE: delete this file, dismiss-test-banner.php, and the
 * single include line in includes/header.php (grep for 'test_site_banner').
 * =============================================================================
 */

// Honor a persisted dismissal (cookie set by dismiss-test-banner.php) so the
// notice stays hidden across page loads and refreshes once a tester closes it.
if (!empty($_COOKIE['tsb_dismissed'])) {
    return;
}

require_once __DIR__ . '/app_settings.php';

$__tsbBase = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$__tsbResetAt = getAppSetting('last_legacy_reset_at');

$__tsbWhen = '';
$__tsbRel = '';
if ($__tsbResetAt) {
    $__tsbTs = strtotime($__tsbResetAt);
    if ($__tsbTs !== false) {
        $__tsbWhen = date('D, M j \a\t g:i A', $__tsbTs);
        $__tsbDiff = time() - $__tsbTs;
        if ($__tsbDiff < 60) {
            $__tsbRel = 'just now';
        } elseif ($__tsbDiff < 3600) {
            $__m = (int) round($__tsbDiff / 60);
            $__tsbRel = 'about ' . $__m . ' minute' . ($__m === 1 ? '' : 's') . ' ago';
        } elseif ($__tsbDiff < 86400) {
            $__h = (int) round($__tsbDiff / 3600);
            $__tsbRel = 'about ' . $__h . ' hour' . ($__h === 1 ? '' : 's') . ' ago';
        } else {
            $__d = (int) floor($__tsbDiff / 86400);
            $__tsbRel = $__d . ' day' . ($__d === 1 ? '' : 's') . ' ago';
        }
    }
}
?>
<div class="alert alert-primary alert-dismissible border-0 rounded-0 mb-0 py-2 text-center" role="alert">
    <div class="container-fluid">
        <i class="bi bi-info-circle-fill me-1" aria-hidden="true"></i>
        <strong>Test site.</strong>
        <?php if ($__tsbWhen !== '') : ?>
            Last reset: <strong><?= htmlspecialchars($__tsbWhen) ?></strong> (<?= htmlspecialchars($__tsbRel) ?>).
        <?php endif; ?>
        A reset <strong>erases everything added or changed here</strong>. Treat anything you enter as temporary.
    </div>
    <form method="post" action="<?= htmlspecialchars($__tsbBase) ?>/dismiss-test-banner.php"
          hx-post="<?= htmlspecialchars($__tsbBase) ?>/dismiss-test-banner.php"
          hx-target="closest .alert" hx-swap="outerHTML" class="m-0">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken()) ?>">
        <button type="submit" class="btn-close"
                style="top:50%;transform:translateY(-50%);padding-top:0;padding-bottom:0;"
                aria-label="Dismiss notice"></button>
    </form>
</div>
