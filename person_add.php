<?php

/**
 * Add Person (admin) — #281
 *
 * LSApp is self-serve: onboarding creates people automatically on first login.
 * This page covers everyone who hasn't logged in yet — a new hire being set up
 * ahead of time, a facilitator, or an external partner.
 *
 * Internal flow: enter an IDIR, optionally "Look up" to pre-fill from the
 * employee directory (htmx swaps the fieldset in place; without JS the same
 * button re-renders the full page). Submitting re-resolves the directory
 * server-side either way — createPerson() treats the form as the state and the
 * directory as the filler of blanks and owner of structural columns.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/person_service.php';

requireAuth(1);

$currentUser = getAuthenticatedUser();
$message = '';
$messageType = '';

$vals = [
    'mode' => 'internal',
    'idir' => '',
    'name' => '',
    'email' => '',
    'title' => '',
    'ext_name' => '',
    'ext_email' => '',
];
$lookupNote = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    $vals['mode'] = ($_POST['mode'] ?? 'internal') === 'external' ? 'external' : 'internal';
    $vals['idir'] = trim($_POST['idir'] ?? '');
    $vals['name'] = trim($_POST['name'] ?? '');
    $vals['email'] = trim($_POST['email'] ?? '');
    $vals['title'] = trim($_POST['title'] ?? '');
    $vals['ext_name'] = trim($_POST['ext_name'] ?? '');
    $vals['ext_email'] = trim($_POST['ext_email'] ?? '');

    if ($action === 'lookup') {
        require_once __DIR__ . '/includes/demographic_client.php';
        require_once __DIR__ . '/includes/onboarding_helpers.php';

        if ($vals['idir'] === '') {
            $lookupNote = 'Enter an IDIR to look up.';
        } else {
            $record = queryDemographicAPI($vals['idir']);
            if ($record !== null) {
                $profile = buildOnboardingProfile($vals['idir'], $record);
                $vals['name'] = $profile['name'];
                $vals['email'] = $profile['email'];
                $vals['title'] = $profile['title'];
                $lookupNote = 'Found in the employee directory — details filled in below.';
            } else {
                $lookupNote = 'No directory record found (new hires can take a few days to appear). '
                    . 'You can still add them manually; the nightly audit will reconcile them later.';
            }
        }
    } elseif ($action === 'create') {
        $isExternal = $vals['mode'] === 'external';
        $result = createPerson($db, [
            'mode' => $vals['mode'],
            'idir' => $vals['idir'],
            'name' => $isExternal ? $vals['ext_name'] : $vals['name'],
            'email' => $isExternal ? $vals['ext_email'] : $vals['email'],
            'title' => $vals['title'],
        ], $currentUser);

        if (in_array($result['type'], ['success', 'warning'], true) && !empty($result['idir'])) {
            redirectWithFlash(APP_BASE_PATH . '/person.php?id=' . urlencode($result['idir']), $result['message'], $result['type']);
        }
        $message = $result['message'];
        $messageType = $result['type'];
    }
}

/**
 * The internal-details fieldset — also the htmx swap target for "Look up".
 *
 * @param array<string,string> $vals
 */
