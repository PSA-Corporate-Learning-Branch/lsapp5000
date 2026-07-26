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
<div class="container-fluid">
    <div class="row gx-0">
        <aside class="app-sidebar col-md-3 bg-body-tertiary border-end" id="docsEditSidebar">
            <div class="app-sidebar-inner p-4">
                <div class="d-grid gap-2 mb-4">
                    <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($path) ?>"
                       class="btn btn-sm btn-outline-secondary text-start">
                        <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to viewer
                    </a>
                </div>

                <div class="small fw-semibold mb-2">
                    <i class="bi bi-gear me-1" aria-hidden="true"></i>Page settings
                </div>

                <details class="mb-2">
                    <summary class="text-warning small" style="cursor: pointer;">
                        <i class="bi bi-arrows-move me-1" aria-hidden="true"></i>Move or rename this page
                    </summary>
                    <div class="alert alert-warning mt-2">
                        <p class="mb-2 small">
                            Renames or moves the file. GitHub records this as a create at the
                            new path plus a delete at the old path; the in-app history will
                            show two audit rows. Internal markdown links to this page will not
                            be updated automatically.
                        </p>
                        <form method="post" action="<?= $base ?>/documentation/rename.php">
                            <?= csrfField() ?>
                            <input type="hidden" name="path" value="<?= htmlspecialchars($path) ?>">
                            <input type="hidden" name="expected_sha" value="<?= htmlspecialchars($upstreamSha) ?>">
                            <div class="mb-2">
                                <label for="new_path" class="form-label small mb-1">New path</label>
                                <input type="text" class="form-control form-control-sm" id="new_path" name="new_path"
                                       placeholder="docs/folder/new-name.md"
                                       value="<?= htmlspecialchars($path) ?>">
                                <div class="form-text">Must start with <code>docs/</code> and end with <code>.md</code>.</div>
                            </div>
                            <button type="submit" class="btn btn-sm btn-warning">Move/rename</button>
                        </form>
                    </div>
                </details>

                <details>
                    <summary class="text-danger small" style="cursor: pointer;">
                        <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete this page
                    </summary>
                    <div class="alert alert-danger mt-2">
                        <p class="mb-2 small">
                            Deleting commits a removal to GitHub <code>main</code> immediately and
                            removes the page from the local mirror. The page can be restored from
                            GitHub history via the GitHub UI, but there is no in-app undo.
                        </p>
                        <form method="post" action="<?= $base ?>/documentation/delete.php">
                            <?= csrfField() ?>
                            <input type="hidden" name="path" value="<?= htmlspecialchars($path) ?>">
                            <input type="hidden" name="expected_sha" value="<?= htmlspecialchars($upstreamSha) ?>">
                            <input type="hidden" name="confirmed" value="1">
                            <button type="submit" class="btn btn-sm btn-danger">
                                Yes, delete <code><?= htmlspecialchars($path) ?></code>
                            </button>
                        </form>
                    </div>
                </details>
            </div>
        </aside>

        <div class="col p-3 p-md-4">
            <button class="btn btn-outline-secondary app-sidebar-toggle mb-3" type="button"
                    data-sidebar-target="#docsEditSidebar" aria-expanded="true" aria-controls="docsEditSidebar"
                    aria-label="Toggle sidebar">
                <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
            </button>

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
                                      data-easymde-min-height="500px"
                                      data-easymde-html-paste="<?= $base ?>/documentation/convert-html.php"
                                      data-easymde-csrf="<?= htmlspecialchars(generateCSRFToken()) ?>"><?= htmlspecialchars($upstreamContent) ?></textarea>
                            <div class="form-text">
                                <i class="bi bi-clipboard-plus me-1" aria-hidden="true"></i>
                                Paste content copied from a web page and it will be converted to Markdown automatically.
                            </div>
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
    </div>
</div>

<?php include __DIR__ . '/_sidebar_toggle.php'; ?>
<?php include __DIR__ . '/../includes/easymde.php'; ?>
