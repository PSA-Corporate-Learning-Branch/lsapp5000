<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/surveys_db.php';

requireAuth(1);

$base = APP_BASE_PATH;
$sDb = getSurveysDb();

$id = (int)($_GET['id'] ?? 0);
if (!$id) {
    header("Location: $base/surveys/");
    exit;
}

$survey = $sDb->prepare("SELECT * FROM surveys WHERE id = ?");
$survey->execute([$id]);
$survey = $survey->fetch();

if (!$survey) {
    header("Location: $base/surveys/");
    exit;
}

// Get course name from main DB
$courseName = '';
if ($survey['course_id']) {
    $cStmt = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
    $cStmt->execute([$survey['course_id']]);
    $courseName = $cStmt->fetchColumn() ?: '';
}

// Parse questions
$questions = json_decode($survey['questions_json'] ?? '[]', true) ?: [];

// Flash message
$flash = getFlash();

$page_title = 'Edit Survey: ' . ($survey['name'] ?: 'Unnamed');
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid p-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb mb-0">
            <li class="breadcrumb-item"><a href="<?= $base ?>/surveys/" class="text-decoration-none">Surveys</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($survey['name'] ?: 'Unnamed') ?></li>
        </ol>
    </nav>

    <?php if ($flash) : ?>
    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> py-2 small" role="alert"><?= htmlspecialchars($flash['message']) ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card mb-4">
                <div class="card-header">
                    <h1 class="h5 mb-0"><?= htmlspecialchars($survey['name'] ?: 'Unnamed Survey') ?></h1>
                </div>
                <div class="card-body">
                    <form method="post" action="<?= $base ?>/surveys/update.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="id" value="<?= $survey['id'] ?>">

                        <div class="mb-3">
                            <label for="status" class="form-label">Status</label>
                            <select name="status" id="status" class="form-select">
                                <?php foreach (['pending', 'active', 'inactive'] as $s) : ?>
                                <option value="<?= $s ?>" <?= $survey['status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="form_secret" class="form-label">CHEFS Form Secret</label>
                            <input type="password" name="form_secret" id="form_secret" class="form-control"
                                   placeholder="<?= $survey['form_secret_encrypted'] ? 'Secret is set (enter new value to change)' : 'Enter CHEFS form secret' ?>"
                                   autocomplete="off">
                            <div class="form-text">Minimum 30 characters. Encrypted at rest.</div>
                        </div>

                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </form>
                </div>
            </div>

            <?php if (!empty($questions)) : ?>
            <div class="card">
                <div class="card-header">
                    <h2 class="h6 mb-0">Questions (<?= count($questions) ?>)</h2>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Key</th>
                                <th scope="col">Label</th>
                                <th scope="col">Type</th>
                                <th scope="col">Options</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($questions as $key => $q) : ?>
                            <tr>
                                <td><code class="small"><?= htmlspecialchars($key) ?></code></td>
                                <td><?= htmlspecialchars($q['label'] ?? '') ?></td>
                                <td><span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($q['inputType'] ?? '') ?></span></td>
                                <td>
                                    <?php if (!empty($q['values'])) : ?>
                                        <?php foreach ($q['values'] as $vk => $vl) : ?>
                                            <span class="badge bg-body-tertiary text-body-secondary me-1"><?= htmlspecialchars($vl) ?></span>
                                        <?php endforeach; ?>
                                    <?php else : ?>
                                        <span class="text-body-secondary">Free text</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header">
                    <h2 class="h6 mb-0">Details</h2>
                </div>
                <div class="card-body small">
                    <dl class="row mb-0">
                        <dt class="col-sm-5">Form ID</dt>
                        <dd class="col-sm-7"><code><?= htmlspecialchars($survey['form_id']) ?></code></dd>

                        <dt class="col-sm-5">Status</dt>
                        <dd class="col-sm-7">
                            <?php $sc = match ($survey['status']) {
                                'active' => 'success', 'pending' => 'warning', default => 'secondary'
                            }; ?>
                            <span class="badge bg-<?= $sc ?>-subtle text-<?= $sc ?>-emphasis"><?= htmlspecialchars($survey['status']) ?></span>
                        </dd>

                        <?php if ($courseName) : ?>
                        <dt class="col-sm-5">Course</dt>
                        <dd class="col-sm-7"><a href="<?= $base ?>/course.php?id=<?= urlencode($survey['course_id']) ?>" class="text-decoration-none"><?= htmlspecialchars($courseName) ?></a></dd>
                        <?php endif; ?>

                        <dt class="col-sm-5">Secret</dt>
                        <dd class="col-sm-7"><?= $survey['form_secret_encrypted'] ? '<span class="text-success">Set</span>' : '<span class="text-danger">Not set</span>' ?></dd>

                        <dt class="col-sm-5">Version</dt>
                        <dd class="col-sm-7"><?= $survey['published_version'] ?? 'Unknown' ?></dd>

                        <dt class="col-sm-5">Questions</dt>
                        <dd class="col-sm-7"><?= count($questions) ?></dd>

                        <?php if ($survey['last_chefs_updated_at']) : ?>
                        <dt class="col-sm-5">CHEFS Updated</dt>
                        <dd class="col-sm-7"><?= date('M j, Y', strtotime($survey['last_chefs_updated_at'])) ?></dd>
                        <?php endif; ?>

                        <?php if ($survey['last_responses_synced_at']) : ?>
                        <dt class="col-sm-5">Last Synced</dt>
                        <dd class="col-sm-7"><?= date('M j, Y g:ia', strtotime($survey['last_responses_synced_at'])) ?></dd>
                        <?php endif; ?>
                    </dl>
                </div>
            </div>
            
            <?php if ($survey['status'] === 'active' && $survey['form_secret_encrypted']) : ?>
                <?php if (isSuperUser()) : ?>
                    <form method="post" action="<?= $base ?>/surveys/sync.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="id" value="<?= $survey['id'] ?>">
                        <input type="hidden" name="sync" value="full">
                        <button type="submit" class="btn btn-outline-info w-100 mb-3">
                            <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i> Force Full Sync (Super)
                        </button>
                    </form>
                    <div class="alert alert-info" role="alert">
                        Sync everything, including form version. For use while while we add question types
                        that exist in the response data, but are not fully supported.
                    </div>
                <?php endif; ?>

                <form method="post" action="<?= $base ?>/surveys/sync.php">
                    <?= csrfField() ?>
                    <input type="hidden" name="id" value="<?= $survey['id'] ?>">
                    <button type="submit" class="btn btn-outline-success w-100 mb-3">
                        <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i> Sync Responses
                    </button>
                </form>
            <?php endif; ?>

            <a href="<?= $base ?>/surveys/report.php?id=<?= $survey['id'] ?>" class="btn btn-outline-primary w-100">
                <i class="bi bi-bar-chart me-1" aria-hidden="true"></i> View Report
            </a>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
