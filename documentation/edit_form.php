<?php

/**
 * Documentation edit form — admin-only, included from github-doc.php
 * when ?edit=1 is present.
 *
 * Expected variables in scope:
 *   $base, $path, $title, $docDirectory, $fresh
 */

if (!isset($fresh) || !$fresh['ok']) {
    $errorMsg = $fresh['message'] ?? 'Could not load the upstream document.';
    ?>
    <div class="container py-4">
        <div class="alert alert-danger">
            <strong>Could not open editor.</strong>
            <?= htmlspecialchars($errorMsg) ?>
        </div>
        <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($path) ?>"
           class="btn btn-outline-secondary">Back to viewer</a>
    </div>
    <?php
    return;
}

$upstreamContent = $fresh['data']['content'];
$upstreamSha = $fresh['data']['sha'];
$cachedDiffers = !empty($fresh['cached_differs']);

$bcSegments = explode('/', $docDirectory);
$bcCumulative = '';
?>
<div class="container py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/documentation/">Documentation</a></li>
            <?php foreach ($bcSegments as $i => $seg) :
                $bcCumulative .= ($bcCumulative !== '' ? '/' : '') . $seg;
                if ($i === 0 && $seg === 'docs') {
                    continue;
                }
                ?>
                <li class="breadcrumb-item">
                    <a href="<?= $base ?>/documentation/?dir=<?= urlencode($bcCumulative) ?>"><?= htmlspecialchars(ucwords(str_replace(['-', '_'], ' ', $seg))) ?></a>
                </li>
            <?php endforeach; ?>
            <li class="breadcrumb-item active"><?= htmlspecialchars($title) ?></li>
        </ol>
    </nav>

    <?php if ($cachedDiffers) : ?>
        <div class="alert alert-warning" role="alert">
            <strong>Upstream is ahead of our cache.</strong>
            This page was updated on GitHub after we last synced. You're editing the
            latest upstream version — your changes will overwrite whatever is currently
            on <code>main</code>.
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span class="text-body-secondary small">
                Editing <code><?= htmlspecialchars($path) ?></code>
            </span>
            <span class="text-body-secondary small">
                SHA: <code><?= htmlspecialchars($upstreamSha) ?></code>
            </span>
        </div>
        <div class="card-body">
            <form method="post" action="<?= $base ?>/documentation/save.php">
                <?= csrfField() ?>
                <input type="hidden" name="path" value="<?= htmlspecialchars($path) ?>">
                <input type="hidden" name="expected_sha" value="<?= htmlspecialchars($upstreamSha) ?>">

                <div class="mb-3">
                    <label for="doc_content" class="form-label visually-hidden">Markdown</label>
                    <textarea id="doc_content" name="content" class="form-control"
                              rows="24" data-easymde
                              data-easymde-min-height="500px"><?= htmlspecialchars($upstreamContent) ?></textarea>
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1" aria-hidden="true"></i>Save changes
                    </button>
                    <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($path) ?>"
                       class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/easymde.php'; ?>
