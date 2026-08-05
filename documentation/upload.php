<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/Parsedown.php';
require_once __DIR__ . '/../includes/documentation_import_service.php';

requireAuth(1);

$base = APP_BASE_PATH;
if (!isDocumentationWriteEnabled()) {
    redirectWithFlash(
        $base . '/documentation/',
        'Documentation writes are currently disabled.',
        'danger'
    );
}

$authenticatedIdir = getAuthenticatedUser() ?: 'unknown';
$sessionUser = getCurrentUser() ?? [];
$user = [
    'idir' => $authenticatedIdir,
    'displayName' => $sessionUser['Name'] ?? $authenticatedIdir,
    'role_level' => getUserRoleLevel(),
];

// Doc "type" choices (#367): type is the physical-folder axis, chosen at import.
$docTypes = documentationDocTypes();

$health = documentationPandocHealthCheck();
$formError = '';
$import = null;
$formFilename = '';
$formTitle = '';

// Default the type from ?dir (its top-level folder), else the first type.
$formType = '';
$dirParam = trim((string)($_GET['dir'] ?? ''));
if (str_starts_with($dirParam, 'docs/')) {
    $formType = explode('/', substr($dirParam, strlen('docs/')))[0];
}
if (!isset($docTypes[$formType])) {
    $formType = (string)array_key_first($docTypes);
}

// Explicit round-trip target from the per-page "Update from Word" entry. It rides
// through the convert POST via a hidden field. Validated to a real page or ignored.
$updateTarget = trim((string)($_GET['update'] ?? $_POST['update_target'] ?? ''));
if ($updateTarget !== '') {
    $targetCheck = $db->prepare('SELECT 1 FROM github_docs WHERE path = ?');
    $targetCheck->execute([$updateTarget]);
    if ($targetCheck->fetchColumn() === false) {
        $updateTarget = '';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'convert') {
        if (!$health['ok']) {
            $formError = 'Pandoc is unavailable: ' . ($health['message'] ?? 'health check failed');
        } else {
            $created = createDocumentationImport(
                $_FILES['docx_file'] ?? [],
                $authenticatedIdir
            );
            if ($created['ok']) {
                $import = $created;
                $formTitle = (string)$created['title'];
                $formFilename = slugifyDocumentationFilename($formTitle);
            } else {
                $formError = (string)($created['message'] ?? 'The Word document could not be converted.');
            }
        }
    } elseif ($action === 'commit') {
        $importId = trim((string)($_POST['import_id'] ?? ''));
        $type = trim((string)($_POST['type'] ?? ''));
        $formType = isset($docTypes[$type]) ? $type : $formType;
        $formFilename = trim((string)($_POST['filename'] ?? ''));
        $formTitle = trim((string)($_POST['title'] ?? ''));
        // Type derives the create-mode folder; an unknown type falls back to
        // general, never bare root (#367). In update mode the folder is ignored.
        $folder = 'docs/' . (isset($docTypes[$type]) ? $type : 'general');

        // Round-trip: update the target page in place when the user chose to.
        // $updateTarget is the validated page carried through by the hidden field.
        $updatePath = ((string)($_POST['mode'] ?? 'create') === 'update' && $updateTarget !== '')
            ? $updateTarget
            : null;

        $committed = commitDocumentationImport(
            $db,
            $importId,
            $folder,
            $formFilename,
            $formTitle,
            $user,
            null,
            $updatePath
        );
        if ($committed['ok']) {
            $wasUpdate = ($committed['mode'] ?? '') === 'update';
            redirectWithFlash(
                $base . '/documentation/github-doc.php?path=' . urlencode($committed['path']),
                $wasUpdate ? 'Page updated from Word.' : 'Word document imported.',
                'success'
            );
        }

        $formError = match ($committed['error'] ?? '') {
            'already_exists' => 'A page already exists at that path.',
            'update_target_missing' => (string)($committed['message']
                ?? 'The page this document updates no longer exists.'),
            'media_collision' => (string)($committed['message'] ?? 'An extracted image already exists.'),
            'rate_limited' => (string)($committed['message'] ?? 'Hourly write limit reached.'),
            'partial_import' => (string)($committed['message'] ?? 'The import only partially completed.'),
            'expired' => 'This preview expired. Upload the Word document again.',
            'forbidden' => 'You cannot commit an import created by another user.',
            default => (string)($committed['message'] ?? 'The document could not be committed.'),
        };
        $loaded = loadDocumentationImport($importId, $authenticatedIdir);
        if ($loaded['ok']) {
            $import = $loaded;
        }
    } else {
        $formError = 'Invalid import action.';
    }
}