function renderInternalFields(array $vals, string $lookupNote): void
{
    ?>
    <div id="internal-fields">
        <div class="mb-3">
            <label for="idir" class="form-label fw-semibold">IDIR</label>
            <div class="input-group">
                <input type="text" class="form-control" id="idir" name="idir" value="<?= htmlspecialchars($vals['idir']) ?>"
                       placeholder="e.g. JSMITH" autocomplete="off">
                <button type="submit" name="action" value="lookup" class="btn btn-outline-secondary"
                        hx-post="person_add.php" hx-target="#internal-fields" hx-swap="outerHTML" hx-include="closest form">
                    <i class="bi bi-search" aria-hidden="true"></i> Look up
                </button>
            </div>
            <?php if ($lookupNote !== '') : ?>
                <div class="form-text"><?= htmlspecialchars($lookupNote) ?></div>
            <?php else : ?>
                <div class="form-text">Look up pre-fills the details from the employee directory. Submitting re-checks the directory either way.</div>
            <?php endif; ?>
        </div>
        <div class="mb-3">
            <label for="name" class="form-label fw-semibold">Name</label>
            <input type="text" class="form-control" id="name" name="name" value="<?= htmlspecialchars($vals['name']) ?>">
        </div>
        <div class="mb-3">
            <label for="email" class="form-label fw-semibold">Email</label>
            <input type="email" class="form-control" id="email" name="email" value="<?= htmlspecialchars($vals['email']) ?>">
        </div>
        <div class="mb-3">
            <label for="title" class="form-label fw-semibold">Title</label>
            <input type="text" class="form-control" id="title" name="title" value="<?= htmlspecialchars($vals['title']) ?>">
        </div>
    </div>
    <?php
}

// htmx path: return only the swapped fieldset for the Look up button.
if (($_SERVER['HTTP_HX_REQUEST'] ?? '') && ($_POST['action'] ?? '') === 'lookup') {
    ob_start();
    renderInternalFields($vals, $lookupNote);
    $fragment = ob_get_clean();
    echo $fragment;
    exit;
}

$page_title = 'Add Person';
include __DIR__ . '/includes/header.php';
?>

<div class="container my-4" style="max-width: 720px;">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="people.php">People</a></li>
            <li class="breadcrumb-item active" aria-current="page">Add Person</li>
        </ol>
    </nav>

    <h1 class="h3 mb-1">Add Person</h1>
    <p class="text-body-secondary mb-4">
        LSApp is self-serve — BC Public Service staff are onboarded automatically the first time they
        sign in. Use this to add someone ahead of that: a new hire, a facilitator, or an external partner.
    </p>

    <?php if ($message !== '') : ?>
        <div class="alert alert-<?= htmlspecialchars($messageType) ?>" role="alert"><?= $message ?></div>
    <?php endif; ?>

    <form method="post" action="person_add.php">
        <?= csrfField() ?>
        <!-- No hidden action input: each submit button carries its own action
             value, so the browser sends exactly one — never duplicate keys
             (the nested-form/duplicate-key lesson from #271). -->

        <div class="card mb-3">
            <div class="card-body">
                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="mode" id="mode-internal" value="internal"
                        <?= $vals['mode'] === 'internal' ? 'checked' : '' ?>>
                    <label class="form-check-label fw-semibold" for="mode-internal">
                        BC Public Service employee (IDIR)
                    </label>
                </div>
                <?php renderInternalFields($vals, $lookupNote); ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-body">
                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="mode" id="mode-external" value="external"
                        <?= $vals['mode'] === 'external' ? 'checked' : '' ?>>
                    <label class="form-check-label fw-semibold" for="mode-external">
                        External person (no IDIR)
                    </label>
                </div>
                <div class="mb-3">
                    <label for="ext_name" class="form-label fw-semibold">Name</label>
                    <input type="text" class="form-control" id="ext_name" name="ext_name" value="<?= htmlspecialchars($vals['ext_name']) ?>">
                </div>
                <div class="mb-3">
                    <label for="ext_email" class="form-label fw-semibold">Email</label>
                    <input type="email" class="form-control" id="ext_email" name="ext_email" value="<?= htmlspecialchars($vals['ext_email']) ?>">
                    <div class="form-text">If this email already belongs to someone, you'll be taken to their existing profile instead.</div>
                </div>
            </div>
        </div>

        <div class="d-flex gap-2">
            <button type="submit" name="action" value="create" class="btn btn-primary"><i class="bi bi-person-plus" aria-hidden="true"></i> Add Person</button>
            <a href="people.php" class="btn btn-outline-secondary">Cancel</a>
        </div>
    </form>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
