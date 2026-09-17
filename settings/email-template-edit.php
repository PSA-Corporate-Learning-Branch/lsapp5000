<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/email_service.php';

requireAuth(1);

$base = APP_BASE_PATH;
$slug = $_GET['slug'] ?? '';
$message = '';
$messageType = '';
repairDefaultEmailTemplates();

$templatesUrl = $base . '/settings/email-notifications.php?tab=templates';

if (!$slug) {
    header("Location: $templatesUrl");
    exit;
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $recipientType = $_POST['recipient_type'] ?? 'function';
    $recipientFunctionId = null;

    if ($recipientType === 'function') {
        $recipientFunctionId = (int)($_POST['recipient_function_id'] ?? 0);
        if ($recipientFunctionId <= 0) {
            $message = 'Select a function group when recipient type is Function group.';
            $messageType = 'danger';
        }
    }

    if ($messageType !== 'danger') {
        $stmt = $db->prepare("
            UPDATE email_templates SET
                name = ?,
                description = ?,
                subject = ?,
                body_html = ?,
                body_text = ?,
                recipient_type = ?,
                recipient_function_id = ?,
                from_email = ?,
                is_active = ?,
                allow_daily_digest = ?,
                updated_at = datetime('now', 'localtime')
            WHERE slug = ?
        ");
        $stmt->execute([
            sanitizeText($_POST['name'] ?? ''),
            sanitizeText($_POST['description'] ?? ''),
            sanitizeText($_POST['subject'] ?? ''),
            $_POST['body_html'] ?? '',
            $_POST['body_text'] ?? '',
            $recipientType,
            $recipientFunctionId,
            trim($_POST['from_email'] ?? '') ?: 'Corporate.Learning.NoReply@gov.bc.ca',
            isset($_POST['is_active']) ? 1 : 0,
            isset($_POST['allow_daily_digest']) ? 1 : 0,
            $slug,
        ]);
        $message = 'Template updated.';
        $messageType = 'success';
    }
}

// Fetch the template
$stmt = $db->prepare("SELECT * FROM email_templates WHERE slug = ?");
$stmt->execute([$slug]);
$template = $stmt->fetch();

if (!$template) {
    header("Location: $templatesUrl");
    exit;
}

// Fetch functions for the dropdown
$functions = $db->query("SELECT id, category, name FROM functions ORDER BY category, name")->fetchAll();

$page_title = 'Edit: ' . $template['name'];
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $templatesUrl ?>">Email Templates</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($template['name']) ?></li>
        </ol>
    </nav>

    <?php if ($message) : ?>
        <div class="alert alert-<?= $messageType ?>"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-md-8">
            <h1 class="h3 mb-4">Edit Template</h1>

            <form method="post" action="">
                <?php if (isChangeNotificationEvent($template['event_trigger'])) : ?>
                    <p class="alert alert-info">Change request notifications are combined into one activity summary per person and request after about 10 minutes, or included in their daily digest. Active status and recipient settings still apply. The summary replaces the individual subject and body below and follows the recipient's delivery preference.</p>
                <?php endif; ?>
                <?= csrfField() ?>

                <div class="mb-3">
                    <label for="name" class="form-label">Template Name</label>
                    <input type="text" class="form-control" id="name" name="name" required
                           value="<?= htmlspecialchars($template['name']) ?>">
                </div>

                <div class="mb-3">
                    <label for="description" class="form-label">Description</label>
                    <input type="text" class="form-control" id="description" name="description"
                           value="<?= htmlspecialchars($template['description'] ?? '') ?>">
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label for="slug" class="form-label">Slug</label>
                        <input type="text" class="form-control" id="slug" value="<?= htmlspecialchars($template['slug']) ?>" disabled>
                    </div>
                    <div class="col-md-6">
                        <label for="event_trigger" class="form-label">Event Trigger</label>
                        <input type="text" class="form-control" id="event_trigger" value="<?= htmlspecialchars($template['event_trigger']) ?>" disabled>
                    </div>
                </div>

                <hr class="my-4">

                <div class="mb-3">
                    <label for="subject" class="form-label">Subject</label>
                    <input type="text" class="form-control" id="subject" name="subject" required
                           value="<?= htmlspecialchars($template['subject']) ?>">
                    <div class="form-text">Use <code>{{placeholder}}</code> tokens for dynamic values.</div>
                </div>

                <div class="mb-3">
                    <label for="body_html" class="form-label">HTML Body</label>
                    <textarea class="form-control font-monospace" id="body_html" name="body_html" rows="10"><?= htmlspecialchars($template['body_html'] ?? '') ?></textarea>
                </div>

                <div class="mb-3">
                    <label for="body_text" class="form-label">Plain Text Body</label>
                    <textarea class="form-control font-monospace" id="body_text" name="body_text" rows="6"><?= htmlspecialchars($template['body_text'] ?? '') ?></textarea>
                </div>

                <hr class="my-4">

                <fieldset class="mb-3">
                    <legend class="h6">Recipient Type</legend>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="recipient_type" id="rt_function"
                               value="function" <?= $template['recipient_type'] === 'function' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="rt_function">
                            Function group (people assigned to a function)
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="recipient_type" id="rt_superusers"
                               value="superusers" <?= $template['recipient_type'] === 'superusers' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="rt_superusers">
                            Superusers (all active superusers with an email address)
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="recipient_type" id="rt_submitter"
                               value="submitter" <?= $template['recipient_type'] === 'submitter' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="rt_submitter">
                            Submitter (from context <code>submitter_email</code>)
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="recipient_type" id="rt_dynamic"
                               value="dynamic" <?= $template['recipient_type'] === 'dynamic' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="rt_dynamic">
                            Dynamic (provided by calling code)
                        </label>
                    </div>
                </fieldset>

                <div class="mb-3">
                    <label for="recipient_function_id" class="form-label">Function Group</label>
                    <select class="form-select" id="recipient_function_id" name="recipient_function_id">
                        <option value="">— Select a function —</option>
                        <?php foreach ($functions as $f) : ?>
                            <option value="<?= $f['id'] ?>" <?= ($template['recipient_function_id'] == $f['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($f['category'] . ' — ' . $f['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Only used when recipient type is "Function group". Superuser, submitter, and dynamic templates do not need a function group.</div>
                </div>

                <div class="mb-3">
                    <label for="from_email" class="form-label">From Email</label>
                    <input type="email" class="form-control" id="from_email" name="from_email"
                           value="<?= htmlspecialchars($template['from_email'] ?? '') ?>">
                </div>

                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="is_active" name="is_active" value="1"
                           <?= $template['is_active'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="is_active">Active</label>
                </div>

                <div class="form-check mb-4">
                    <input class="form-check-input" type="checkbox" id="allow_daily_digest" name="allow_daily_digest" value="1"
                           <?= !empty($template['allow_daily_digest']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="allow_daily_digest">
                        Allow in daily digest
                    </label>
                    <div class="form-text">
                        When a recipient has opted into daily digests on their profile, this
                        template is rolled into their once-a-day summary instead of being sent
                        immediately.
                    </div>
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                    <a href="<?= $templatesUrl ?>" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>

        <div class="col-md-4">
            <div class="card bg-body-tertiary-subtle">
                <div class="card-body">
                    <h2 class="h6 mb-3">Available Placeholders</h2>
                    <p class="text-body-secondary small">Use <code>{{name}}</code> syntax in the subject and body fields. Available placeholders depend on the event trigger.</p>

                    <h3 class="h6 mt-3 mb-2"><code>partner.requested</code></h3>
                    <ul class="small mb-3">
                        <li><code>{{partner_name}}</code></li>
                        <li><code>{{contact_name}}</code></li>
                        <li><code>{{contact_email}}</code></li>
                        <li><code>{{submitter_email}}</code></li>
                        <li><code>{{admin_url}}</code></li>
                    </ul>

                    <h3 class="h6 mb-2"><code>partner.approved</code></h3>
                    <ul class="small mb-3">
                        <li><code>{{partner_name}}</code></li>
                        <li><code>{{approved_by}}</code></li>
                        <li><code>{{dashboard_url}}</code></li>
                    </ul>

                    <h3 class="h6 mb-2"><code>class.bulk_requested</code></h3>
                    <ul class="small mb-0">
                        <li><code>{{requestor_name}}</code></li>
                        <li><code>{{course_name}}</code></li>
                        <li><code>{{request_count}}</code></li>
                        <li><code>{{request_summary}}</code> — HTML table</li>
                        <li><code>{{request_list}}</code> — plain-text list</li>
                        <li><code>{{course_url}}</code></li>
                        <li><code>{{submitted_at}}</code></li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
