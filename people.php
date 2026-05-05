<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

// Require authentication to view people
requireAuth();

/**
 * Render the Team cell for a person row. Branch teams link to the Teams page;
 * placeholder teams (Internal/External) show the team name as plain text.
 * Falls back to the raw Role value or an em-dash when no team is mapped.
 */
function renderTeamCell(array $person): string
{
    $teamId = $person['Role'] ?? '';
    $teamName = $person['team_name'] ?? '';
    $isBranch = !empty($person['team_is_branch']);

    if ($teamId === '' || $teamId === null) {
        return '<span class="text-body-secondary">—</span>';
    }

    if ($teamName === '') {
        return htmlspecialchars($teamId);
    }

    if ($isBranch) {
        return '<a href="teams.php?team%5B%5D=' . urlencode($teamId) . '" class="text-decoration-none">'
            . htmlspecialchars($teamName) . '</a>';
    }

    return '<span class="text-body-secondary">' . htmlspecialchars($teamName) . '</span>';
}

// Handle access request approval/denial
$requestMessage = '';
$requestMessageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $requestId = (int)($_POST['request_id'] ?? 0);
    $currentIdir = getAuthenticatedUser();

    if ($action === 'run_batch_audit' && isSuperUser()) {
        require_once __DIR__ . '/includes/demographic_client.php';

        $isAjax = isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json');

        $batchSize = 10;
        $delaySeconds = 1.5;
        $staleDays = 30;
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$staleDays} days"));

        $batchStmt = $db->prepare("
            SELECT IDIR, Name, first_name, last_name, Email, Title, Phone, Status, Role, level1_program, level2_division, level3_branch, jobcode_desc, GUID, audit_flag
            FROM people
            WHERE Status IN ('Active', 'On Hold') AND contractor_org IS NULL AND (last_audited_at IS NULL OR last_audited_at < :cutoff)
            ORDER BY CASE WHEN last_audited_at IS NULL THEN 0 ELSE 1 END, last_audited_at ASC
            LIMIT :limit
        ");
        $batchStmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
        $batchStmt->bindValue(':limit', $batchSize, PDO::PARAM_INT);
        $batchStmt->execute();
        $batch = $batchStmt->fetchAll(PDO::FETCH_ASSOC);

        $auditUpdated = 0;
        $auditFlagged = 0;
        $auditUnchanged = 0;
        $flaggedNames = [];
        $updatedNames = [];

        $updateFieldsStmt = $db->prepare("
            UPDATE people
            SET Name = COALESCE(NULLIF(:name, ''), Name),
                first_name = COALESCE(NULLIF(:first_name, ''), first_name),
                last_name = COALESCE(NULLIF(:last_name, ''), last_name),
                Email = COALESCE(NULLIF(:email, ''), Email),
                Title = COALESCE(NULLIF(:title, ''), Title),
                Status = :status,
                level1_program = COALESCE(NULLIF(:l1_program, ''), level1_program),
                level2_division = COALESCE(NULLIF(:l2_division, ''), level2_division),
                level3_branch = COALESCE(NULLIF(:branch, ''), level3_branch),
                jobcode_desc = COALESCE(NULLIF(:jobcode, ''), jobcode_desc),
                GUID = COALESCE(NULLIF(:guid, ''), GUID),
                Role = COALESCE(:role, Role),
                last_audited_at = datetime('now', 'localtime'), audit_flag = :flag
            WHERE IDIR = :idir
        ");
        $updateAuditOnlyStmt = $db->prepare("
            UPDATE people SET last_audited_at = datetime('now', 'localtime'), audit_flag = :flag WHERE IDIR = :idir
        ");

        foreach ($batch as $idx => $p) {
            $record = queryDemographicAPI($p['IDIR']);

            if ($record === null) {
                $flag = $p['audit_flag'] ?? 'not_found';
                $updateAuditOnlyStmt->execute([':idir' => $p['IDIR'], ':flag' => $flag]);
                $flaggedNames[] = ($p['Name'] ?? $p['IDIR']) . ' (' . $p['IDIR'] . ')';
                $auditFlagged++;
            } else {
                $apiName = extractDisplayName($record);
                $apiFirstName = extractFirstName($record);
                $apiLastName = extractLastName($record);
                $apiEmail = extractEmail($record);
                $apiTitle = $record['position_title'] ?? '';
                $apiL1Program = $record['level1_program'] ?? '';
                $apiL2Division = $record['level2_division'] ?? '';
                $apiBranch = $record['level3_branch'] ?? '';
                $apiJobcode = $record['jobcode_desc'] ?? '';
                $apiGuid = $record['GUID'] ?? '';
                $resolvedRole = $apiBranch ? resolveTeamFromBranch($apiBranch, $p['Role'] ?? null) : null;
                $emplStatus = resolveEmplStatus($record['EMPL_STATUS'] ?? 'A');

                $hasChanges = ($apiName && $apiName !== ($p['Name'] ?? ''))
                    || ($apiFirstName && $apiFirstName !== ($p['first_name'] ?? ''))
                    || ($apiLastName && $apiLastName !== ($p['last_name'] ?? ''))
                    || ($apiEmail && $apiEmail !== ($p['Email'] ?? ''))
                    || ($apiTitle && $apiTitle !== ($p['Title'] ?? ''))
                    || ($emplStatus['status'] !== ($p['Status'] ?? 'Active'))
                    || ($apiL1Program && $apiL1Program !== ($p['level1_program'] ?? ''))
                    || ($apiL2Division && $apiL2Division !== ($p['level2_division'] ?? ''))
                    || ($apiBranch && $apiBranch !== ($p['level3_branch'] ?? ''))
                    || ($apiJobcode && $apiJobcode !== ($p['jobcode_desc'] ?? ''))
                    || ($apiGuid && $apiGuid !== ($p['GUID'] ?? ''))
                    || ($resolvedRole && $resolvedRole !== ($p['Role'] ?? ''))
                    || ($emplStatus['flag'] !== null);

                if ($hasChanges) {
                    $updateFieldsStmt->execute([
                        ':idir' => $p['IDIR'],
                        ':name' => $apiName,
                        ':first_name' => $apiFirstName,
                        ':last_name' => $apiLastName,
                        ':email' => $apiEmail,
                        ':title' => $apiTitle,
                        ':status' => $emplStatus['status'],
                        ':l1_program' => $apiL1Program,
                        ':l2_division' => $apiL2Division,
                        ':branch' => $apiBranch,
                        ':jobcode' => $apiJobcode,
                        ':guid' => $apiGuid,
                        ':role' => $resolvedRole,
                        ':flag' => $emplStatus['flag'],
                    ]);
                    $updatedNames[] = $p['Name'] ?? $p['IDIR'];
                    $auditUpdated++;
                } else {
                    $updateAuditOnlyStmt->execute([':idir' => $p['IDIR'], ':flag' => null]);
                    $auditUnchanged++;
                }
            }

            if ($idx < count($batch) - 1) {
                usleep((int)($delaySeconds * 1_000_000));
            }
        }

        $total = count($batch);
        if ($total === 0) {
            $requestMessage = 'All people have been audited within the last 30 days.';
            $requestMessageType = 'info';
        } else {
            $parts = ["Audited $total people: $auditUpdated updated, $auditUnchanged unchanged, $auditFlagged flagged."];
            if (!empty($updatedNames)) {
                $parts[] = '<br><strong>Updated:</strong> ' . implode(', ', array_map('htmlspecialchars', $updatedNames));
            }
            if (!empty($flaggedNames)) {
                $parts[] = '<br><strong>Not found:</strong> ' . implode(', ', array_map('htmlspecialchars', $flaggedNames));
            }
            $requestMessage = implode('', $parts);
            $requestMessageType = $auditFlagged > 0 ? 'warning' : 'success';
        }

        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode([
                'message' => $requestMessage,
                'type' => $requestMessageType,
            ]);
            exit;
        }
    }

    if ($requestId && in_array($action, ['approve_request', 'deny_request']) && isAdmin()) {
        $reqStmt = $db->prepare("SELECT * FROM access_requests WHERE id = :id AND status = 'Pending'");
        $reqStmt->execute([':id' => $requestId]);
        $request = $reqStmt->fetch(PDO::FETCH_ASSOC);

        if ($request) {
            if ($action === 'approve_request') {
                $db->beginTransaction();
                try {
                    // Create the person
                    $insStmt = $db->prepare("
                        INSERT INTO people (IDIR, Name, Email, Title, Status, Super, Role)
                        VALUES (:idir, :name, :email, :title, 'Active', '0', NULL)
                    ");
                    $insStmt->execute([
                        ':idir' => $request['idir'],
                        ':name' => $request['name'],
                        ':email' => $request['email'],
                        ':title' => $request['title'],
                    ]);

                    // Update the request
                    $updStmt = $db->prepare("
                        UPDATE access_requests SET status = 'Approved', reviewed_by = :by, reviewed_at = datetime('now', 'localtime')
                        WHERE id = :id
                    ");
                    $updStmt->execute([':by' => $currentIdir, ':id' => $requestId]);

                    $db->commit();

                    // Send welcome + admin notification emails
                    require_once __DIR__ . '/includes/email_service.php';
                    $appUrl = appAbsoluteBaseUrl();
                    triggerEmailEvent('account.created', [
                        'user_name' => $request['name'],
                        'user_idir' => $request['idir'],
                        'user_email' => $request['email'],
                        'user_title' => $request['title'] ?? '',
                        'user_division' => $request['division'] ?? '',
                        'user_branch' => $request['branch'] ?? '',
                        'creation_method' => 'Manually approved by ' . $currentIdir,
                        'submitter_email' => $request['email'],
                        'profile_url' => $appUrl . 'person.php?id=' . urlencode($request['idir']),
                        'app_url' => $appUrl,
                    ], ['corporate.learning.admin@gov.bc.ca']);

                    $requestMessage = htmlspecialchars($request['name']) . ' has been approved and added to the system.';
                    $requestMessageType = 'success';
                } catch (Exception $e) {
                    $db->rollBack();
                    app_log('error', 'Access request approval failed', ['error' => $e->getMessage()]);
                    $requestMessage = 'Failed to approve request. Please try again.';
                    $requestMessageType = 'danger';
                }
            } elseif ($action === 'deny_request') {
                $updStmt = $db->prepare("
                    UPDATE access_requests SET status = 'Denied', reviewed_by = :by, reviewed_at = datetime('now', 'localtime')
                    WHERE id = :id
                ");
                $updStmt->execute([':by' => $currentIdir, ':id' => $requestId]);
                $requestMessage = 'Access request from ' . htmlspecialchars($request['name']) . ' has been denied.';
                $requestMessageType = 'info';
            }
        }
    }
}

// Last audit timestamp
$lastAuditRow = $db->query("SELECT MAX(last_audited_at) as last_audit FROM people WHERE last_audited_at IS NOT NULL")->fetch(PDO::FETCH_ASSOC);
$lastAuditAt = $lastAuditRow['last_audit'] ?? null;

// Load pending access requests
$pendingRequests = [];
try {
    $pendingRequests = $db->query("SELECT * FROM access_requests WHERE status = 'Pending' ORDER BY created_at ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Table may not exist yet
}

// Get filter parameters
$search = $_GET['search'] ?? '';
$status = $_GET['status'] ?? ['Active'];
$sortOrder = $_GET['sort'] ?? 'name';
$sortDir = $_GET['dir'] ?? 'asc';
if (!in_array($sortDir, ['asc', 'desc'])) {
    $sortDir = 'asc';
}

// Ensure arrays for multi-select filters
if (!is_array($status)) {
    $status = [];
}

// Build search conditions
$conditions = [];
$params = [];

// Search filter
if ($search) {
    $conditions[] = "(p.Name LIKE :search OR p.preferred_name LIKE :search OR p.Email LIKE :search OR p.IDIR LIKE :search OR p.Title LIKE :search OR p.Role LIKE :search OR t.name LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

// Status filter
if (!empty($status)) {
    $statusPlaceholders = [];
    foreach ($status as $index => $statusValue) {
        $placeholder = ':status' . $index;
        $statusPlaceholders[] = $placeholder;
        $params[$placeholder] = $statusValue;
    }
    $conditions[] = "p.Status IN (" . implode(',', $statusPlaceholders) . ")";
}

// Build query
$whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

// Sorting
$sqlDir = strtoupper($sortDir);
$validSorts = ['name', 'title', 'role', 'status', 'director', 'access'];
if (!in_array($sortOrder, $validSorts)) {
    $sortOrder = 'name';
}
$orderBy = match ($sortOrder) {
    'title' => "CASE WHEN p.Title IS NOT NULL AND p.Title != '' THEN p.Title ELSE 'ZZZ' END $sqlDir, p.Name ASC",
    'role' => "CASE WHEN t.name IS NOT NULL THEN t.name WHEN p.Role IS NOT NULL AND p.Role != '' THEN p.Role ELSE 'ZZZ' END $sqlDir, p.Name ASC",
    'status' => "p.Status $sqlDir, p.Name ASC",
    'director' => "CASE WHEN p.Director IS NOT NULL AND p.Director != '' THEN p.Director ELSE 'ZZZ' END $sqlDir, p.Name ASC",
    'access' => "p.role_level $sqlDir, p.Name ASC",
    default => "p.Name $sqlDir",
};

$query = "SELECT p.*, t.name AS team_name, t.is_branch AS team_is_branch
          FROM people p
          LEFT JOIN teams t ON t.id = p.Role
          $whereClause
          ORDER BY $orderBy";

$stmt = $db->prepare($query);
$stmt->execute($params);
$people = $stmt->fetchAll();


$page_title = 'People';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row gx-0">
            <!-- Sidebar Filters: collapsible at any size; default expanded on desktop, collapsed on mobile -->
            <aside class="app-sidebar col-md-3 bg-body-tertiary border-end" id="filtersSidebar">
                <div class="app-sidebar-inner p-4">
                    <h2 class="h5 mb-4">Filters</h2>
                    <form method="get" action="">
                        <!-- Search -->
                        <div class="mb-4">
                            <label for="search" class="form-label">Search</label>
                            <input type="text" class="form-control" id="search" name="search"
                                   value="<?= htmlspecialchars($search) ?>"
                                   placeholder="Name, email, IDIR, title, team...">
                        </div>

                        <!-- Status Filter -->
                        <div class="mb-4">
                            <label class="form-label">Status</label>
                            <?php
                            $statusOptions = $db->query("SELECT DISTINCT Status FROM people WHERE Status IS NOT NULL ORDER BY Status")->fetchAll(PDO::FETCH_COLUMN);
                            foreach ($statusOptions as $statusOption) :
                                ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="status[]"
                                       value="<?= htmlspecialchars($statusOption) ?>" id="status_<?= htmlspecialchars($statusOption) ?>"
                                       <?= in_array($statusOption, $status) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="status_<?= htmlspecialchars($statusOption) ?>">
                                    <?= htmlspecialchars($statusOption) ?>
                                </label>
                            </div>
                            <?php endforeach; ?>
                        </div>

                        <!-- Sort Order -->
                        <div class="mb-4">
                            <label for="sort" class="form-label">Sort By</label>
                            <select class="form-select" id="sort" name="sort">
                                <option value="name" <?= $sortOrder === 'name' ? 'selected' : '' ?>>Name</option>
                                <option value="role" <?= $sortOrder === 'role' ? 'selected' : '' ?>>Team</option>
                                <option value="title" <?= $sortOrder === 'title' ? 'selected' : '' ?>>Title</option>
                            </select>
                        </div>

                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-primary">Apply Filters</button>
                            <a href="people.php" class="btn btn-secondary">Clear All</a>
                        </div>
                    </form>
                </div>
            </aside>

            <main class="col p-3 p-md-4">
                <!-- Header -->
                <div class="bg-body-secondary-subtle p-3 p-md-4 mb-4 rounded">
                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">
                        <div class="d-flex align-items-center gap-2">
                            <button class="btn btn-outline-secondary app-sidebar-toggle" type="button" data-sidebar-target="#filtersSidebar" aria-expanded="true" aria-controls="filtersSidebar" aria-label="Toggle sidebar">
                                <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                            </button>
                            <div>
                                <h1 class="mb-2">People<?= docInfoIcon('docs/guides/people-and-teams.md', 'About People and Teams') ?></h1>
                                <p class="text-body-secondary mb-0">Staff and instructors in the learning system</p>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2 gap-md-3">
                            <span class="text-body-emphasis"><strong><?= count($people) ?></strong> people found</span>
                            <?php if (isAdmin()) : ?>
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <?php if ($lastAuditAt) : ?>
                                        <span class="text-body-secondary small" id="lastAuditTime">Last audit: <?= date('M j, Y g:i A', strtotime($lastAuditAt)) ?></span>
                                    <?php endif; ?>
                                    <form method="post" class="d-inline" id="batchAuditForm">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="run_batch_audit">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary" id="batchAuditBtn">
                                            <i class="bi bi-arrow-repeat"></i> Audit Batch
                                        </button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div id="batchAuditAlert"></div>
                <?php if ($requestMessage) : ?>
                    <div class="alert alert-<?= $requestMessageType ?> alert-dismissible" role="alert">
                        <?= $requestMessage ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <?php if (!empty($pendingRequests) && isAdmin()) : ?>
                    <div class="card border-warning-subtle mb-4">
                        <div class="card-header bg-warning-subtle d-flex justify-content-between align-items-center">
                            <h2 class="h5 mb-0">
                                <i class="bi bi-person-plus"></i> Pending Access Requests
                            </h2>
                            <span class="badge bg-warning text-dark"><?= count($pendingRequests) ?></span>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">Name</th>
                                            <th scope="col">Email</th>
                                            <th scope="col">Division</th>
                                            <th scope="col">Requested</th>
                                            <th scope="col">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pendingRequests as $req) : ?>
                                            <tr>
                                                <td>
                                                    <strong><?= htmlspecialchars($req['name']) ?></strong>
                                                    <br><small class="text-body-secondary"><code><?= htmlspecialchars($req['idir']) ?></code></small>
                                                </td>
                                                <td><?= htmlspecialchars($req['email']) ?></td>
                                                <td>
                                                    <?php if ($req['division']) : ?>
                                                        <?= htmlspecialchars($req['division']) ?>
                                                        <?php if ($req['branch']) : ?>
                                                            <br><small class="text-body-secondary"><?= htmlspecialchars($req['branch']) ?></small>
                                                        <?php endif; ?>
                                                    <?php else : ?>
                                                        <span class="text-body-secondary">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= date('M j, Y', strtotime($req['created_at'])) ?></td>
                                                <td>
                                                    <div class="d-flex gap-1">
                                                        <form method="post" class="d-inline">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="approve_request">
                                                            <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                                            <button type="submit" class="btn btn-sm btn-success">
                                                                <i class="bi bi-check-lg"></i> Approve
                                                            </button>
                                                        </form>
                                                        <form method="post" class="d-inline">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="deny_request">
                                                            <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                                            <button type="submit" class="btn btn-sm btn-outline-danger">
                                                                <i class="bi bi-x-lg"></i> Deny
                                                            </button>
                                                        </form>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php
                // Build sortable column header helper
                function sortLink(string $col, string $label, string $currentSort, string $currentDir): string
                {
                    $params = $_GET;
                    $params['sort'] = $col;
                    $params['dir'] = ($currentSort === $col && $currentDir === 'asc') ? 'desc' : 'asc';
                    $url = 'people.php?' . http_build_query($params);
                    $icon = '';
                    if ($currentSort === $col) {
                        $icon = $currentDir === 'asc'
                            ? ' <i class="bi bi-chevron-up small" aria-hidden="true"></i>'
                            : ' <i class="bi bi-chevron-down small" aria-hidden="true"></i>';
                    }
                    return '<a href="' . htmlspecialchars($url) . '" class="text-decoration-none text-reset">' . $label . $icon . '</a>';
                }

                // Separate directors from staff — both retain the SQL sort order
                $directors = array_values(array_filter($people, fn($p) => !empty($p['Director'])));
                $staff = array_values(array_filter($people, fn($p) => empty($p['Director'])));
                ?>

                <?php if (!empty($directors)) : ?>
                    <div class="card border-primary-subtle mb-4">
                        <div class="card-header bg-primary-subtle">
                            <h2 class="h6 mb-0 text-primary-emphasis">Leadership <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill border border-primary-subtle"><?= count($directors) ?></span></h2>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead>
                                        <tr>
                                            <th scope="col"><?= sortLink('name', 'Name', $sortOrder, $sortDir) ?></th>
                                            <th scope="col"><?= sortLink('title', 'Title', $sortOrder, $sortDir) ?></th>
                                            <th scope="col"><?= sortLink('role', 'Team', $sortOrder, $sortDir) ?></th>
                                            <th scope="col"><?= sortLink('director', 'Director', $sortOrder, $sortDir) ?></th>
                                            <th scope="col"><?= sortLink('access', 'Access', $sortOrder, $sortDir) ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($directors as $person) : ?>
                                            <tr>
                                                <td>
                                                    <a href="person.php?id=<?= urlencode($person['IDIR']) ?>" class="text-decoration-none">
                                                        <strong><?= htmlspecialchars(displayName($person)) ?></strong>
                                                    </a>
                                                </td>
                                                <td><?= htmlspecialchars($person['Title'] ?: '—') ?></td>
                                                <td><?= renderTeamCell($person) ?></td>
                                                <td><span class="badge bg-success-subtle text-success-emphasis"><?= htmlspecialchars($person['Director']) ?></span></td>
                                                <td>
                                                    <?php $rl = (int)($person['role_level'] ?? 0); ?>
                                                    <?php if ($rl >= 2) : ?>
                                                        <span class="badge bg-danger-subtle text-danger-emphasis">Super</span>
                                                    <?php elseif ($rl >= 1) : ?>
                                                        <span class="badge bg-warning-subtle text-warning-emphasis">Admin</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (count($people) > 0) : ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead class="table-dark-subtle">
                                        <tr>
                                            <th scope="col"><?= sortLink('name', 'Name', $sortOrder, $sortDir) ?></th>
                                            <th scope="col"><?= sortLink('title', 'Title', $sortOrder, $sortDir) ?></th>
                                            <th scope="col"><?= sortLink('role', 'Team', $sortOrder, $sortDir) ?></th>
                                            <th scope="col"><?= sortLink('status', 'Account', $sortOrder, $sortDir) ?></th>
                                            <th scope="col">Last signed in</th>
                                            <th scope="col"><?= sortLink('access', 'Access', $sortOrder, $sortDir) ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($staff as $person) : ?>
                                            <tr>
                                                <td>
                                                    <a href="person.php?id=<?= urlencode($person['IDIR']) ?>" class="text-decoration-none">
                                                        <strong><?= htmlspecialchars(displayName($person)) ?></strong>
                                                    </a>
                                                </td>
                                                <td>
                                                    <?php if ($person['Title']) : ?>
                                                        <?= htmlspecialchars($person['Title']) ?>
                                                    <?php else : ?>
                                                        <span class="text-body-secondary">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= renderTeamCell($person) ?></td>
                                                <td>
                                                    <span class="badge bg-<?= $person['Status'] === 'Active' ? 'success' : 'secondary' ?>">
                                                        <?= htmlspecialchars($person['Status']) ?>
                                                    </span>
                                                    <?php if (!empty($person['contractor_org'])) : ?>
                                                        <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($person['contractor_org']) ?></span>
                                                    <?php endif; ?>
                                                    <?php if (!empty($person['audit_flag'])) : ?>
                                                        <span class="badge bg-warning text-dark"><?= htmlspecialchars($person['audit_flag']) ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if (empty($person['last_accessed_at'])) : ?>
                                                        <span class="badge bg-secondary-subtle text-secondary-emphasis" title="Has not used LSApp yet">never</span>
                                                    <?php elseif (strtotime($person['last_accessed_at']) < strtotime('-6 months')) : ?>
                                                        <span class="badge bg-warning-subtle text-warning-emphasis"
                                                              title="Last sign-in: <?= htmlspecialchars(date('M j, Y', strtotime($person['last_accessed_at']))) ?>">
                                                            6+ months ago
                                                        </span>
                                                    <?php else : ?>
                                                        <span class="text-body-secondary small"><?= htmlspecialchars(date('M j, Y', strtotime($person['last_accessed_at']))) ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php $rl = (int)($person['role_level'] ?? 0); ?>
                                                    <?php if ($rl >= 2) : ?>
                                                        <span class="badge bg-danger-subtle text-danger-emphasis">Super</span>
                                                    <?php elseif ($rl >= 1) : ?>
                                                        <span class="badge bg-warning-subtle text-warning-emphasis">Admin</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php else : ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center py-5">
                            <p class="h5 text-body-secondary mb-3">No people found</p>
                            <p class="text-body-secondary mb-0">Try adjusting your search criteria or filters.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </main>
        </div>
    </div>
<script>
    // Sidebar toggle: width-collapse on desktop, height-collapse on mobile (handled via CSS).
    // Default state: expanded on desktop, collapsed on mobile.
    (function () {
        if (window.matchMedia('(max-width: 767.98px)').matches) {
            document.querySelectorAll('.app-sidebar').forEach(function (el) {
                el.classList.add('app-sidebar-collapsed');
            });
        }
        document.querySelectorAll('.app-sidebar-toggle').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var target = document.querySelector(btn.getAttribute('data-sidebar-target'));
                if (!target) return;
                var collapsed = target.classList.toggle('app-sidebar-collapsed');
                btn.setAttribute('aria-expanded', String(!collapsed));
            });
        });
    })();
