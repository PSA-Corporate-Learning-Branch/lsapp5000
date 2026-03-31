<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/github_client.php';

requireAuth();

$base = APP_BASE_PATH;
$owner = 'PSA-Corporate-Learning-Branch';
$repo = 'lsapp5000';

// Fetch docs directory listing from GitHub (cached 1 hour)
$docsListing = getCachedRepoContents($owner, $repo, 'docs');
$docFiles = [];
$docDirs = [];
if ($docsListing) {
    foreach ($docsListing as $item) {
        if ($item['type'] === 'file' && str_ends_with($item['name'], '.md')) {
            $docFiles[] = $item;
        } elseif ($item['type'] === 'dir') {
            $docDirs[] = $item;
        }
    }
    // Sort files alphabetically, but put README.md first
    usort($docFiles, function ($a, $b) {
        if ($a['name'] === 'README.md') {
            return -1;
        }
        if ($b['name'] === 'README.md') {
            return 1;
        }
        return strcasecmp($a['name'], $b['name']);
    });
}

$page_title = 'Documentation';
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-4">
    <h1 class="mb-2">Documentation</h1>
    <p class="text-body-secondary mb-4">Guides and reference material for the Corporate Learning Branch tools and systems.</p>

    <h2 class="h5 mb-3">Guides</h2>
    <div class="row g-4 mb-5">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <h3 class="h6 card-title">
                        <i class="bi bi-camera-video me-1" aria-hidden="true"></i> Video Embedding Guide
                    </h3>
                    <p class="card-text text-body-secondary small">How to embed videos from the Kepler server into LearningHUB courses and other platforms.</p>
                </div>
                <div class="card-footer bg-body-tertiary">
                    <a href="<?= $base ?>/documentation/video-embedding-guide.php" class="btn btn-sm btn-outline-primary">Read Guide</a>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <h3 class="h6 card-title">
                        <i class="bi bi-server me-1" aria-hidden="true"></i> Kepler Server Access
                    </h3>
                    <p class="card-text text-body-secondary small">Connection details, access designees, and file management for the Kepler production server.</p>
                </div>
                <div class="card-footer bg-body-tertiary">
                    <a href="<?= $base ?>/documentation/kepler.php" class="btn btn-sm btn-outline-primary">View Details</a>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <h3 class="h6 card-title">
                        <i class="bi bi-graph-up me-1" aria-hidden="true"></i> Snowplow (GDX) Analytics
                    </h3>
                    <p class="card-text text-body-secondary small">Information about the Snowplow analytics pipeline and GDX Analytics integration.</p>
                </div>
                <div class="card-footer bg-body-tertiary">
                    <a href="<?= $base ?>/documentation/snowplow.php" class="btn btn-sm btn-outline-primary">View Details</a>
                </div>
            </div>
        </div>
    </div>

    <?php if (!empty($docFiles)) : ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h2 class="h5 mb-0">
                <i class="bi bi-github me-1" aria-hidden="true"></i> Technical Documentation
            </h2>
            <p class="text-body-secondary small mb-0">From the <a href="https://github.com/<?= $owner ?>/<?= $repo ?>/tree/main/docs" target="_blank" rel="noopener"><code>docs/</code></a> directory on GitHub. Cached and rendered locally.</p>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" id="expandAllDocs">Expand All</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="collapseAllDocs">Collapse All</button>
        </div>
    </div>

    <details class="mb-3 doc-section">
        <summary class="p-2 bg-body-tertiary rounded">
            <span class="fw-semibold">General</span>
            <span class="badge text-bg-secondary ms-1"><?= count($docFiles) ?></span>
        </summary>
        <div class="list-group list-group-flush mt-1">
            <?php foreach ($docFiles as $file) :
                $label = str_replace(['-', '_'], ' ', basename($file['name'], '.md'));
                $label = ucwords($label);
                ?>
            <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($file['path']) ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-file-earmark-text me-2" aria-hidden="true"></i><?= htmlspecialchars($label) ?>
                    <span class="text-body-secondary small ms-2"><?= htmlspecialchars($file['name']) ?></span>
                </div>
                <span class="text-body-secondary small"><?= number_format(($file['size'] ?? 0) / 1024, 1) ?> KB</span>
            </a>
            <?php endforeach; ?>
        </div>
    </details>

        <?php foreach ($docDirs as $dir) :
            $dirLabel = str_replace(['-', '_'], ' ', $dir['name']);
            $dirLabel = ucwords($dirLabel);
            $dirContents = getCachedRepoContents($owner, $repo, $dir['path']);
            $dirFiles = [];
            if ($dirContents) {
                foreach ($dirContents as $item) {
                    if ($item['type'] === 'file' && str_ends_with($item['name'], '.md')) {
                        $dirFiles[] = $item;
                    }
                }
                usort($dirFiles, fn($a, $b) => strcasecmp($a['name'], $b['name']));
            }
            if (empty($dirFiles)) {
                continue;
            }
            ?>
    <details class="mb-3 doc-section">
        <summary class="p-2 bg-body-tertiary rounded">
            <i class="bi bi-folder me-1" aria-hidden="true"></i>
            <span class="fw-semibold"><?= htmlspecialchars($dirLabel) ?></span>
            <span class="badge text-bg-secondary ms-1"><?= count($dirFiles) ?></span>
        </summary>
        <div class="list-group list-group-flush mt-1">
            <?php foreach ($dirFiles as $file) :
                $fileLabel = str_replace(['-', '_'], ' ', basename($file['name'], '.md'));
                $fileLabel = ucwords($fileLabel);
                ?>
            <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($file['path']) ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-file-earmark-text me-2" aria-hidden="true"></i><?= htmlspecialchars($fileLabel) ?>
                    <span class="text-body-secondary small ms-2"><?= htmlspecialchars($file['name']) ?></span>
                </div>
                <span class="text-body-secondary small"><?= number_format(($file['size'] ?? 0) / 1024, 1) ?> KB</span>
            </a>
            <?php endforeach; ?>
        </div>
    </details>
        <?php endforeach; ?>

    <script>
    (function () {
        var sections = document.querySelectorAll('.doc-section');
        var expandBtn = document.getElementById('expandAllDocs');
        var collapseBtn = document.getElementById('collapseAllDocs');
        if (!expandBtn || !collapseBtn) return;
        expandBtn.addEventListener('click', function () {
            sections.forEach(function (d) { d.open = true; });
        });
        collapseBtn.addEventListener('click', function () {
            sections.forEach(function (d) { d.open = false; });
        });
    })();
    </script>

    <?php elseif (getGitHubConfig() === null) : ?>
    <div class="alert alert-info">
        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
        GitHub API is not configured. Technical documentation from the repository will appear here once a token is set up in <a href="<?= $base ?>/settings/">Settings</a>.
    </div>
    <?php else : ?>
    <div class="alert alert-warning">
        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
        Could not load documentation from GitHub. The API may be temporarily unavailable.
    </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