// Offer to update a page in place rather than only creating a copy. An explicit
// per-page target ("Update from Word") wins; otherwise fall back to the marker
// carried by a file exported from a page. $updateTarget is already validated.
$roundTripPath = null;
if ($updateTarget !== '') {
    $roundTripPath = $updateTarget;
} elseif (is_array($import) && !empty($import['source_path'])) {
    $candidate = (string)$import['source_path'];
    $exists = $db->prepare('SELECT 1 FROM github_docs WHERE path = ?');
    $exists->execute([$candidate]);
    if ($exists->fetchColumn() !== false) {
        $roundTripPath = $candidate;
    }
}

$previewHtml = '';
if (is_array($import) && ($import['ok'] ?? false) === true) {
    $previewMarkdown = documentationImportPreviewMarkdown(
        (string)$import['markdown'],
        (string)$import['id'],
        $import['media'],
        $base
    );
    $parsedown = new Parsedown();
    $parsedown->setSafeMode(true);
    $previewHtml = $parsedown->text($previewMarkdown);
    $previewHtml = str_replace('<table>', '<table class="table table-sm table-bordered">', $previewHtml);
    $previewHtml = str_replace('<img ', '<img class="img-fluid rounded" ', $previewHtml);
}

$sidebarActive = 'import';
$page_title = $import ? 'Review Word import' : 'Import Word document';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row gx-0">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <div class="col p-3 p-md-4">
            <button class="btn btn-outline-secondary app-sidebar-toggle mb-3" type="button"
                    data-sidebar-target="#docsSidebar" aria-expanded="true" aria-controls="docsSidebar"
                    aria-label="Toggle sidebar">
                <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
            </button>
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/documentation/">Documentation</a></li>
            <li class="breadcrumb-item active">Import Word</li>
        </ol>
    </nav>

    <?php if ($formError !== '') : ?>
        <div class="alert alert-danger" role="alert"><?= htmlspecialchars($formError) ?></div>
    <?php endif; ?>

    <?php if ($import === null) : ?>
        <div class="card">
            <div class="card-header">
                <h1 class="h5 mb-0">Import a Word document</h1>
            </div>
            <div class="card-body">
                <?php if ($health['ok']) : ?>
                    <div class="alert alert-success py-2" role="status">
                        <i class="bi bi-check-circle me-1" aria-hidden="true"></i>
                        Pandoc <?= htmlspecialchars((string)$health['version']) ?> is ready.
                    </div>
                <?php else : ?>
                    <div class="alert alert-danger" role="alert">
                        <strong>Pandoc is unavailable.</strong>
                        <?= htmlspecialchars((string)($health['message'] ?? 'Check the configured binary path.')) ?>
                    </div>
                <?php endif; ?>

                <?php if ($updateTarget !== '') : ?>
                    <div class="alert alert-info py-2" role="status">
                        <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>
                        Updating <code><?= htmlspecialchars($updateTarget) ?></code>. Upload the edited
                        Word file and you'll review the changes before they replace the page.
                    </div>
                <?php endif; ?>

                <p class="text-body-secondary">
                    Upload a modern Word <code>.docx</code> file. It will be converted to
                    Markdown with embedded images extracted for review before anything is
                    committed to GitHub.
                </p>

                <?php if ($updateTarget === '') : ?>
                    <p class="text-body-secondary">
                        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                        Uploading a Word file you exported from a page? After converting you'll be
                        able to <strong>update that page in place</strong> instead of creating a copy.
                    </p>
                <?php endif; ?>

                <form method="post" enctype="multipart/form-data"
                      action="<?= $base ?>/documentation/upload.php?dir=docs/<?= urlencode($formType) ?>">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="convert">
                    <?php if ($updateTarget !== '') : ?>
                        <input type="hidden" name="update_target" value="<?= htmlspecialchars($updateTarget) ?>">
                    <?php endif; ?>
                    <div class="mb-3">
                        <label for="docx_file" class="form-label">Word document</label>
                        <input type="file" class="form-control" id="docx_file" name="docx_file"
                               accept=".docx" required>
                        <div class="form-text">DOCX only, maximum 10 MB.</div>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary" <?= !$health['ok'] ? 'disabled' : '' ?>>
                            <i class="bi bi-file-earmark-arrow-up me-1" aria-hidden="true"></i>Convert and preview
                        </button>
                        <a href="<?= $base ?>/documentation/" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    <?php else : ?>
        <?php
        $mediaCount = count($import['media']);
        $mediaLabel = $mediaCount . ' extracted image' . ($mediaCount === 1 ? '' : 's');
        ?>
        <div class="d-flex justify-content-between align-items-start mb-3">
            <div>
                <h1 class="h4 mb-1">Review converted document</h1>
                <p class="text-body-secondary mb-0">
                    <?= htmlspecialchars((string)$import['source_name']) ?>
                    &middot; <?= $mediaLabel ?>
                </p>
            </div>
            <a href="<?= $base ?>/documentation/upload.php?dir=docs/<?= urlencode($formType) ?>"
               class="btn btn-sm btn-outline-secondary">Start over</a>
        </div>

        <div class="row g-4">
            <div class="col-lg-8">
                <div class="card">
                    <div class="card-header"><h2 class="h6 mb-0">Markdown preview</h2></div>
                    <div class="card-body markdown-body">
                        <?= $previewHtml ?>
                    </div>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-header"><h2 class="h6 mb-0">
                        <?= $roundTripPath !== null ? 'Save documentation page' : 'Create documentation page' ?>
                    </h2></div>
                    <div class="card-body">
                        <form method="post" action="<?= $base ?>/documentation/upload.php">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="commit">
                            <input type="hidden" name="import_id" value="<?= htmlspecialchars((string)$import['id']) ?>">

                            <?php if ($roundTripPath !== null) : ?>
                                <fieldset class="mb-3">
                                    <legend class="form-label h6">This came from a hub page</legend>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="mode"
                                               id="mode_update" value="update" checked>
                                        <label class="form-check-label" for="mode_update">
                                            Update <code class="text-break"><?= htmlspecialchars($roundTripPath) ?></code> in place
                                        </label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="mode"
                                               id="mode_create" value="create">
                                        <label class="form-check-label" for="mode_create">
                                            Create a new page instead
                                        </label>
                                    </div>
                                    <input type="hidden" name="update_target"
                                           value="<?= htmlspecialchars($roundTripPath) ?>">
                                    <p class="form-text mb-0">
                                        Updating keeps the page's owner, bookmarks, and function links. The
                                        folder and filename below are only used when creating a new page.
                                    </p>
                                </fieldset>
                            <?php else : ?>
                                <input type="hidden" name="mode" value="create">
                            <?php endif; ?>

                            <div class="mb-3">
                                <label for="type" class="form-label">Type</label>
                                <select class="form-select" id="type" name="type" required>
                                    <?php foreach ($docTypes as $slug => $label) : ?>
                                        <option value="<?= htmlspecialchars($slug) ?>"
                                                <?= $formType === $slug ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">
                                    Files the page under <code>docs/&lt;type&gt;/</code>. Functions, teams,
                                    and sections organise it in the app.
                                </div>
                            </div>

                            <div class="mb-3">
                                <label for="title" class="form-label">Page title</label>
                                <input type="text" class="form-control" id="title" name="title"
                                       value="<?= htmlspecialchars($formTitle) ?>" required>
                            </div>

                            <div class="mb-3">
                                <label for="filename" class="form-label">Filename</label>
                                <input type="text" class="form-control" id="filename" name="filename"
                                       value="<?= htmlspecialchars($formFilename) ?>" required>
                                <div class="form-text"><code>.md</code> is appended if needed.</div>
                            </div>

                            <button type="submit" class="btn btn-primary w-100">
                                <?= $roundTripPath !== null ? 'Save page and images' : 'Commit page and images' ?>
                            </button>
                        </form>
                    </div>
                </div>

                <?php if ($mediaCount > 0) : ?>
                    <div class="card mt-3">
                        <div class="card-header"><h2 class="h6 mb-0"><?= $mediaLabel ?></h2></div>
                        <ul class="list-group list-group-flush small">
                            <?php foreach ($import['media'] as $media) : ?>
                                <li class="list-group-item d-flex justify-content-between gap-2">
                                    <code class="text-break"><?= htmlspecialchars((string)$media['relative_path']) ?></code>
                                    <span class="text-body-secondary text-nowrap">
                                        <?= number_format((int)$media['size'] / 1024, 1) ?> KB
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
        </div><!-- /.col -->
    </div><!-- /.row -->
</div><!-- /.container-fluid -->

<?php include __DIR__ . '/../includes/footer.php'; ?>
