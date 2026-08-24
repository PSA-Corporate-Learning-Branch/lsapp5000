<?php

/**
 * Onboarding Page
 *
 * Shown to users who authenticate via IDIR but are not yet in the people table.
 * Queries the demographic API to pre-fill their profile and allows them to
 * request access. Corporate Learning staff are auto-approved.
 */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/onboarding_helpers.php';

$base = APP_BASE_PATH;

// Get the authenticated IDIR — if none, this page shouldn't be accessible
$username = getAuthenticatedUser();
if (!$username) {
    showAccessDenied('Authentication Required', 'You must be authenticated to access this resource.');
    exit;
}

// If they're already in the people table, redirect to the app. Partner
// administrators go straight to the LearningHUB — sending them to '/' would
// just bounce off requireAuth() a second time (#453). Onboarding is also the
// path that could otherwise launder a partner into a staff account: they land
// here, file an access_requests row, and come out the other side at level 0.
$existingUser = getUserData($username);
if ($existingUser) {
    header('Location: ' . onboardingDestinationFor($existingUser, $base, LEARNINGHUB_BASE_PATH));
    exit;
}

// Check for existing access request
$stmt = $db->prepare("SELECT * FROM access_requests WHERE kind = 'staff' AND LOWER(idir) = LOWER(:idir) LIMIT 1");
$stmt->execute([':idir' => $username]);
$existingRequest = $stmt->fetch(PDO::FETCH_ASSOC);

$message = '';
$messageType = '';
$apiRecord = null;
$profile = null;
$name = '';
$email = '';
$title = '';
$phone = '';
$department = '';
$firstName = '';
$lastName = '';
$l1Program = '';
$division = '';
$branch = '';
$guid = '';
$apiJson = '';

