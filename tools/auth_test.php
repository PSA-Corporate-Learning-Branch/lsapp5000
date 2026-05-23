<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

if (php_sapi_name() !== 'cli-server') {
    requireAuth(true);
}

// For testing purposes, allow setting a test user via query parameter
if (isset($_GET['test_user']) && !isset($_SERVER['REMOTE_USER'])) {
    setTestUser($_GET['test_user']);
    header('Location: auth_test.php');
    exit;
}

if (isset($_GET['clear_test'])) {
    clearTestUser();
    session_destroy();
    header('Location: auth_test.php');
    exit;
}

$authStatus = getAuthStatus();
$currentUser = getCurrentUser();

$page_title = 'Authentication Test';
include __DIR__ . '/../includes/header.php';
?>

<div class="container mt-4">
    <h1>Authentication Test Page</h1>

    <div class="row mt-4">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h5>Authentication Status</h5>
                </div>
                <div class="card-body">
                    <dl class="row">
                        <dt class="col-sm-5">Authenticated:</dt>
                        <dd class="col-sm-7">
                            <?php if ($authStatus['authenticated']) : ?>
                                <span class="badge bg-success">Yes</span>
                            <?php else : ?>
                                <span class="badge bg-danger">No</span>
                            <?php endif; ?>
                        </dd>

                        <dt class="col-sm-5">REMOTE_USER:</dt>
                        <dd class="col-sm-7">
                            <code><?= htmlspecialchars($authStatus['remote_user'] ?? 'Not set') ?></code>
                        </dd>

                        <dt class="col-sm-5">Username (IDIR):</dt>
                        <dd class="col-sm-7">
                            <?= htmlspecialchars($authStatus['username'] ?? 'N/A') ?>
                        </dd>

                        <dt class="col-sm-5">Full Name:</dt>
                        <dd class="col-sm-7">
                            <?= htmlspecialchars($authStatus['name'] ?? 'N/A') ?>
                        </dd>

                        <dt class="col-sm-5">Super User:</dt>
                        <dd class="col-sm-7">
                            <?php if ($authStatus['super_user']) : ?>
                                <span class="badge bg-warning text-dark">Yes</span>
                            <?php else : ?>
                                <span class="badge bg-secondary">No</span>
                            <?php endif; ?>
                        </dd>

                        <dt class="col-sm-5">Dev Mode:</dt>
                        <dd class="col-sm-7">
                            <?php if ($authStatus['dev_mode']) : ?>
                                <span class="badge bg-info">Active</span>
                            <?php else : ?>
                                <span class="badge bg-secondary">Inactive</span>
                            <?php endif; ?>
                        </dd>
                    </dl>
                </div>
            </div>

            <?php if ($currentUser) : ?>
            <div class="card mt-3">
                <div class="card-header">
                    <h5>User Details</h5>
                </div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-sm-5">IDIR:</dt>
                        <dd class="col-sm-7"><?= htmlspecialchars($currentUser['idir']) ?></dd>

                        <dt class="col-sm-5">Name:</dt>
                        <dd class="col-sm-7"><?= htmlspecialchars($currentUser['name']) ?></dd>

                        <dt class="col-sm-5">Email:</dt>
                        <dd class="col-sm-7"><?= htmlspecialchars($currentUser['email'] ?? 'N/A') ?></dd>

                        <dt class="col-sm-5">Title:</dt>
                        <dd class="col-sm-7"><?= htmlspecialchars($currentUser['title'] ?? 'N/A') ?></dd>

                        <dt class="col-sm-5">Super Flag:</dt>
                        <dd class="col-sm-7"><?= $currentUser['super'] == 1 ? 'Yes' : 'No' ?></dd>
                    </dl>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h5>Test Functions</h5>
                </div>
                <div class="card-body">
                    <?php if (!isset($_SERVER['REMOTE_USER'])) : ?>
                    <h6>Set Test User</h6>
                    <p class="text-body-secondary">For development only - simulates REMOTE_USER</p>
                    <form method="get" class="mb-3">
                        <div class="input-group">
                            <input type="text" name="test_user" class="form-control"
                                   placeholder="IDIR\username" value="IDIR\">
                            <button type="submit" class="btn btn-primary">Set Test User</button>
                        </div>
                    </form>

                        <?php if ($authStatus['dev_mode']) : ?>
                    <a href="?clear_test=1" class="btn btn-warning">Clear Test User</a>
                        <?php endif; ?>
                    <?php else : ?>
                    <div class="alert alert-info">
                        REMOTE_USER is set by the web server. Test mode disabled.
                    </div>
                    <?php endif; ?>

                    <hr class="my-3">

                    <h6>Test Pages</h6>
                    <div class="list-group">
                        <a href="../courses.php" class="list-group-item list-group-item-action">
                            Courses (requires basic auth)
                        </a>
                        <a href="../course_edit.php?id=1" class="list-group-item list-group-item-action">
                            Edit Course (requires super user)
                        </a>
                        <a href="../people.php" class="list-group-item list-group-item-action">
                            People (requires basic auth)
                        </a>
                    </div>
                </div>
            </div>

            <div class="card mt-3">
                <div class="card-header">
                    <h5>Sample Users in Database</h5>
                </div>
                <div class="card-body">
                    <?php
                    // Get a few sample users for testing
                    $sampleUsers = $db->query("SELECT idir, name, super FROM _people LIMIT 5")->fetchAll();
                    ?>
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>IDIR</th>
                                <th>Name</th>
                                <th>Super</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sampleUsers as $user) : ?>
                            <tr>
                                <td><code><?= htmlspecialchars($user['idir']) ?></code></td>
                                <td><?= htmlspecialchars($user['name']) ?></td>
                                <td>
                                    <?php if ($user['super'] == 1) : ?>
                                        <span class="badge bg-warning text-dark">Yes</span>
                                    <?php else : ?>
                                        <span class="badge bg-secondary">No</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <small class="text-body-secondary">
                        Use format: <code>IDIR\[username]</code> when testing
                    </small>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
