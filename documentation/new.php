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

// Doc "type" choices (#367): type is the physical-folder axis — pick one at create.
$docTypes = documentationDocTypes();

// Form state — populated either from GET defaults or from a failed POST.
$formError = '';
$formFilename = '';
$formTitle = '';
$formBody = '';

// Default the type from ?dir when creating from within a folder view (its
// top-level folder); otherwise the first type. Unknown/legacy folders fall back.
$formType = '';
$dirParam = trim($_GET['dir'] ?? '');
if (str_starts_with($dirParam, 'docs/')) {
    $formType = explode('/', substr($dirParam, strlen('docs/')))[0];
}
if (!isset($docTypes[$formType])) {
    $formType = (string)array_key_first($docTypes);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $type = trim($_POST['type'] ?? '');
    $filename = trim($_POST['filename'] ?? '');
    $title = trim($_POST['title'] ?? '');
    $body = (string)($_POST['body'] ?? '');

    // Repopulate the form on any failure path.
    $formType = isset($docTypes[$type]) ? $type : $formType;
    $formFilename = $filename;
    $formTitle = $title;
    $formBody = $body;

    if ($title === '' && $filename === '') {
        $formError = 'Please provide a title or a filename.';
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
            $path = documentationPathForType($type, $filename);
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

$sidebarActive = 'new';
$page_title = 'New documentation page';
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
                        Files the page under <code>docs/&lt;type&gt;/</code>. Functions, teams, and
                        sections organise it in the app — set those from the page's <strong>Links</strong>.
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
        </div><!-- /.col -->
    </div><!-- /.row -->
</div><!-- /.container-fluid -->

<?php include __DIR__ . '/../includes/easymde.php'; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
