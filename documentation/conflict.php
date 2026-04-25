<?php

/**
 * Side-by-side conflict view — included from save.php when GitHub returns
 * 409 (someone edited the same file upstream after the editor was opened).
 *
 * Expected variables in scope:
 *   $base, $path, $upstream, $attempted
 */

?>
<div class="container py-4">
    <div class="alert alert-warning">
        <strong>Someone else edited this page upstream while you were editing.</strong>
        Compare the two versions below, then reload upstream to start over with the
        latest content.
    </div>

    <p class="text-body-secondary small mb-3">
        Path: <code><?= htmlspecialchars($path) ?></code>
    </p>

    <div class="row g-3">
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0">Latest on GitHub</h2>
                    <span class="text-body-secondary small">
                        SHA: <code><?= htmlspecialchars($upstream['sha'] ?? '') ?></code>
                    </span>
                </div>
                <div class="card-body p-0">
                    <pre class="m-0 p-3 small bg-body-tertiary"
                         style="max-height: 60vh; overflow:auto; white-space: pre-wrap;"><?= htmlspecialchars($upstream['content'] ?? '') ?></pre>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h2 class="h6 mb-0">Your attempted save</h2>
                </div>
                <div class="card-body p-0">
                    <pre class="m-0 p-3 small bg-body-tertiary"
                         style="max-height: 60vh; overflow:auto; white-space: pre-wrap;"><?= htmlspecialchars($attempted['content'] ?? '') ?></pre>
                </div>
            </div>
        </div>
    </div>

    <div class="mt-4 d-flex gap-2">
        <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($path) ?>&amp;edit=1"
           class="btn btn-primary">
            <i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Reload upstream and re-edit
        </a>
        <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($path) ?>"
           class="btn btn-outline-secondary">Cancel — discard my changes</a>
    </div>
</div>