</script>
<?php if (isAdmin()) : ?>
<script>
(function () {
    var form = document.getElementById('batchAuditForm');
    if (!form) return;

    var btn = document.getElementById('batchAuditBtn');
    var alertZone = document.getElementById('batchAuditAlert');

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Auditing\u2026';

        if (alertZone) alertZone.innerHTML = '';

        fetch(form.getAttribute('action') || window.location.href, {
            method: 'POST',
            headers: { 'Accept': 'application/json' },
            body: new FormData(form),
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-repeat"></i> Audit Batch';
            if (alertZone) {
                var cls = data.type === 'warning' ? 'alert-warning' : data.type === 'info' ? 'alert-info' : 'alert-success';
                alertZone.innerHTML = '<div class="alert ' + cls + ' alert-dismissible" role="alert">'
                    + data.message
                    + '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
            }
            var ts = document.getElementById('lastAuditTime');
            if (ts) {
                ts.textContent = 'Last audit: just now';
            }
        })
        .catch(function () {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-repeat"></i> Audit Batch';
            if (alertZone) {
                alertZone.innerHTML = '<div class="alert alert-danger alert-dismissible" role="alert">'
                    + 'Audit request failed. Please try again.'
                    + '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
            }
        });
    });
})();
</script>
<?php endif; ?>
<?php include 'includes/footer.php'; ?>
