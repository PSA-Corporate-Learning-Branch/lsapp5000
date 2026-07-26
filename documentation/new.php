<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_service.php';

requireAuth(1);

$base = APP_BASE_PATH;

function documentationCreateErrorMessage(array $result): string
{
    $message = $result['message'] ?? $result['error'] ?? 'unknown';
    return 'Create failed: ' . $message;
}

if (!isDocumentationWriteEnabled()) {
    redirectWithFlash(
        $base . '/documentation/',
        'Documentation writes are currently disabled.',
        'danger'
    );
}

// Existing folders for the dropdown.
$existingDirs = $db->query(
    "SELECT DISTINCT directory FROM github_docs ORDER BY directory"
)->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('docs', $existingDirs, true)) {
    array_unshift($existingDirs, 'docs');
}

// Form state — populated either from GET defaults or from a failed POST.
$formError = '';
$formFolder = trim($_GET['dir'] ?? '');
$formNewFolder = '';
$formFilename = '';
$formTitle = '';
$formBody = '';

// Clamp ?dir= to something sensible. If it doesn't match any known dir
// or violate path-segment rules, default to "docs" (root).
if ($formFolder !== '' && !in_array($formFolder, $existingDirs, true)) {
    // Allow a not-yet-known folder if it would still pass path validation
    // when combined with a placeholder filename.
    $probe = validateDocumentationPath($formFolder . '/placeholder.md');
    if (!$probe['ok']) {
        $formFolder = 'docs';
    }
}
if ($formFolder === '') {
    $formFolder = 'docs';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $folderChoice = trim($_POST['folder'] ?? '');
    $newFolder = trim($_POST['new_folder'] ?? '');
    $filename = trim($_POST['filename'] ?? '');
    $title = trim($_POST['title'] ?? '');
    $body = (string)($_POST['body'] ?? '');

    // Repopulate the form on any failure path.
    $formFolder = $folderChoice ?: $formFolder;
    $formNewFolder = $newFolder;
    $formFilename = $filename;
    $formTitle = $title;
    $formBody = $body;

    $folder = $folderChoice === '__new__' ? $newFolder : $folderChoice;
    $folder = trim($folder, '/');

    if ($title === '' && $filename === '') {
        $formError = 'Please provide a title or a filename.';
    } elseif ($folder === '') {
        $formError = 'Please choose a folder.';
    } else {
        // Auto-derive filename from title if blank.
        if ($filename === '') {
            $filename = slugifyDocumentationFilename($title);
        }
        if ($filename !== '' && !str_ends_with(strtolower($filename), '.md')) {
            $filename .= '.md';
        }
        if ($filename === '') {
            $formError = 'Could not derive a filename from that title — please supply one.';
        } else {
            $path = $folder . '/' . $filename;
            $pathCheck = validateDocumentationPath($path);
            if (!$pathCheck['ok']) {
                $formError = 'Invalid path: ' . $pathCheck['error'];
            } else {
                $content = composeDocumentationContent($title !== '' ? $title : $filename, $body);
                $user = [
                    'idir' => getAuthenticatedUser() ?: 'unknown',
                    'displayName' => (getCurrentUser() ?? [])['Name']
                        ?? (getAuthenticatedUser() ?: 'unknown'),
                    'role_level' => getUserRoleLevel(),
                ];

                $result = createDocumentationPage($db, $path, $content, $user);
                if ($result['ok']) {
                    redirectWithFlash(
                        $base . '/documentation/github-doc.php?path=' . urlencode($path),
                        'Page created.',
                        'success'
                    );
                }

                $formError = match ($result['error'] ?? '') {
                    'already_exists' => 'A page already exists at that path.',
                    'rate_limited' => $result['message'] ?? 'Hourly write limit reached.',
                    'invalid_path' => 'Invalid path: ' . ($result['message'] ?? ''),
                    'forbidden' => 'You do not have permission to create pages.',
                    'validation' => 'GitHub rejected the request: ' . ($result['message'] ?? ''),
                    'network' => 'Could not reach GitHub. Please try again.',
                    default => documentationCreateErrorMessage($result),
                };
            }
        }
    }
}

$page_title = 'New documentation page';
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/documentation/">Documentation</a></li>
            <li class="breadcrumb-item active">New page</li>
        </ol>
    </nav>

    <?php if ($formError !== '') : ?>
        <div class="alert alert-danger" role="alert">
            <?= htmlspecialchars($formError) ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header">
            <h1 class="h5 mb-0">New documentation page</h1>
        </div>
        <div class="card-body">
            <form method="post" action="<?= $base ?>/documentation/new.php">
                <?= csrfField() ?>

                <div class="mb-3">
                    <label for="folder" class="form-label">Folder</label>
                    <select class="form-select" id="folder" name="folder">
                        <?php foreach ($existingDirs as $dir) : ?>
                            <option value="<?= htmlspecialchars($dir) ?>"
                                    <?= $formFolder === $dir ? 'selected' : '' ?>>
                                <?= htmlspecialchars($dir) ?>
                            </option>
                        <?php endforeach; ?>
                        <option value="__new__" <?= $formFolder === '__new__' ? 'selected' : '' ?>>
                            New folder…
                        </option>
                    </select>
                </div>

                <div class="mb-3">
                    <label for="new_folder" class="form-label">New folder path</label>
                    <input type="text" class="form-control" id="new_folder" name="new_folder"
                           placeholder="docs/new-folder"
                           value="<?= htmlspecialchars($formNewFolder) ?>">
                    <div class="form-text">
                        Only used if you select <em>New folder…</em> above. Must start with <code>docs/</code>.
                    </div>
                </div>

                <div class="mb-3">
                    <label for="title" class="form-label">Title</label>
                    <input type="text" class="form-control" id="title" name="title"
                           value="<?= htmlspecialchars($formTitle) ?>">
                    <div class="form-text">
                        Becomes the first <code>#</code> heading of the page if your body doesn't have one.
                    </div>
                </div>

                <div class="mb-3">
                    <label for="filename" class="form-label">Filename</label>
                    <input type="text" class="form-control" id="filename" name="filename"
                           placeholder="auto-generated from title if blank"
                           value="<?= htmlspecialchars($formFilename) ?>">
                    <div class="form-text">
                        Letters, numbers, dashes, underscores, dots only. <code>.md</code> appended automatically.
                    </div>
                </div>

                <div class="mb-3">
                    <label for="body" class="form-label">Body (Markdown)</label>
                    <textarea id="body" name="body" class="form-control" rows="18"
                              data-easymde data-easymde-min-height="400px"
                              data-easymde-html-paste="<?= $base ?>/documentation/convert-html.php"
                              data-easymde-csrf="<?= htmlspecialchars(generateCSRFToken()) ?>"><?= htmlspecialchars($formBody) ?></textarea>
                    <div class="form-text">
                        <i class="bi bi-clipboard-plus me-1" aria-hidden="true"></i>
                        Paste content copied from a web page and it will be converted to Markdown automatically.
                    </div>
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Create page
                    </button>
                    <a href="<?= $base ?>/documentation/" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/easymde.php'; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
