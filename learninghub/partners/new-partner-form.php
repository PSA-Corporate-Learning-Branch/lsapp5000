<?php
require_once __DIR__ . '/../includes/auth.php';

$hubBase = LEARNINGHUB_BASE_PATH;
$currentUser = hubGetAuthenticatedIdir();
$message = '';
$messageType = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hubRequireCSRF();

    // Rate limit: max 3 submissions per session per hour
    $now = time();
    $submissions = $_SESSION['partner_form_submissions'] ?? [];
    $submissions = array_filter($submissions, fn($t) => $t > $now - 3600);
    if (count($submissions) >= 3) {
        $message = 'Too many submissions. Please try again later.';
        $messageType = 'warning';
        goto render;
    }

    $name = sanitizeText($_POST['name'] ?? '');
    $description = sanitizeText($_POST['description'] ?? '');
    $link = trim($_POST['link'] ?? '');
    $employeeContact = sanitizeText($_POST['employee_facing_contact'] ?? '');
    $contactName = sanitizeText($_POST['contact_name'] ?? '');
    $contactEmail = trim($_POST['contact_email'] ?? '');
    $contactIdir = trim($_POST['contact_idir'] ?? '');
    $contactTitle = sanitizeText($_POST['contact_title'] ?? '');

    // Validation
    $errors = [];
    if (empty($name)) {
        $errors[] = 'Partner name is required.';
    }
    if (empty($description)) {
        $errors[] = 'Description is required.';
    }
    if (empty($contactName)) {
        $errors[] = 'Contact name is required.';
    }
    if (empty($contactEmail)) {
        $errors[] = 'Contact email is required.';
    }

    if (empty($errors)) {
        global $db;

        // Generate slug from name
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
        $slug = trim($slug, '-');

        try {
            $db->beginTransaction();

            // Create partner with status 'requested'
            $stmt = $db->prepare("
                INSERT INTO partners (name, slug, description, link, employee_facing_contact, status)
                VALUES (:name, :slug, :description, :link, :contact, 'requested')
            ");
            $stmt->execute([
                ':name' => $name,
                ':slug' => $slug,
                ':description' => $description,
                ':link' => $link,
                ':contact' => $employeeContact,
            ]);
            $newPartnerId = $db->lastInsertId();

            // Add the primary contact
            $stmt = $db->prepare("
                INSERT INTO partner_contacts (partner_id, name, email, idir, person_id, title, added_at)
                VALUES (:partner_id, :name, :email, :idir, (SELECT id FROM people WHERE idir = :idir_lookup COLLATE NOCASE), :title, :added_at)
            ");
            $stmt->execute([
                ':partner_id' => $newPartnerId,
                ':name' => $contactName,
                ':email' => $contactEmail,
                ':idir' => $contactIdir,
                ':idir_lookup' => $contactIdir,
                ':title' => $contactTitle,
                ':added_at' => date('Y-m-d H:i:s'),
            ]);

            $db->commit();

            // Trigger email notifications
            require_once hubIncludesDir() . '/email_service.php';
            triggerEmailEvent('partner.requested', [
                'partner_name' => $name,
                'contact_name' => $contactName,
                'contact_email' => $contactEmail,
                'submitter_email' => $contactEmail,
                'admin_url' => absoluteUrl(APP_BASE_PATH . '/partners/?view=' . $newPartnerId),
            ]);

            $submissions[] = $now;
            $_SESSION['partner_form_submissions'] = $submissions;

            $message = 'Thank you for your partnership request. We will review it and get back to you as soon as possible.';
            $messageType = 'success';
        } catch (PDOException $e) {
            $db->rollBack();
            app_log('error', 'Partner request error', ['error' => $e->getMessage()]);
            $message = 'An error occurred while submitting your request. Please try again.';
            $messageType = 'danger';
        }
    } else {
        $message = implode(' ', $errors);
        $messageType = 'danger';
    }
}

render:
// Pre-fill contact info for current user (unless POST data exists)
$contactPrefill = null;
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $currentUser) {
    require_once hubIncludesDir() . '/db_connection.php';

    // Fast: check partner_contacts
    $prefillStmt = $db->prepare("SELECT name, email, title FROM partner_contacts WHERE LOWER(idir) = LOWER(?) AND retired_at IS NULL LIMIT 1");
    $prefillStmt->execute([$currentUser]);
    $existing = $prefillStmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        $contactPrefill = [
            'name' => $existing['name'] ?? '',
            'email' => $existing['email'] ?? '',
            'idir' => $currentUser,
            'title' => $existing['title'] ?? '',
        ];
    } else {
        // Fast: check people table
        $pStmt = $db->prepare("SELECT name, preferred_name, last_name, email, title FROM people WHERE LOWER(idir) = LOWER(?) LIMIT 1");
        $pStmt->execute([$currentUser]);
        $person = $pStmt->fetch(PDO::FETCH_ASSOC);

        if ($person) {
            $contactPrefill = [
                'name' => displayName($person),
                'email' => $person['email'] ?? '',
                'idir' => $currentUser,
                'title' => $person['title'] ?? '',
            ];
        } else {
            // Check session for cached API lookup
            if (!empty($_SESSION['hub_person_prefill']['name'])) {
                $contactPrefill = $_SESSION['hub_person_prefill'];
                unset($_SESSION['hub_person_prefill']);
            }
        }
    }
}

