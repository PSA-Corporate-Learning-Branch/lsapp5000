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
    $teamId = $person['role'] ?? '';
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
            SELECT idir, name, first_name, last_name, email, title, phone, status, role, level1_program, level2_division, level3_branch, jobcode_desc, guid, audit_flag, account_type
            FROM people
            WHERE status IN ('Active', 'On Hold') AND contractor_org IS NULL AND (last_audited_at IS NULL OR last_audited_at < :cutoff)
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
            SET name = COALESCE(NULLIF(:name, ''), name),
                first_name = COALESCE(NULLIF(:first_name, ''), first_name),
                last_name = COALESCE(NULLIF(:last_name, ''), last_name),
                email = COALESCE(NULLIF(:email, ''), email),
                title = COALESCE(NULLIF(:title, ''), title),
                status = :status,
                level1_program = COALESCE(NULLIF(:l1_program, ''), level1_program),
                level2_division = COALESCE(NULLIF(:l2_division, ''), level2_division),
                level3_branch = COALESCE(NULLIF(:branch, ''), level3_branch),
                jobcode_desc = COALESCE(NULLIF(:jobcode, ''), jobcode_desc),
                guid = COALESCE(NULLIF(:guid, ''), guid),
                role = COALESCE(:role, role),
                last_audited_at = datetime('now', 'localtime'), audit_flag = :flag
            WHERE idir = :idir
        ");
        $updateAuditOnlyStmt = $db->prepare("
            UPDATE people SET last_audited_at = datetime('now', 'localtime'), audit_flag = :flag WHERE idir = :idir
        ");

        foreach ($batch as $idx => $p) {
            $record = queryDemographicAPI($p['idir']);

            if ($record === null) {
                $flag = $p['audit_flag'] ?? 'not_found';
                $updateAuditOnlyStmt->execute([':idir' => $p['idir'], ':flag' => $flag]);
                $flaggedNames[] = ($p['name'] ?? $p['idir']) . ' (' . $p['idir'] . ')';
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
                // Partner administrators are audited for identity but never filed
                // into a Corporate Learning team — they are not CLB staff (#453).
                $resolvedRole = ($apiBranch && ($p['account_type'] ?? 'staff') !== 'partner')
                    ? resolveTeamFromBranch($apiBranch, $p['role'] ?? null)
                    : null;
                $emplStatus = resolveEmplStatus($record['EMPL_STATUS'] ?? 'A');

                $hasChanges = ($apiName && $apiName !== ($p['name'] ?? ''))
                    || ($apiFirstName && $apiFirstName !== ($p['first_name'] ?? ''))
                    || ($apiLastName && $apiLastName !== ($p['last_name'] ?? ''))
                    || ($apiEmail && $apiEmail !== ($p['email'] ?? ''))
                    || ($apiTitle && $apiTitle !== ($p['title'] ?? ''))
                    || ($emplStatus['status'] !== ($p['status'] ?? 'Active'))
                    || ($apiL1Program && $apiL1Program !== ($p['level1_program'] ?? ''))
                    || ($apiL2Division && $apiL2Division !== ($p['level2_division'] ?? ''))
                    || ($apiBranch && $apiBranch !== ($p['level3_branch'] ?? ''))
                    || ($apiJobcode && $apiJobcode !== ($p['jobcode_desc'] ?? ''))
                    || ($apiGuid && $apiGuid !== ($p['guid'] ?? ''))
                    || ($resolvedRole && $resolvedRole !== ($p['role'] ?? ''))
                    || ($emplStatus['flag'] !== null);

                if ($hasChanges) {
                    $updateFieldsStmt->execute([
                        ':idir' => $p['idir'],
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
                    $updatedNames[] = $p['name'] ?? $p['idir'];
                    $auditUpdated++;
                } else {
                    $updateAuditOnlyStmt->execute([':idir' => $p['idir'], ':flag' => null]);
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
        $reqStmt = $db->prepare("SELECT * FROM access_requests WHERE id = :id AND kind = 'staff' AND status = 'Pending'");
        $reqStmt->execute([':id' => $requestId]);
        $request = $reqStmt->fetch(PDO::FETCH_ASSOC);

        if ($request) {
            if ($action === 'approve_request') {
                $db->beginTransaction();
                try {
                    // Create the person
                    $insStmt = $db->prepare("
                        INSERT INTO people (idir, name, email, title, status, super, role)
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
    $pendingRequests = $db->query("SELECT * FROM access_requests WHERE kind = 'staff' AND status = 'Pending' ORDER BY created_at ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Table may not exist yet
}

// Denied requests — surfaced to supers only. access_requests.idir is UNIQUE and
// onboarding refuses a new request while any row exists, so a denied request
// silently locks that person out of ever re-requesting. Deleting it un-blocks
// them (see the super-only delete beside each below).
$deniedRequests = [];
if (isSuperUser()) {
    try {
        $deniedRequests = $db->query("SELECT * FROM access_requests WHERE kind = 'staff' AND status = 'Denied' ORDER BY reviewed_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        // Table may not exist yet
    }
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
    $conditions[] = "(p.name LIKE :search OR p.preferred_name LIKE :search OR p.email LIKE :search OR p.idir LIKE :search OR p.title LIKE :search OR p.role LIKE :search OR t.name LIKE :search)";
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
    $conditions[] = "p.status IN (" . implode(',', $statusPlaceholders) . ")";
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
    'title' => "CASE WHEN p.title IS NOT NULL AND p.title != '' THEN p.title ELSE 'ZZZ' END $sqlDir, p.name ASC",
    'role' => "CASE WHEN t.name IS NOT NULL THEN t.name WHEN p.role IS NOT NULL AND p.role != '' THEN p.role ELSE 'ZZZ' END $sqlDir, p.name ASC",
    'status' => "p.status $sqlDir, p.name ASC",
    'director' => "CASE WHEN p.director IS NOT NULL AND p.director != '' THEN p.director ELSE 'ZZZ' END $sqlDir, p.name ASC",
    'access' => "p.role_level $sqlDir, p.name ASC",
    default => "p.name $sqlDir",
};

require_once __DIR__ . '/includes/partner_service.php';
// Partner administrators hold people rows (#453) and are otherwise
// indistinguishable from staff in this list (#458). One query, not one per row.
$partnerAffiliations = partnerAffiliationsByPerson($db);

$query = "SELECT p.*, t.name AS team_name, t.is_branch AS team_is_branch
          FROM people p
          LEFT JOIN teams t ON t.id = p.role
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
                            $statusOptions = $db->query("SELECT DISTINCT status FROM people WHERE status IS NOT NULL ORDER BY status")->fetchAll(PDO::FETCH_COLUMN);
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

            <div class="col p-3 p-md-4">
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
                                    <a href="person_add.php" class="btn btn-sm btn-primary">
                                        <i class="bi bi-person-plus" aria-hidden="true"></i> Add Person
                                    </a>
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
                                <i class="bi bi-person-plus"></i> Pending Access Requests<?= docInfoIcon('docs/guides/admin/onboarding.md', 'About access requests') ?>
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
                                                        <?php if (isSuperUser()) : ?>
                                                            <a href="<?= APP_BASE_PATH ?>/delete.php?type=access_request&amp;id=<?= (int)$req['id'] ?>"
                                                               class="btn btn-sm btn-outline-secondary" title="Delete this request (super only)">
                                                                <i class="bi bi-trash"></i>
                                                            </a>
                                                        <?php endif; ?>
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

                <?php if (isSuperUser() && !empty($deniedRequests)) : ?>
                    <div class="card border-danger-subtle mb-4">
                        <div class="card-header bg-danger-subtle d-flex justify-content-between align-items-center">
                            <h2 class="h5 mb-0">Denied requests</h2>
                            <span class="badge bg-danger"><?= count($deniedRequests) ?></span>
                        </div>
                        <div class="card-body p-0">
                            <p class="small text-body-secondary px-3 pt-2 mb-2">
                                A denied request keeps that IDIR from requesting access again. Delete it to let them re-request.
                            </p>
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">Name</th>
                                            <th scope="col">Email</th>
                                            <th scope="col">Denied</th>
                                            <th scope="col">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($deniedRequests as $dreq) : ?>
                                            <tr>
                                                <td>
                                                    <strong><?= htmlspecialchars($dreq['name'] ?? '') ?></strong>
                                                    <br><small class="text-body-secondary"><code><?= htmlspecialchars($dreq['idir']) ?></code></small>
                                                </td>
                                                <td><?= htmlspecialchars($dreq['email'] ?? '') ?></td>
                                                <td><?= $dreq['reviewed_at'] ? htmlspecialchars(date('M j, Y', strtotime((string)$dreq['reviewed_at']))) : '—' ?></td>
                                                <td>
                                                    <a href="<?= APP_BASE_PATH ?>/delete.php?type=access_request&amp;id=<?= (int)$dreq['id'] ?>"
                                                       class="btn btn-sm btn-outline-danger" title="Delete this denied request (super only)">
                                                        <i class="bi bi-trash me-1"></i>Delete
                                                    </a>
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
                $directors = array_values(array_filter($people, fn($p) => !empty($p['director'])));
                $staff = array_values(array_filter($people, fn($p) => empty($p['director'])));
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
                                                    <a href="person.php?id=<?= urlencode($person['idir']) ?>" class="text-decoration-none">
                                                        <strong><?= htmlspecialchars(displayName($person)) ?></strong>
                                                    </a>
                                                </td>
                                                <td><?= htmlspecialchars($person['title'] ?: '—') ?></td>
                                                <td><?= renderTeamCell($person) ?></td>
                                                <td><span class="badge bg-success-subtle text-success-emphasis"><?= htmlspecialchars($person['director']) ?></span></td>
                                                <td>
                                                    <?php $rl = (int)($person['role_level'] ?? 0); ?>
                                                    <?php if (($person['account_type'] ?? 'staff') === 'partner') : ?>
                                                        <span class="badge bg-info-subtle text-info-emphasis"
                                                              title="Corporate Learning Partner Administrator — manages their own courses in the LearningHUB, with no access to this app.">CLPA</span>
                                                    <?php elseif ($rl >= 2) : ?>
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
                                                    <a href="person.php?id=<?= urlencode($person['idir']) ?>" class="text-decoration-none">
                                                        <strong><?= htmlspecialchars(displayName($person)) ?></strong>
                                                    </a>
                                                </td>
                                                <td>
                                                    <?php if ($person['title']) : ?>
                                                        <?= htmlspecialchars($person['title']) ?>
                                                    <?php else : ?>
                                                        <span class="text-body-secondary">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= renderTeamCell($person) ?></td>
                                                <td>
                                                    <span class="badge bg-<?= $person['status'] === 'Active' ? 'success' : 'secondary' ?>">
                                                        <?= htmlspecialchars($person['status']) ?>
                                                    </span>
                                                    <?php if (!empty($person['contractor_org'])) : ?>
                                                        <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($person['contractor_org']) ?></span>
                                                    <?php endif; ?>
                                                    <?php foreach ($partnerAffiliations[(int)$person['id']] ?? [] as $aff) : ?>
                                                        <a class="badge bg-info-subtle text-info-emphasis text-decoration-none"
                                                           href="<?= APP_BASE_PATH ?>/partner_view.php?id=<?= (int)$aff['partner_id'] ?>"
                                                           title="Learning partner<?= $aff['role_label'] !== '' ? ' — ' . htmlspecialchars($aff['role_label']) : '' ?>"><?= htmlspecialchars($aff['partner_name']) ?></a>
                                                    <?php endforeach; ?>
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
                                                    <?php if (($person['account_type'] ?? 'staff') === 'partner') : ?>
                                                        <span class="badge bg-info-subtle text-info-emphasis"
                                                              title="Corporate Learning Partner Administrator — manages their own courses in the LearningHUB, with no access to this app.">CLPA</span>
                                                    <?php elseif ($rl >= 2) : ?>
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
            </div>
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