// Handle the "Request Access" form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$existingRequest) {
    requireCSRFToken();
    require_once __DIR__ . '/includes/demographic_client.php';

    // Always re-query the demographic API server-side on submit.
    // Hidden form fields are display-only and must never decide access.
    $apiRecord = queryDemographicAPI($username);
    if ($apiRecord === null) {
        $message = 'We could not verify your employee profile right now. Please try again later or contact the Corporate Learning team.';
        $messageType = 'danger';
    } else {
        $profile = buildOnboardingProfile($username, $apiRecord);
        $name = $profile['name'];
        $email = $profile['email'];
        $title = $profile['title'];
        $phone = $profile['phone'];
        $department = $profile['department'];
        $firstName = $profile['first_name'];
        $lastName = $profile['last_name'];
        $l1Program = $profile['level1_program'];
        $division = $profile['division'];
        $branch = $profile['branch'];
        $guid = $profile['guid'];
        $apiJson = $profile['api_response_json'];

        if (!onboardingProfileHasRequiredFields($profile)) {
            $message = 'Your employee profile is missing required fields. Please contact the Corporate Learning team.';
            $messageType = 'danger';
        }
    }

    if ($message === '' && $profile !== null) {
        // Auto-approve only from the server-verified demographic record.
        if (shouldAutoApproveOnboarding($profile)) {
            $resolvedRole = $branch ? resolveTeamFromBranch($branch) : null;

            $db->beginTransaction();
            try {
                // Insert into people as Active with team assignment
                $stmt = $db->prepare("
                    INSERT INTO people (idir, name, first_name, last_name, email, title, status, super, role, level1_program, level2_division, level3_branch, guid, last_audited_at)
                    VALUES (:idir, :name, :first_name, :last_name, :email, :title, 'Active', '0', :role, :l1_program, :l2_division, :branch, :guid, datetime('now', 'localtime'))
                ");
                $stmt->execute([
                    ':idir' => $username,
                    ':name' => $name,
                    ':first_name' => $firstName,
                    ':last_name' => $lastName,
                    ':email' => $email,
                    ':title' => $title,
                    ':role' => $resolvedRole,
                    ':l1_program' => $l1Program,
                    ':l2_division' => $division,
                    ':branch' => $branch,
                    ':guid' => $guid,
                ]);

                // Record the auto-approved request
                $stmt = $db->prepare("
                    INSERT INTO access_requests (idir, name, email, title, phone, department, division, branch, api_response_json, status, reviewed_by, reviewed_at)
                    VALUES (:idir, :name, :email, :title, :phone, :dept, :div, :branch, :api_json, 'Approved', 'auto:corporate-learning', datetime('now', 'localtime'))
                ");
                $stmt->execute([
                    ':idir' => $username,
                    ':name' => $name,
                    ':email' => $email,
                    ':title' => $title,
                    ':phone' => $phone,
                    ':dept' => $department,
                    ':div' => $division,
                    ':branch' => $branch,
                    ':api_json' => $apiJson,
                ]);

                $db->commit();

                // Send welcome + admin notification emails
                require_once __DIR__ . '/includes/email_service.php';
                $appUrl = appAbsoluteBaseUrl();
                triggerEmailEvent('account.created', [
                    'user_name' => $name,
                    'user_idir' => $username,
                    'user_email' => $email,
                    'user_title' => $title,
                    'user_division' => $division,
                    'user_branch' => $branch,
                    'creation_method' => 'Auto-approved (Corporate Learning)',
                    'submitter_email' => $email,
                    'profile_url' => $appUrl . 'person.php?id=' . urlencode($username),
                    'app_url' => $appUrl,
                ], ['corporate.learning.admin@gov.bc.ca']);

                // Clear session so it re-authenticates with the new people record
                session_destroy();
                session_start();

                header('Location: ' . $base . '/');
                exit;
            } catch (Exception $e) {
                $db->rollBack();
                app_log('error', 'Auto-approve failed for $username', ['error' => $e->getMessage()]);
                $message = 'An error occurred. Please try again.';
                $messageType = 'danger';
            }
        } else {
            // Manual approval — create a pending request
            try {
                $stmt = $db->prepare("
                    INSERT INTO access_requests (idir, name, email, title, phone, department, division, branch, api_response_json, status)
                    VALUES (:idir, :name, :email, :title, :phone, :dept, :div, :branch, :api_json, 'Pending')
                ");
                $stmt->execute([
                    ':idir' => $username,
                    ':name' => $name,
                    ':email' => $email,
                    ':title' => $title,
                    ':phone' => $phone,
                    ':dept' => $department,
                    ':div' => $division,
                    ':branch' => $branch,
                    ':api_json' => $apiJson,
                ]);

                // Send confirmation + admin notification emails
                require_once __DIR__ . '/includes/email_service.php';
                $appUrl = appAbsoluteBaseUrl();
                triggerEmailEvent('account.requested', [
                    'user_name' => $name,
                    'user_idir' => $username,
                    'user_email' => $email,
                    'user_title' => $title,
                    'user_division' => $division,
                    'user_branch' => $branch,
                    'submitter_email' => $email,
                    'review_url' => $appUrl . 'people.php',
                    'app_url' => $appUrl,
                ], ['corporate.learning.admin@gov.bc.ca']);

                // Reload the existing request to show the pending state
                $stmt = $db->prepare("SELECT * FROM access_requests WHERE kind = 'staff' AND LOWER(idir) = LOWER(:idir) LIMIT 1");
                $stmt->execute([':idir' => $username]);
                $existingRequest = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                app_log('error', 'Access request failed for $username', ['error' => $e->getMessage()]);
                $message = 'An error occurred submitting your request. Please try again.';
                $messageType = 'danger';
            }
        }
    }
}

// If no existing request, query the demographic API
if (!$existingRequest) {
    require_once __DIR__ . '/includes/demographic_client.php';
    $apiRecord = queryDemographicAPI($username);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request Access - PSA Corporate Learning Branch - Kepler</title>
    <script>document.documentElement.setAttribute('data-bs-theme', window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');</script>
    <link href="<?= $base ?>/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= $base ?>/assets/vendor/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?= $base ?>/assets/css/basic.css" rel="stylesheet">
</head>
<body>
    <main class="container py-5">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">

                <div class="text-center mb-4">
                    <span class="fw-bold fs-4">LSApp</span>
                    <p class="text-body-secondary mt-2">Corporate Learning Branch - Kepler</p>
                </div>

                <div class="mb-4">
                    <p>LSApp is the Corporate Learning Branch's course management system &mdash; the central tool for managing BC Public Service learning programs, tracking class schedules and enrolments, coordinating with learning partners, and supporting the branch's operational workflows.</p>
                    <p class="text-body-secondary small mb-0">Through LSApp, team members can browse the course catalog, view upcoming classes, manage people and teams, review learning resources, submit course change requests, and access analytics dashboards.</p>
                </div>

                <?php if ($message) : ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType) ?>" role="alert">
                        <?= htmlspecialchars($message) ?>
                    </div>
                <?php endif; ?>

                <?php if ($existingRequest && $existingRequest['status'] === 'Pending') : ?>
                    <!-- State A: Pending request -->
                    <div class="card border-info-subtle">
                        <div class="card-header bg-info-subtle">
                            <h1 class="h5 mb-0"><i class="bi bi-hourglass-split"></i> Access Request Pending</h1>
                        </div>
                        <div class="card-body">
                            <p>Your access request has been submitted and is awaiting review.</p>
                            <dl class="row mb-0">
                                <dt class="col-sm-4">Name</dt>
                                <dd class="col-sm-8"><?= htmlspecialchars($existingRequest['name']) ?></dd>
                                <dt class="col-sm-4">Email</dt>
                                <dd class="col-sm-8"><?= htmlspecialchars($existingRequest['email']) ?></dd>
                                <dt class="col-sm-4">Requested</dt>
                                <dd class="col-sm-8"><?= date('M j, Y', strtotime($existingRequest['created_at'])) ?></dd>
                            </dl>
                        </div>
                        <div class="card-footer text-body-secondary">
                            A team member will review your request shortly. You will gain access once approved.
                        </div>
                    </div>

                <?php elseif ($existingRequest && $existingRequest['status'] === 'Denied') : ?>
                    <!-- State B: Denied request -->
                    <div class="card border-danger-subtle">
                        <div class="card-header bg-danger-subtle">
                            <h1 class="h5 mb-0"><i class="bi bi-x-circle"></i> Access Request Not Approved</h1>
                        </div>
                        <div class="card-body">
                            <p>Your access request was not approved at this time.</p>
                            <p class="mb-0">If you believe this is in error, please contact the Corporate Learning team for assistance.</p>
                        </div>
                    </div>

                <?php elseif ($apiRecord) : ?>
                    <!-- State C: New visitor with API data -->
                    <?php
                    $displayName = extractDisplayName($apiRecord);
                    $email = extractEmail($apiRecord);
                    $title = $apiRecord['position_title'] ?? '';
                    $phone = $apiRecord['phone'] ?? '';
                    $department = $apiRecord['Organization'] ?? '';
                    $firstName = extractFirstName($apiRecord);
                    $lastName = extractLastName($apiRecord);
                    $l1Program = $apiRecord['level1_program'] ?? '';
                    $division = $apiRecord['level2_division'] ?? '';
                    $branch = $apiRecord['level3_branch'] ?? '';
                    $guid = $apiRecord['GUID'] ?? '';
                    $isCorporateLearning = $division === 'Corporate Learning';
                    ?>

                    <div class="card">
                        <div class="card-header bg-primary-subtle">
                            <h1 class="h5 mb-0">
                                <?php if ($isCorporateLearning) : ?>
                                    <i class="bi bi-person-check"></i> Welcome, Colleague
                                <?php else : ?>
                                    <i class="bi bi-person-plus"></i> Request Access
                                <?php endif; ?>
                            </h1>
                        </div>
                        <div class="card-body">
                            <?php if ($isCorporateLearning) : ?>
                                <p>Welcome to Kepler! As a member of Corporate Learning, your account will be created automatically.</p>
                            <?php else : ?>
                                <p>We found your profile in the employee directory. Please confirm your details and request access to the system.</p>
                            <?php endif; ?>

                            <div class="card bg-body-tertiary-subtle mb-3">
                                <div class="card-body">
                                    <dl class="row mb-0">
                                        <dt class="col-sm-4">Name</dt>
                                        <dd class="col-sm-8"><?= htmlspecialchars($displayName) ?></dd>

                                        <dt class="col-sm-4">IDIR</dt>
                                        <dd class="col-sm-8"><code><?= htmlspecialchars($username) ?></code></dd>

                                        <?php if ($email) : ?>
                                        <dt class="col-sm-4">Email</dt>
                                        <dd class="col-sm-8"><?= htmlspecialchars($email) ?></dd>
                                        <?php endif; ?>

                                        <?php if ($title) : ?>
                                        <dt class="col-sm-4">Position</dt>
                                        <dd class="col-sm-8"><?= htmlspecialchars($title) ?></dd>
                                        <?php endif; ?>

                                        <?php if ($department) : ?>
                                        <dt class="col-sm-4">Organization</dt>
                                        <dd class="col-sm-8"><?= htmlspecialchars($department) ?></dd>
                                        <?php endif; ?>

                                        <?php if ($division) : ?>
                                        <dt class="col-sm-4">Division</dt>
                                        <dd class="col-sm-8"><?= htmlspecialchars($division) ?></dd>
                                        <?php endif; ?>

                                        <?php if ($branch) : ?>
                                        <dt class="col-sm-4">Branch</dt>
                                        <dd class="col-sm-8"><?= htmlspecialchars($branch) ?></dd>
                                        <?php endif; ?>
                                    </dl>
                                </div>
                            </div>

                            <form method="post">
                                <?= csrfField() ?>
                                <?php if ($isCorporateLearning) : ?>
                                    <button type="submit" class="btn btn-primary btn-lg w-100">
                                        <i class="bi bi-box-arrow-in-right"></i> Activate My Account
                                    </button>
                                <?php else : ?>
                                    <button type="submit" class="btn btn-primary btn-lg w-100">
                                        <i class="bi bi-send"></i> Request Access
                                    </button>
                                <?php endif; ?>
                            </form>
                        </div>
                    </div>

                <?php else : ?>
                    <!-- State D: No API data / API not configured -->
                    <div class="card border-warning-subtle">
                        <div class="card-header bg-warning-subtle">
                            <h1 class="h5 mb-0"><i class="bi bi-shield-lock"></i> Access Required</h1>
                        </div>
                        <div class="card-body">
                            <p>You are authenticated as <code><?= htmlspecialchars($username) ?></code> but do not have access to this application.</p>
                            <p class="mb-0">Please contact the Corporate Learning team to request access.</p>
                        </div>
                    </div>
                <?php endif; ?>

            </div>
        </div>
    </main>
</body>
</html>