$page_title = 'New Learning Partner Request';
include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex p-4 p-md-5 align-items-center bg-gov-green bg-gradient" style="height: 12vh; min-height: 100px;">
    <div class="container-lg py-4 py-md-5">
        <h1 class="text-white">New Learning Partner</h1>
    </div>
</div>
<div class="container py-5">
    <?php if ($message && $messageType === 'success') : ?>
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="alert alert-success">
                <h2 class="h5">Request Submitted</h2>
                <p class="mb-3"><?= htmlspecialchars($message) ?></p>
                <a href="<?= $hubBase ?>/" class="btn btn-primary">Return to Partner Portal</a>
            </div>
        </div>
    </div>
    <?php else : ?>
    <div class="row justify-content-center">
        <div class="col-md-4 mb-4">
            <h1 class="h3 mb-3">New Learning Partner</h1>
            <p class="text-body-secondary">
                In the BC Public Service, corporate learning is developed and offered by the PSA
                Corporate Learning Branch and partners across the BC Public Service.
            </p>
            <p class="text-body-secondary">
                Corporate Learning Partners are all committed to offering learning, development
                and growth opportunities for all employees.
            </p>
            <p class="text-body-secondary">
                To be a Corporate Learning Partner, you must have developed or designed a course
                that is aligned with the Corporate Learning Framework and beneficial to all
                BC Public Service employees regardless of their ministry.
            </p>
            <p class="text-body-secondary">
                If you are ready, fill out the form and we will get back to you with next steps.
            </p>
        </div>
        <div class="col-md-6">
            <div class="card bg-body-tertiary-subtle">
                <div class="card-body p-4">
                    <?php if ($message && $messageType === 'danger') : ?>
                        <div class="alert alert-danger"><?= htmlspecialchars($message) ?></div>
                    <?php endif; ?>

                    <form method="post" action="">
                        <?= hubCSRFField() ?>

                        <h2 class="h5 mb-3">Partner Details</h2>

                        <div class="mb-3">
                            <label for="name" class="form-label">Partner Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="name" name="name" required
                                   value="<?= htmlspecialchars($_POST['name'] ?? '') ?>">
                        </div>

                        <div class="mb-3">
                            <label for="description" class="form-label">Description <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="description" name="description" rows="3" required><?= htmlspecialchars($_POST['description'] ?? '') ?></textarea>
                        </div>

                        <div class="mb-3">
                            <label for="link" class="form-label">Website Link</label>
                            <input type="url" class="form-control" id="link" name="link"
                                   value="<?= htmlspecialchars($_POST['link'] ?? '') ?>">
                        </div>

                        <div class="mb-3">
                            <label for="employee_facing_contact" class="form-label">Employee-Facing Contact</label>
                            <input type="text" class="form-control" id="employee_facing_contact"
                                   name="employee_facing_contact"
                                   value="<?= htmlspecialchars($_POST['employee_facing_contact'] ?? '') ?>">
                            <div class="form-text">Contact information displayed to employees who need support with your courses.</div>
                        </div>

                        <hr class="my-4">
                        <h2 class="h5 mb-3">Primary Contact</h2>
                        <p class="text-body-secondary small">For internal use only. This contact will be able to manage courses for this partner.</p>

                        <?php
                        // Determine which values to show: POST data overrides everything
                        $hasPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
                        $needsLookup = (!$hasPost && !$contactPrefill && $currentUser);
                        $pf = $hasPost
                            ? ['name' => $_POST['contact_name'] ?? '', 'email' => $_POST['contact_email'] ?? '', 'idir' => $_POST['contact_idir'] ?? '', 'title' => $_POST['contact_title'] ?? '']
                            : ($contactPrefill ?? ['name' => '', 'email' => '', 'idir' => $currentUser ?? '', 'title' => '']);
                        ?>

                        <div id="contact-fields"
                             <?php if ($needsLookup) : ?>
                             hx-get="<?= $hubBase ?>/partners/lookup-person.php?idir=<?= urlencode($currentUser) ?>"
                             hx-trigger="load"
                             hx-swap="innerHTML"
                             <?php endif; ?>>

                        <?php if ($needsLookup) : ?>
                            <?php $lookupUrl = $hubBase . '/partners/lookup-person.php?idir=' . urlencode($currentUser) . '&redirect=' . urlencode($hubBase . '/partners/new-partner-form.php'); ?>
                            <meta http-equiv="refresh" content="3;url=<?= htmlspecialchars($lookupUrl) ?>">
                            <div class="d-flex align-items-center gap-3 py-3">
                                <div class="spinner-border spinner-border-sm text-primary" role="status">
                                    <span class="visually-hidden">Loading...</span>
                                </div>
                                <span class="text-body-secondary">Looking up your information&hellip;</span>
                            </div>
                            <noscript>
                                <p class="text-body-secondary small">You will be redirected automatically. If not, <a href="<?= htmlspecialchars($lookupUrl) ?>">click here</a>.</p>
                            </noscript>
                        <?php else : ?>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="contact_name" class="form-label">Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="contact_name" name="contact_name" required
                                       value="<?= htmlspecialchars($pf['name']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="contact_email" class="form-label">Email <span class="text-danger">*</span></label>
                                <input type="email" class="form-control" id="contact_email" name="contact_email" required
                                       value="<?= htmlspecialchars($pf['email']) ?>">
                            </div>
                        </div>
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label for="contact_idir" class="form-label">IDIR</label>
                                <input type="text" class="form-control" id="contact_idir" name="contact_idir"
                                       value="<?= htmlspecialchars($pf['idir']) ?>"
                                       hx-get="<?= $hubBase ?>/partners/lookup-person.php"
                                       hx-target="#contact-fields"
                                       hx-swap="innerHTML"
                                       hx-trigger="change"
                                       autocomplete="off">
                                <div class="form-text">Change the IDIR to look up a different person.</div>
                            </div>
                            <div class="col-md-6">
                                <label for="contact_title" class="form-label">Title</label>
                                <input type="text" class="form-control" id="contact_title" name="contact_title"
                                       value="<?= htmlspecialchars($pf['title']) ?>">
                            </div>
                        </div>
                        <?php endif; ?>

                        </div><!-- /#contact-fields -->

                        <button type="submit" class="btn btn-primary">Request Partnership</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
