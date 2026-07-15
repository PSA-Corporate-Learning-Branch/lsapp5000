<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/partner_service.php';

requireAuth();

$base = APP_BASE_PATH;
$isAdmin = isSuperUser();
$message = '';
$messageType = '';

// Renders the partner-contact Role <select> options with $current preselected.
// Values outside PARTNER_CONTACT_ROLES fall back to "— None —" (dropped on save).
$roleOptionsHtml = static function (?string $current): string {
    $html = '<option value="">— None —</option>';
    foreach (PARTNER_CONTACT_ROLES as $role) {
        $selected = ((string)$current === $role) ? ' selected' : '';
        $html .= '<option value="' . htmlspecialchars($role) . '"' . $selected . '>' . htmlspecialchars($role) . '</option>';
    }
    return $html;
};

// Handle POST actions (admin only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdmin) {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'approve' && $id) {
        $db->prepare("UPDATE partners SET status = 'active' WHERE id = ?")->execute([$id]);

        // Trigger approval email notifications
        require_once __DIR__ . '/../includes/email_service.php';
        $pStmt = $db->prepare("SELECT name FROM partners WHERE id = ?");
        $pStmt->execute([$id]);
        $approvedPartner = $pStmt->fetch();
        $contactStmt = $db->prepare("SELECT email FROM partner_contacts WHERE partner_id = ? AND retired_at IS NULL AND email IS NOT NULL AND email != ''");
        $contactStmt->execute([$id]);
        $contactEmails = array_column($contactStmt->fetchAll(), 'email');
        $authUser = getCurrentUser();
        $userName = $authUser['name'] ?? $authUser['idir'] ?? 'Admin';
        $dashboardUrl = absoluteUrl(LEARNINGHUB_BASE_PATH . '/partners/');
        $emailResults = triggerEmailEvent('partner.approved', [
            'partner_name' => $approvedPartner['name'] ?? '',
            'dashboard_url' => $dashboardUrl,
            'approved_by' => $userName,
        ], $contactEmails);

        $message = 'Partner request approved. ' . summarizeEmailTriggerResults($emailResults);
        $messageType = 'success';
    } elseif ($action === 'reject' && $id) {
        $db->prepare("UPDATE partners SET status = 'rejected' WHERE id = ?")->execute([$id]);
        $message = 'Partner request rejected.';
        $messageType = 'success';
    } elseif ($action === 'create') {
        $name = sanitizeText($_POST['name'] ?? '');
        $slug = trim($_POST['slug'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '');
        $link = trim($_POST['link'] ?? '');
        $employeeContact = sanitizeText($_POST['employee_facing_contact'] ?? '');
        $status = $_POST['status'] ?? 'active';

        if (empty($name)) {
            $message = 'Partner name is required.';
            $messageType = 'danger';
        } else {
            if (empty($slug)) {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
                $slug = trim($slug, '-');
            }
            $stmt = $db->prepare("INSERT INTO partners (name, slug, description, link, employee_facing_contact, status) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$name, $slug, $description, $link, $employeeContact, $status]);
            $newId = $db->lastInsertId();

            // Insert initial contact if provided
            $contactName = sanitizeText($_POST['contact_name'] ?? '');
            if ($contactName) {
                $contactIdir = trim($_POST['contact_idir'] ?? '');
                $contactStmt = $db->prepare("INSERT INTO partner_contacts (partner_id, name, email, title, idir, person_id, added_at) VALUES (?, ?, ?, ?, ?, (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), datetime('now', 'localtime'))");
                $contactStmt->execute([
                    $newId,
                    $contactName,
                    trim($_POST['contact_email'] ?? ''),
                    sanitizeText($_POST['contact_title'] ?? ''),
                    $contactIdir,
                    $contactIdir,
                ]);
            }

            header("Location: {$base}/partners/?edit=$newId&created=1");
            exit;
        }
    } elseif ($action === 'update' && $id) {
        $name = sanitizeText($_POST['name'] ?? '');
        $slug = trim($_POST['slug'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '');
        $link = trim($_POST['link'] ?? '');
        $employeeContact = sanitizeText($_POST['employee_facing_contact'] ?? '');
        $status = $_POST['status'] ?? 'active';

        if (empty($name)) {
            $message = 'Partner name is required.';
            $messageType = 'danger';
        } else {
            if (empty($slug)) {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
                $slug = trim($slug, '-');
            }
            $stmt = $db->prepare("UPDATE partners SET name = ?, slug = ?, description = ?, link = ?, employee_facing_contact = ?, status = ? WHERE id = ?");
            $stmt->execute([$name, $slug, $description, $link, $employeeContact, $status, $id]);
            $message = 'Partner updated.';
            $messageType = 'success';
        }
    } elseif ($action === 'delete' && $id) {
        $checkStmt = $db->prepare("SELECT COUNT(*) FROM courses WHERE learninghub_partner_id = ?");
        $checkStmt->execute([$id]);
        $linkedCourses = $checkStmt->fetchColumn();

        if ($linkedCourses > 0) {
            $message = "Cannot delete: this partner is linked to $linkedCourses course(s). Unlink the courses first.";
            $messageType = 'danger';
        } else {
            $db->prepare("DELETE FROM partner_contacts WHERE partner_id = ?")->execute([$id]);
            $db->prepare("DELETE FROM partners WHERE id = ?")->execute([$id]);
            $message = 'Partner deleted.';
            $messageType = 'success';
        }
    } elseif ($action === 'add_contact') {
        $partnerId = (int)($_POST['partner_id'] ?? 0);
        $result = addPartnerContact($db, $partnerId, [
            'name' => $_POST['contact_name'] ?? '',
            'email' => $_POST['contact_email'] ?? '',
            'title' => $_POST['contact_title'] ?? '',
            'role' => $_POST['contact_role'] ?? '',
            'idir' => $_POST['contact_idir'] ?? '',
        ]);
        if ($result['type'] === 'success') {
            header("Location: {$base}/partners/?edit=$partnerId&contact_added=1");
            exit;
        }
        $message = $result['message'];
        $messageType = $result['type'];
    } elseif ($action === 'update_contact') {
        $partnerId = (int)($_POST['partner_id'] ?? 0);
        $contactId = (int)($_POST['contact_id'] ?? 0);
        $result = updatePartnerContact($db, $partnerId, $contactId, [
            'name' => $_POST['contact_name'] ?? '',
            'email' => $_POST['contact_email'] ?? '',
            'title' => $_POST['contact_title'] ?? '',
            'role' => $_POST['contact_role'] ?? '',
            'idir' => $_POST['contact_idir'] ?? '',
        ]);
        if ($result['type'] === 'success') {
            header("Location: {$base}/partners/?edit=$partnerId&contact_updated=1");
            exit;
        }
        $message = $result['message'];
        $messageType = $result['type'];
    } elseif ($action === 'retire_contact') {
        $partnerId = (int)($_POST['partner_id'] ?? 0);
        $contactId = (int)($_POST['contact_id'] ?? 0);
        retirePartnerContact($db, $partnerId, $contactId);
        header("Location: {$base}/partners/?edit=$partnerId&contact_retired=1");
        exit;
    } elseif ($action === 'restore_contact') {
        $partnerId = (int)($_POST['partner_id'] ?? 0);
        $contactId = (int)($_POST['contact_id'] ?? 0);
        restorePartnerContact($db, $partnerId, $contactId);
        header("Location: {$base}/partners/?edit=$partnerId&contact_restored=1");
        exit;
    } elseif ($action === 'delete_contact') {
        $partnerId = (int)($_POST['partner_id'] ?? 0);
        $contactId = (int)($_POST['contact_id'] ?? 0);
        deletePartnerContact($db, $partnerId, $contactId);
        header("Location: {$base}/partners/?edit=$partnerId&contact_deleted=1");
        exit;
    } elseif ($action === 'approve_course') {
        $courseId = $_POST['course_id'] ?? '';
        if ($courseId) {
            $db->prepare("UPDATE courses SET status = 'Active', modified_at = datetime('now', 'localtime') WHERE course_id = ? AND status IN ('Request', 'Requested')")->execute([$courseId]);

            // Send approval emails
            require_once __DIR__ . '/../includes/email_service.php';
            $courseStmt = $db->prepare("SELECT c.course_name, c.learninghub_partner_id, p.name as partner_name FROM courses c LEFT JOIN partners p ON c.learninghub_partner_id = p.id WHERE c.course_id = ?");
            $courseStmt->execute([$courseId]);
            $courseData = $courseStmt->fetch(PDO::FETCH_ASSOC);

            if ($courseData && $courseData['learninghub_partner_id']) {
                $contactStmt = $db->prepare("SELECT email FROM partner_contacts WHERE partner_id = ? AND retired_at IS NULL AND email IS NOT NULL AND email != ''");
                $contactStmt->execute([$courseData['learninghub_partner_id']]);
                $contactEmails = array_column($contactStmt->fetchAll(), 'email');

                $authUser = getCurrentUser();
                $userName = $authUser['name'] ?? $authUser['idir'] ?? 'Admin';
                $dashboardUrl = absoluteUrl(LEARNINGHUB_BASE_PATH . '/partners/dashboard.php?partnerid=' . $courseData['learninghub_partner_id']);

                $emailResults = triggerEmailEvent('partner.course_approved', [
                    'course_name' => $courseData['course_name'] ?? '',
                    'partner_name' => $courseData['partner_name'] ?? '',
                    'approved_by' => $userName,
                    'dashboard_url' => $dashboardUrl,
                ], $contactEmails);

                $message = 'Course approved. ' . summarizeEmailTriggerResults($emailResults);
            } else {
                $message = 'Course approved.';
            }
            $messageType = 'success';
        }
    } elseif ($action === 'reject_course') {
        $courseId = $_POST['course_id'] ?? '';
        if ($courseId) {
            $db->prepare("UPDATE courses SET status = 'Draft', modified_at = datetime('now', 'localtime') WHERE course_id = ? AND status IN ('Request', 'Requested')")->execute([$courseId]);
            $message = 'Course returned to draft.';
            $messageType = 'success';
        }
    } elseif ($action === 'approve_contact_request') {
        $reqIndex = (int)($_POST['req_index'] ?? -1);
        $requestsFile = STORAGE_DIR . 'partner_contact_requests.json';
        $allRequests = [];
        if (file_exists($requestsFile)) {
            $allRequests = json_decode(file_get_contents($requestsFile), true) ?? [];
        }
        if (isset($allRequests[$reqIndex])) {
            $req = $allRequests[$reqIndex];
            $reqPartnerId = (int)($req['partner_id'] ?? 0);
            $reqName = $req['name'] ?? '';
            $reqEmail = $req['email'] ?? '';
            $reqIdir = $req['idir'] ?? '';
            $reqTitle = $req['title'] ?? '';

            // Insert into partner_contacts
            $stmt = $db->prepare("INSERT INTO partner_contacts (partner_id, name, email, title, idir, person_id, added_at) VALUES (?, ?, ?, ?, ?, (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), datetime('now', 'localtime'))");
            $stmt->execute([$reqPartnerId, $reqName, $reqEmail, $reqTitle, $reqIdir, $reqIdir]);

            // Remove from JSON
            array_splice($allRequests, $reqIndex, 1);
            file_put_contents($requestsFile, json_encode($allRequests, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            // Send approval emails
            require_once __DIR__ . '/../includes/email_service.php';
            $pStmt = $db->prepare("SELECT name FROM partners WHERE id = ?");
            $pStmt->execute([$reqPartnerId]);
            $partnerRow = $pStmt->fetch();
            $authUser = getCurrentUser();
            $userName = $authUser['name'] ?? $authUser['idir'] ?? 'Admin';
            $dashboardUrl = absoluteUrl(LEARNINGHUB_BASE_PATH . '/partners/dashboard.php?partnerid=' . $reqPartnerId);

            $emailResults = triggerEmailEvent('partner.contact_approved', [
                'partner_name' => $partnerRow['name'] ?? '',
                'requester_name' => $reqName,
                'requester_email' => $reqEmail,
                'approved_by' => $userName,
                'dashboard_url' => $dashboardUrl,
            ], [$reqEmail]);

            $message = "Contact $reqName approved for " . htmlspecialchars($partnerRow['name'] ?? '') . '. ' . summarizeEmailTriggerResults($emailResults);
            $messageType = 'success';
        }
    } elseif ($action === 'dismiss_contact_request') {
        $reqIndex = (int)($_POST['req_index'] ?? -1);
        $requestsFile = STORAGE_DIR . 'partner_contact_requests.json';
        $allRequests = [];
        if (file_exists($requestsFile)) {
            $allRequests = json_decode(file_get_contents($requestsFile), true) ?? [];
        }
        if (isset($allRequests[$reqIndex])) {
            array_splice($allRequests, $reqIndex, 1);
            file_put_contents($requestsFile, json_encode($allRequests, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $message = 'Contact request dismissed.';
            $messageType = 'success';
        }
    }
}

// Flash messages from redirects
if (isset($_GET['created'])) {
    $message = 'Partner created.';
    $messageType = 'success';
} elseif (isset($_GET['contact_added'])) {
    $message = 'Contact added.';
    $messageType = 'success';
} elseif (isset($_GET['contact_updated'])) {
    $message = 'Contact updated.';
    $messageType = 'success';
} elseif (isset($_GET['contact_retired'])) {
    $message = 'Contact retired.';
    $messageType = 'success';
} elseif (isset($_GET['contact_restored'])) {
    $message = 'Contact restored.';
    $messageType = 'success';
} elseif (isset($_GET['contact_deleted'])) {
    $message = 'Contact removed.';
    $messageType = 'success';
}

// Active tab (the courses/requests tabs are admin-only)
$activeTab = $_GET['tab'] ?? 'partners';
if (!$isAdmin || !in_array($activeTab, ['partners', 'courses', 'requests'])) {
    $activeTab = 'partners';
}

// Filter parameters
$search = $_GET['search'] ?? '';
$sortOrder = $_GET['sort'] ?? 'name';
$statusFilter = $_GET['status'] ?? 'active';

if (!$isAdmin) {
    $statusFilter = 'active';
}

// Build partner list query
$conditions = ["p.status = :status"];
$params = [':status' => $statusFilter];

if ($search) {
    $conditions[] = "(p.name LIKE :search OR p.description LIKE :search OR p.employee_facing_contact LIKE :search OR p.id IN (SELECT partner_id FROM partner_contacts WHERE name LIKE :search_contacts))";
    $params[':search'] = '%' . $search . '%';
    $params[':search_contacts'] = '%' . $search . '%';
}

$whereClause = 'WHERE ' . implode(' AND ', $conditions);
$orderBy = match ($sortOrder) {
    'recent' => 'p.id DESC',
    'courses' => 'course_count DESC, p.name ASC',
    default => 'p.name ASC'
};

$query = "
    SELECT p.*,
           COUNT(c.course_id) as course_count,
           COUNT(CASE WHEN c.status = 'Active' THEN 1 END) as active_count,
           (SELECT COUNT(*) FROM partner_contacts pc WHERE pc.partner_id = p.id AND pc.retired_at IS NULL) as contact_count
    FROM partners p
    LEFT JOIN courses c ON c.learninghub_partner_id = p.id
    $whereClause
    GROUP BY p.id
    ORDER BY $orderBy
";
$stmt = $db->prepare($query);
$stmt->execute($params);
$partners = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Admin: load pending requests
$pendingRequests = [];
$rejectedPartners = [];
if ($isAdmin) {
    $pendingStmt = $db->query("
        SELECT p.*,
               (SELECT COUNT(*) FROM partner_contacts pc WHERE pc.partner_id = p.id AND pc.retired_at IS NULL) as contact_count
        FROM partners p
        WHERE p.status = 'requested'
        ORDER BY p.id DESC
    ");
    $pendingRequests = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);

    $rejectedStmt = $db->query("
        SELECT p.*,
               (SELECT COUNT(*) FROM partner_contacts pc WHERE pc.partner_id = p.id AND pc.retired_at IS NULL) as contact_count
        FROM partners p
        WHERE p.status = 'rejected'
        ORDER BY p.id DESC
    ");
    $rejectedPartners = $rejectedStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Load pending contact access requests from JSON
$contactRequests = [];
if ($isAdmin) {
    $requestsFile = STORAGE_DIR . 'partner_contact_requests.json';
    if (file_exists($requestsFile)) {
        $contactRequests = json_decode(file_get_contents($requestsFile), true) ?? [];
    }
}

// Load pending course submissions from partners
$pendingCourses = [];
if ($isAdmin) {
    // Note: c.RequestedBy was dropped in #103 (replaced by requested_by_person_id FK)
    // and was unused in the template; dropping it from the SELECT.
    $courseStmt = $db->query("
        SELECT c.course_id, c.course_name, c.status, c.platform, dm.name AS method, c.requested,
               p.name as partner_name, p.id as partner_id
        FROM courses c
        JOIN partners p ON c.learninghub_partner_id = p.id
        LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
        WHERE c.status IN ('Request', 'Requested')
          AND c.platform != 'PSA Learning System'
          AND p.name != 'PSA Corporate Learning Branch'
        ORDER BY c.requested DESC
    ");
    $pendingCourses = $courseStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Tab badges always show the full pending workload; search only narrows
// what the active tab displays.
$totalRequestBadge = count($pendingRequests) + count($contactRequests);

// array_filter preserves keys deliberately: the contact-request approve/dismiss
// actions post the row's index into the JSON file, so the displayed subset must
// keep the original indexes.
$visiblePendingCourses = $pendingCourses;
$visiblePendingRequests = $pendingRequests;
$visibleRejectedPartners = $rejectedPartners;
$visibleContactRequests = $contactRequests;
if ($search !== '') {
    $rowMatchesSearch = static function (array $row, array $fields) use ($search): bool {
        foreach ($fields as $field) {
            if (mb_stripos((string)($row[$field] ?? ''), $search) !== false) {
                return true;
            }
        }
        return false;
    };
    $visiblePendingCourses = array_filter($pendingCourses, static fn (array $c): bool => $rowMatchesSearch($c, ['course_name', 'partner_name']));
    $visiblePendingRequests = array_filter($pendingRequests, static fn (array $r): bool => $rowMatchesSearch($r, ['name', 'description']));
    $visibleRejectedPartners = array_filter($rejectedPartners, static fn (array $r): bool => $rowMatchesSearch($r, ['name', 'description']));
    $visibleContactRequests = array_filter($contactRequests, static fn (array $r): bool => $rowMatchesSearch($r, ['name', 'email', 'partner_name', 'idir', 'title']));
}

// Tab-aware sidebar/header copy
$searchPlaceholder = match ($activeTab) {
    'courses' => 'Course or partner name...',
    'requests' => 'Name, email, partner...',
    default => 'Name, description, contact...',
};
[$chipCount, $chipNoun] = match ($activeTab) {
    'courses' => [count($pendingCourses), 'pending submission'],
    'requests' => [$totalRequestBadge, 'pending request'],
    default => [count($partners), 'partner'],
};

// Admin: edit mode
$editPartner = null;
$editContacts = [];         // active contacts (editable)
$editRetiredContacts = [];  // retired contacts (restorable)
if ($isAdmin && isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $stmt = $db->prepare("SELECT * FROM partners WHERE id = ?");
    $stmt->execute([$editId]);
    $editPartner = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($editPartner) {
        $contactStmt = $db->prepare("SELECT * FROM partner_contacts WHERE partner_id = ? ORDER BY (retired_at IS NOT NULL), name");
        $contactStmt->execute([$editId]);
        $allEditContacts = $contactStmt->fetchAll(PDO::FETCH_ASSOC);
        $editContacts = array_values(array_filter($allEditContacts, static fn (array $c): bool => $c['retired_at'] === null));
        $editRetiredContacts = array_values(array_filter($allEditContacts, static fn (array $c): bool => $c['retired_at'] !== null));
    }
}

// Admin: view mode (review a request)
$viewRequest = null;
$viewContacts = [];
if ($isAdmin && isset($_GET['view'])) {
    $viewId = (int)$_GET['view'];
    $stmt = $db->prepare("SELECT * FROM partners WHERE id = ?");
    $stmt->execute([$viewId]);
    $viewRequest = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($viewRequest) {
        $contactStmt = $db->prepare("SELECT * FROM partner_contacts WHERE partner_id = ? AND retired_at IS NULL ORDER BY name");
        $contactStmt->execute([$viewId]);
        $viewContacts = $contactStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$createMode = $isAdmin && isset($_GET['create']);

// Focused single-partner views (edit / create / review a request) don't use the
// list filters, so the sidebar and list chrome are hidden for them.
$isDetailMode = $editPartner || $createMode || $viewRequest;

$page_title = 'Learning Partners';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <?php if (!$isDetailMode) : ?>
        <!-- Sidebar Filters (list views only) -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Filters</h2>

            <form method="get" action="">
                <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">
                <div class="mb-4">
                    <label for="search" class="form-label">Search</label>
                    <input type="text" class="form-control" id="search" name="search"
                           value="<?= htmlspecialchars($search) ?>"
                           placeholder="<?= htmlspecialchars($searchPlaceholder) ?>">
                </div>

                <?php if ($activeTab === 'partners') : ?>
                <div class="mb-4">
                    <label for="status" class="form-label">Status</label>
                    <select class="form-select" id="status" name="status">
                        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        <?php if ($isAdmin) : ?>
                            <option value="requested" <?= $statusFilter === 'requested' ? 'selected' : '' ?>>Requested</option>
                            <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                        <?php endif; ?>
                    </select>
                </div>

                <div class="mb-4">
                    <label for="sort" class="form-label">Sort By</label>
                    <select class="form-select" id="sort" name="sort">
                        <option value="name" <?= $sortOrder === 'name' ? 'selected' : '' ?>>Name</option>
                        <option value="recent" <?= $sortOrder === 'recent' ? 'selected' : '' ?>>Recently Added</option>
                        <option value="courses" <?= $sortOrder === 'courses' ? 'selected' : '' ?>>Course Count</option>
                    </select>
                </div>
                <?php endif; ?>

                <div class="d-grid gap-2">
                    <button type="submit" class="btn btn-primary">Apply Filters</button>
                    <a href="<?= $base ?>/partners/?tab=<?= htmlspecialchars($activeTab) ?>" class="btn btn-secondary">Clear All</a>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- Main Content -->
        <div class="col p-4">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h1 class="mb-2">Learning Partners<?= docInfoIcon('docs/guides/partners.md', 'About Learning Partners') ?></h1>
                        <p class="text-body-secondary mb-0">External organizations providing learning opportunities</p>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <span class="text-body-emphasis"><strong><?= $chipCount ?></strong> <?= $chipNoun ?><?= $chipCount !== 1 ? 's' : '' ?></span>
                        <?php if ($isAdmin && !$isDetailMode) : ?>
                            <a href="<?= $base ?>/partners/?create" class="btn btn-primary">Add Partner</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <?php if ($isDetailMode) : ?>
            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb small mb-0">
                    <li class="breadcrumb-item"><a href="<?= $base ?>/partners/">Partners</a></li>
                    <?php if ($viewRequest) : ?>
                        <li class="breadcrumb-item active"><?= htmlspecialchars($viewRequest['name']) ?></li>
                    <?php elseif ($createMode) : ?>
                        <li class="breadcrumb-item active">New Partner</li>
                    <?php elseif ($editPartner) : ?>
                        <li class="breadcrumb-item"><a href="<?= $base ?>/partner_view.php?id=<?= $editPartner['id'] ?>"><?= htmlspecialchars($editPartner['name']) ?></a></li>
                        <li class="breadcrumb-item active">Edit</li>
                    <?php endif; ?>
                </ol>
            </nav>
            <?php endif; ?>

            <?php if ($isAdmin && !$isDetailMode) : ?>
                <?php
                $activePartnersTab = $activeTab;
                include __DIR__ . '/includes/tabs.php';
                ?>
            <?php endif; ?>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <!-- ============================================================ -->
            <!-- VIEW: Review a request (read-only detail)                     -->
            <!-- ============================================================ -->
            <?php if ($viewRequest) : ?>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h5 mb-0"><?= htmlspecialchars($viewRequest['name']) ?></h2>
                    <?php
                    $statusBadge = match ($viewRequest['status']) {
                        'requested' => 'bg-warning-subtle text-warning-emphasis',
                        'rejected' => 'bg-danger-subtle text-danger-emphasis',
                        'inactive' => 'bg-secondary-subtle text-body-emphasis',
                        default => 'bg-success-subtle text-success-emphasis',
                    }; ?>
                    <span class="badge <?= $statusBadge ?>"><?= htmlspecialchars(ucfirst($viewRequest['status'])) ?></span>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-8">
                            <dl class="row mb-0">
                                <dt class="col-sm-3">Partner Name</dt>
                                <dd class="col-sm-9"><?= htmlspecialchars($viewRequest['name']) ?></dd>

                                <dt class="col-sm-3">Slug</dt>
                                <dd class="col-sm-9"><code><?= htmlspecialchars($viewRequest['slug'] ?? '') ?></code></dd>

                                <dt class="col-sm-3">Description</dt>
                                <dd class="col-sm-9"><?= nl2br(htmlspecialchars($viewRequest['description'] ?? '')) ?: '<span class="text-body-secondary">None provided</span>' ?></dd>

                                <dt class="col-sm-3">Website</dt>
                                <dd class="col-sm-9">
                                    <?php if ($viewRequest['link']) : ?>
                                        <a href="<?= htmlspecialchars($viewRequest['link']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($viewRequest['link']) ?></a>
                                    <?php else : ?>
                                        <span class="text-body-secondary">None provided</span>
                                    <?php endif; ?>
                                </dd>

                                <dt class="col-sm-3">Employee Contact</dt>
                                <dd class="col-sm-9"><?= htmlspecialchars($viewRequest['employee_facing_contact'] ?? '') ?: '<span class="text-body-secondary">None provided</span>' ?></dd>
                            </dl>
                        </div>
                        <div class="col-md-4">
                            <h3 class="h6 mb-3">Contacts</h3>
                            <?php if (!empty($viewContacts)) : ?>
                            <ul class="list-group">
                                <?php foreach ($viewContacts as $contact) : ?>
                                <li class="list-group-item">
                                    <div class="fw-semibold"><?= htmlspecialchars($contact['name']) ?></div>
                                    <?php if ($contact['email']) : ?>
                                        <small><a href="mailto:<?= htmlspecialchars($contact['email']) ?>"><?= htmlspecialchars($contact['email']) ?></a></small><br>
                                    <?php endif; ?>
                                    <?php if ($contact['idir']) : ?>
                                        <small class="text-body-secondary">IDIR: <?= htmlspecialchars($contact['idir']) ?></small><br>
                                    <?php endif; ?>
                                    <?php if ($contact['title']) : ?>
                                        <small class="text-body-secondary"><?= htmlspecialchars($contact['title']) ?></small>
                                    <?php endif; ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php else : ?>
                                <p class="text-body-secondary">No contacts listed.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="card-footer d-flex gap-2">
                    <?php if ($viewRequest['status'] === 'requested') : ?>
                        <form method="post" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="approve">
                            <input type="hidden" name="id" value="<?= $viewRequest['id'] ?>">
                            <button type="submit" class="btn btn-success">Approve</button>
                        </form>
                        <form method="post" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="reject">
                            <input type="hidden" name="id" value="<?= $viewRequest['id'] ?>">
                            <button type="submit" class="btn btn-outline-danger">Reject</button>
                        </form>
                    <?php elseif ($viewRequest['status'] === 'rejected') : ?>
                        <form method="post" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="approve">
                            <input type="hidden" name="id" value="<?= $viewRequest['id'] ?>">
                            <button type="submit" class="btn btn-outline-success">Approve Instead</button>
                        </form>
                        <form method="post" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= $viewRequest['id'] ?>">
                            <button type="submit" class="btn btn-outline-danger">Delete</button>
                        </form>
                    <?php endif; ?>
                    <a href="<?= $base ?>/partners/?edit=<?= $viewRequest['id'] ?>" class="btn btn-outline-primary">Edit</a>
                    <a href="<?= $base ?>/partners/" class="btn btn-secondary ms-auto">Back</a>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- CREATE: New partner form                                      -->
            <!-- ============================================================ -->
            <?php elseif ($createMode) : ?>
            <div class="alert alert-warning" role="alert">
                <h3 class="h6 alert-heading"><i class="bi bi-exclamation-triangle-fill me-1"></i> Consider using the partner request form instead</h3>
                <p class="mb-2">It is strongly recommended that the partner themselves fill out the <a href="https://gww.bcpublicservice.gov.bc.ca/learninghub/partners/new-partner-form.php" class="alert-link" target="_blank" rel="noopener">New Learning Partner request form</a>. This captures their information directly and triggers the appropriate notification emails.</p>
                <p class="mb-0 small">Only use the form below if you need to create a partner record manually on their behalf.</p>
            </div>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h5 mb-0">Add New Partner</h2>
                    <a href="<?= $base ?>/partners/" class="btn btn-sm btn-secondary">Cancel</a>
                </div>
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="create">

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="name" class="form-label">Partner Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="name" name="name" required>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="slug" class="form-label">Slug <small class="text-body-secondary">(auto if blank)</small></label>
                                <input type="text" class="form-control" id="slug" name="slug">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="create_status" class="form-label">Status</label>
                                <select class="form-select" id="create_status" name="status">
                                    <option value="active" selected>Active</option>
                                    <option value="inactive">Inactive</option>
                                </select>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="link" class="form-label">Partner Website</label>
                                <input type="url" class="form-control" id="link" name="link" placeholder="https://...">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="employee_facing_contact" class="form-label">Employee-Facing Contact</label>
                                <input type="text" class="form-control" id="employee_facing_contact" name="employee_facing_contact">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="description" class="form-label">Description</label>
                            <textarea class="form-control" id="description" name="description" rows="4"></textarea>
                        </div>

                        <hr>
                        <h3 class="h6 mb-3">Primary Contact <small class="text-body-secondary fw-normal">(optional)</small></h3>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="contact_name" class="form-label">Contact Name</label>
                                <input type="text" class="form-control" id="contact_name" name="contact_name">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="contact_email" class="form-label">Contact Email</label>
                                <input type="email" class="form-control" id="contact_email" name="contact_email">
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label for="contact_idir" class="form-label">IDIR</label>
                                <input type="text" class="form-control" id="contact_idir" name="contact_idir">
                            </div>
                            <div class="col-md-8 mb-3">
                                <label for="contact_title" class="form-label">Title</label>
                                <input type="text" class="form-control" id="contact_title" name="contact_title">
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary">Create Partner</button>
                    </form>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- EDIT: Partner form + contact management                       -->
            <!-- ============================================================ -->
            <?php elseif ($editPartner) : ?>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h5 mb-0">Edit: <?= htmlspecialchars($editPartner['name']) ?></h2>
                    <div class="d-flex gap-2">
                        <a href="<?= $base ?>/partner_view.php?id=<?= $editPartner['id'] ?>" class="btn btn-sm btn-outline-primary">View</a>
                        <a href="<?= $base ?>/partners/" class="btn btn-sm btn-secondary">Back</a>
                    </div>
                </div>
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" value="<?= $editPartner['id'] ?>">

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="edit_name" class="form-label">Partner Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="edit_name" name="name"
                                       value="<?= htmlspecialchars($editPartner['name']) ?>" required>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="edit_slug" class="form-label">Slug</label>
                                <input type="text" class="form-control" id="edit_slug" name="slug"
                                       value="<?= htmlspecialchars($editPartner['slug'] ?? '') ?>">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="edit_status" class="form-label">Status</label>
                                <select class="form-select" id="edit_status" name="status">
                                    <option value="active" <?= ($editPartner['status'] ?? '') === 'active' ? 'selected' : '' ?>>Active</option>
                                    <option value="inactive" <?= ($editPartner['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                                    <option value="requested" <?= ($editPartner['status'] ?? '') === 'requested' ? 'selected' : '' ?>>Requested</option>
                                    <option value="rejected" <?= ($editPartner['status'] ?? '') === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                                </select>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="edit_link" class="form-label">Partner Website</label>
                                <input type="url" class="form-control" id="edit_link" name="link"
                                       value="<?= htmlspecialchars($editPartner['link'] ?? '') ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="edit_contact" class="form-label">Employee-Facing Contact</label>
                                <input type="text" class="form-control" id="edit_contact" name="employee_facing_contact"
                                       value="<?= htmlspecialchars($editPartner['employee_facing_contact'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="edit_description" class="form-label">Description</label>
                            <textarea class="form-control" id="edit_description" name="description" rows="4"><?= htmlspecialchars($editPartner['description'] ?? '') ?></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Save Changes</button>
                            <form method="post" class="d-inline">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $editPartner['id'] ?>">
                                <button type="submit" class="btn btn-outline-danger">Delete Partner</button>
                            </form>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Contacts -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Contacts for <?= htmlspecialchars($editPartner['name']) ?></h2>
                </div>
                <div class="card-body">
                    <p class="text-body-secondary small mb-3">
                        Edit a contact's details and <strong>Save</strong>. <strong>Retire</strong> hides a contact
                        from course pages, search, and partner emails but keeps them for the record (reversible).
                        <strong>Remove</strong> deletes permanently.
                    </p>

                    <?php if (!empty($editContacts)) : ?>
                        <?php foreach ($editContacts as $contact) :
                            $cid = (int)$contact['id']; ?>
                        <form method="post" class="border rounded p-3 mb-3 bg-body">
                            <?= csrfField() ?>
                            <input type="hidden" name="contact_id" value="<?= $cid ?>">
                            <input type="hidden" name="partner_id" value="<?= (int)$editPartner['id'] ?>">
                            <div class="row g-2">
                                <div class="col-md-3">
                                    <label for="name_<?= $cid ?>" class="form-label small mb-1">Name <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control form-control-sm" id="name_<?= $cid ?>" name="contact_name" value="<?= htmlspecialchars($contact['name'] ?? '') ?>" required>
                                </div>
                                <div class="col-md-3">
                                    <label for="email_<?= $cid ?>" class="form-label small mb-1">Email</label>
                                    <input type="email" class="form-control form-control-sm" id="email_<?= $cid ?>" name="contact_email" value="<?= htmlspecialchars($contact['email'] ?? '') ?>">
                                </div>
                                <div class="col-md-2">
                                    <label for="idir_<?= $cid ?>" class="form-label small mb-1">IDIR</label>
                                    <input type="text" class="form-control form-control-sm" id="idir_<?= $cid ?>" name="contact_idir" value="<?= htmlspecialchars($contact['idir'] ?? '') ?>">
                                </div>
                                <div class="col-md-2">
                                    <label for="title_<?= $cid ?>" class="form-label small mb-1">Title</label>
                                    <input type="text" class="form-control form-control-sm" id="title_<?= $cid ?>" name="contact_title" value="<?= htmlspecialchars($contact['title'] ?? '') ?>">
                                </div>
                                <div class="col-md-2">
                                    <label for="role_<?= $cid ?>" class="form-label small mb-1">Role</label>
                                    <select class="form-select form-select-sm" id="role_<?= $cid ?>" name="contact_role">
                                        <?= $roleOptionsHtml($contact['role'] ?? '') ?>
                                    </select>
                                </div>
                            </div>
                            <div class="d-flex gap-2 mt-2">
                                <button type="submit" name="action" value="update_contact" class="btn btn-sm btn-primary">Save</button>
                                <button type="submit" name="action" value="retire_contact" class="btn btn-sm btn-outline-secondary">Retire</button>
                                <button type="submit" name="action" value="delete_contact" class="btn btn-sm btn-outline-danger ms-auto" onclick="return confirm('Permanently remove this contact? This cannot be undone — use Retire to hide them reversibly.')">Remove</button>
                            </div>
                        </form>
                        <?php endforeach; ?>
                    <?php else : ?>
                        <p class="text-body-secondary mb-4">No active contacts for this partner.</p>
                    <?php endif; ?>

                    <?php if (!empty($editRetiredContacts)) : ?>
                    <details class="mb-4">
                        <summary class="text-body-secondary">Retired contacts (<?= count($editRetiredContacts) ?>)</summary>
                        <div class="table-responsive mt-2">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Name</th>
                                        <th scope="col">Email</th>
                                        <th scope="col">IDIR</th>
                                        <th scope="col">Title</th>
                                        <th scope="col">Role</th>
                                        <th scope="col">Retired</th>
                                        <th scope="col"><span class="visually-hidden">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($editRetiredContacts as $contact) : ?>
                                    <tr class="text-body-secondary">
                                        <td><?= htmlspecialchars($contact['name']) ?></td>
                                        <td>
                                            <?php if ($contact['email']) : ?>
                                                <a href="mailto:<?= htmlspecialchars($contact['email']) ?>"><?= htmlspecialchars($contact['email']) ?></a>
                                            <?php else : ?>
                                                <span class="text-body-secondary">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($contact['idir'] ?? '') ?></td>
                                        <td><?= htmlspecialchars($contact['title'] ?? '') ?></td>
                                        <td><?= htmlspecialchars($contact['role'] ?? '') ?></td>
                                        <td><?= htmlspecialchars($contact['retired_at'] ?? '') ?></td>
                                        <td class="text-nowrap">
                                            <form method="post" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="contact_id" value="<?= (int)$contact['id'] ?>">
                                                <input type="hidden" name="partner_id" value="<?= (int)$editPartner['id'] ?>">
                                                <button type="submit" name="action" value="restore_contact" class="btn btn-sm btn-outline-success">Restore</button>
                                                <button type="submit" name="action" value="delete_contact" class="btn btn-sm btn-outline-danger" onclick="return confirm('Permanently remove this contact? This cannot be undone.')">Remove</button>
                                            </form>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </details>
                    <?php endif; ?>

                    <h3 class="h6 mb-3">Add Contact</h3>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_contact">
                        <input type="hidden" name="partner_id" value="<?= (int)$editPartner['id'] ?>">

                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label for="contact_name" class="form-label">Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="contact_name" name="contact_name" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label for="contact_email" class="form-label">Email</label>
                                <input type="email" class="form-control" id="contact_email" name="contact_email">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label for="contact_idir" class="form-label">IDIR</label>
                                <input type="text" class="form-control" id="contact_idir" name="contact_idir">
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label for="contact_title" class="form-label">Title</label>
                                <input type="text" class="form-control" id="contact_title" name="contact_title">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label for="contact_role" class="form-label">Role</label>
                                <select class="form-select" id="contact_role" name="contact_role">
                                    <?= $roleOptionsHtml('') ?>
                                </select>
                            </div>
                            <div class="col-md-4 mb-3 d-flex align-items-end">
                                <button type="submit" class="btn btn-outline-primary w-100">Add Contact</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- LIST: Default view (tabbed)                                   -->
            <!-- ============================================================ -->
            <?php else : ?>
                <?php if ($activeTab === 'partners') : ?>
                <!-- ======== TAB: Partners ======== -->
                    <?php if (!empty($partners)) : ?>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Name</th>
                                    <th scope="col" class="text-center">Courses</th>
                                    <th scope="col" class="text-center">Active</th>
                                    <th scope="col"><span class="visually-hidden">LearningHUB profile</span></th>
                                    <?php if ($isAdmin) : ?>
                                        <th scope="col"><span class="visually-hidden">Partner dashboard</span></th>
                                        <th scope="col"><span class="visually-hidden">Edit</span></th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($partners as $partner) : ?>
                                <tr>
                                    <td>
                                        <a href="<?= $base ?>/partner_view.php?id=<?= $partner['id'] ?>">
                                            <strong><?= htmlspecialchars($partner['name']) ?></strong>
                                        </a>
                                    </td>
                                    <td>
                                        <?php if ($partner['employee_facing_contact']) : ?>
                                            <?php if (filter_var($partner['employee_facing_contact'], FILTER_VALIDATE_EMAIL)) : ?>
                                                <a href="mailto:<?= htmlspecialchars($partner['employee_facing_contact']) ?>">
                                                    <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                                                </a>
                                            <?php else : ?>
                                                <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <span class="text-body-secondary">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php
                                        $adminContacts = $partnerAdminContacts[$partner['id']] ?? [];
                                        if (!empty($adminContacts)) : ?>
                                            <?php foreach ($adminContacts as $ac) : ?>
                                                <div>
                                                    <?php if (!empty($ac['email']) && $ac['email'] !== 'unknown@gov.bc.ca') : ?>
                                                        <a href="mailto:<?= htmlspecialchars($ac['email']) ?>"><?= htmlspecialchars($ac['name']) ?></a>
                                                    <?php else : ?>
                                                        <?= htmlspecialchars($ac['name']) ?>
                                                    <?php endif; ?>
                                                    <?php if (!empty($ac['role'])) : ?>
                                                        <small class="text-body-secondary">(<?= htmlspecialchars($ac['role']) ?>)</small>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else : ?>
                                            <span class="text-body-secondary">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($partner['course_count'] > 0) : ?>
                                            <span class="badge bg-primary"><?= $partner['course_count'] ?></span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary-subtle text-body-emphasis">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($partner['active_count'] > 0) : ?>
                                            <span class="badge bg-success"><?= $partner['active_count'] ?></span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary-subtle text-body-emphasis">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($partner['status'] === 'active' && !empty($partner['slug'])) : ?>
                                            <a href="https://corporatelearning.gww.gov.bc.ca/learninghub/learning_partner/<?= urlencode($partner['slug']) ?>/" target="_blank" rel="noopener">View on Hub <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a>
                                        <?php endif; ?>
                                    </td>
                                    <?php if ($isAdmin) : ?>
                                        <td>
                                            <a href="<?= LEARNINGHUB_BASE_PATH ?>/partners/dashboard.php?partnerid=<?= $partner['id'] ?>">Partner Dashboard</a>
                                        </td>
                                        <td>
                                            <a class="btn btn-primary btn-sm" href="<?= $base ?>/partners/?edit=<?= $partner['id'] ?>">Edit</a>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
                    <?php else : ?>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body text-center py-5">
                    <p class="h5 text-body-secondary mb-3">No partners found</p>
                    <p class="text-body-secondary mb-0">Try adjusting your filters<?php if ($isAdmin) :
                        ?> or <a href="<?= $base ?>/partners/?create">add a new partner</a><?php
                                                                                  endif; ?>.</p>
                </div>
            </div>
                    <?php endif; ?>

                <?php elseif ($activeTab === 'courses') : ?>
                <!-- ======== TAB: Course Submissions ======== -->
                    <?php if (!empty($pendingCourses)) : ?>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Partner Course Submissions <span class="badge bg-warning-subtle text-warning-emphasis"><?= count($visiblePendingCourses) ?></span><?= docInfoIcon('docs/guides/partners.md', 'About Learning Partners') ?></h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Course Name</th>
                                    <th scope="col">Partner</th>
                                    <th scope="col">Platform</th>
                                    <th scope="col">Delivery</th>
                                    <th scope="col">Submitted</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($visiblePendingCourses)) : ?>
                                <tr>
                                    <td colspan="6" class="text-center text-body-secondary py-4">No submissions match &ldquo;<?= htmlspecialchars($search) ?>&rdquo;.</td>
                                </tr>
                                <?php endif; ?>
                                <?php foreach ($visiblePendingCourses as $course) : ?>
                                <tr>
                                    <td>
                                        <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>">
                                            <strong><?= htmlspecialchars($course['course_name']) ?></strong>
                                        </a>
                                    </td>
                                    <td>
                                        <a href="<?= $base ?>/partner_view.php?id=<?= $course['partner_id'] ?>">
                                            <?= htmlspecialchars($course['partner_name']) ?>
                                        </a>
                                    </td>
                                    <td><?= htmlspecialchars($course['platform'] ?? '') ?: '<span class="text-body-secondary">—</span>' ?></td>
                                    <td><?= htmlspecialchars($course['method'] ?? '') ?: '<span class="text-body-secondary">—</span>' ?></td>
                                    <td>
                                        <?php if ($course['requested']) : ?>
                                            <span class="text-body-secondary"><?= htmlspecialchars(date('M j, Y', strtotime($course['requested']))) ?></span>
                                        <?php else : ?>
                                            <span class="text-body-secondary">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex gap-2 align-items-center">
                                            <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>">Review</a>
                                            <form method="post" action="<?= $base ?>/partners/?tab=courses" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="approve_course">
                                                <input type="hidden" name="course_id" value="<?= htmlspecialchars($course['course_id']) ?>">
                                                <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                            </form>
                                            <form method="post" action="<?= $base ?>/partners/?tab=courses" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="reject_course">
                                                <input type="hidden" name="course_id" value="<?= htmlspecialchars($course['course_id']) ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Return to Draft</button>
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
                    <?php else : ?>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body text-center py-5">
                    <p class="h5 text-body-secondary mb-3">No pending course submissions</p>
                    <p class="text-body-secondary mb-0">Partner course submissions requiring review will appear here.</p>
                </div>
            </div>
                    <?php endif; ?>

                <?php elseif ($activeTab === 'requests') : ?>
                <!-- ======== TAB: Partner Requests ======== -->
                    <?php if (!empty($pendingRequests)) : ?>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Pending Partner Requests <span class="badge bg-warning-subtle text-warning-emphasis"><?= count($visiblePendingRequests) ?></span><?= docInfoIcon('docs/guides/partners.md', 'About Learning Partners') ?></h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Partner Name</th>
                                    <th scope="col">Description</th>
                                    <th scope="col" class="text-center">Contacts</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($visiblePendingRequests)) : ?>
                                <tr>
                                    <td colspan="4" class="text-center text-body-secondary py-4">No requests match &ldquo;<?= htmlspecialchars($search) ?>&rdquo;.</td>
                                </tr>
                                <?php endif; ?>
                                <?php foreach ($visiblePendingRequests as $request) : ?>
                                <tr>
                                    <td>
                                        <a href="<?= $base ?>/partners/?view=<?= $request['id'] ?>">
                                            <strong><?= htmlspecialchars($request['name']) ?></strong>
                                        </a>
                                    </td>
                                    <td><span class="text-body-secondary"><?= htmlspecialchars(mb_strimwidth($request['description'] ?? '', 0, 100, '...')) ?></span></td>
                                    <td class="text-center">
                                        <span class="badge bg-secondary-subtle text-body-emphasis"><?= $request['contact_count'] ?></span>
                                    </td>
                                    <td>
                                        <div class="d-flex gap-2 align-items-center">
                                            <a href="<?= $base ?>/partners/?view=<?= $request['id'] ?>">Review</a>
                                            <form method="post" action="<?= $base ?>/partners/?tab=requests" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="approve">
                                                <input type="hidden" name="id" value="<?= $request['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                            </form>
                                            <form method="post" action="<?= $base ?>/partners/?tab=requests" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="reject">
                                                <input type="hidden" name="id" value="<?= $request['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Reject</button>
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
                    <?php else : ?>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-body text-center py-5">
                    <p class="h5 text-body-secondary mb-3">No pending partner requests</p>
                    <p class="text-body-secondary mb-0">New partnership requests will appear here for review.</p>
                </div>
            </div>
                    <?php endif; ?>

                    <?php if (!empty($rejectedPartners)) : ?>
            <details class="mt-4">
                <summary class="h5 fw-semibold mb-3">Rejected Requests <span class="badge bg-danger-subtle text-danger-emphasis"><?= count($visibleRejectedPartners) ?></span></summary>
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Partner Name</th>
                                        <th scope="col">Description</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($visibleRejectedPartners)) : ?>
                                    <tr>
                                        <td colspan="3" class="text-center text-body-secondary py-4">No rejected requests match &ldquo;<?= htmlspecialchars($search) ?>&rdquo;.</td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php foreach ($visibleRejectedPartners as $request) : ?>
                                    <tr>
                                        <td>
                                            <a href="<?= $base ?>/partners/?view=<?= $request['id'] ?>" class="text-decoration-none">
                                                <?= htmlspecialchars($request['name']) ?>
                                            </a>
                                        </td>
                                        <td><span class="text-body-secondary"><?= htmlspecialchars(mb_strimwidth($request['description'] ?? '', 0, 100, '...')) ?></span></td>
                                        <td>
                                            <div class="d-flex gap-2 align-items-center">
                                                <a href="<?= $base ?>/partners/?view=<?= $request['id'] ?>">Review</a>
                                                <form method="post" action="<?= $base ?>/partners/?tab=requests" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="approve">
                                                    <input type="hidden" name="id" value="<?= $request['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-success">Approve</button>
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
            </details>
                    <?php endif; ?>

                    <?php if (!empty($contactRequests)) : ?>
            <div class="card bg-body-tertiary-subtle mb-4 mt-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Contact Access Requests <span class="badge bg-warning-subtle text-warning-emphasis"><?= count($visibleContactRequests) ?></span></h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Name</th>
                                    <th scope="col">Partner</th>
                                    <th scope="col">Email</th>
                                    <th scope="col">Title</th>
                                    <th scope="col">Requested</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($visibleContactRequests)) : ?>
                                <tr>
                                    <td colspan="6" class="text-center text-body-secondary py-4">No contact requests match &ldquo;<?= htmlspecialchars($search) ?>&rdquo;.</td>
                                </tr>
                                <?php endif; ?>
                                <?php foreach ($visibleContactRequests as $ci => $cr) : ?>
                                <tr>
                                    <td>
                                        <strong><?= htmlspecialchars($cr['name'] ?? '') ?></strong>
                                        <br><small class="text-body-secondary"><code><?= htmlspecialchars($cr['idir'] ?? '') ?></code></small>
                                    </td>
                                    <td><a href="<?= $base ?>/partners/?edit=<?= (int)($cr['partner_id'] ?? 0) ?>"><?= htmlspecialchars($cr['partner_name'] ?? '') ?></a></td>
                                    <td><?= htmlspecialchars($cr['email'] ?? '') ?></td>
                                    <td><?= htmlspecialchars($cr['title'] ?? '') ?></td>
                                    <td><small><?= !empty($cr['timestamp']) ? date('M j, Y', strtotime($cr['timestamp'])) : '' ?></small></td>
                                    <td>
                                        <div class="d-flex gap-1">
                                            <form method="post" action="<?= $base ?>/partners/?tab=requests" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="approve_contact_request">
                                                <input type="hidden" name="req_index" value="<?= $ci ?>">
                                                <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                            </form>
                                            <form method="post" action="<?= $base ?>/partners/?tab=requests" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="dismiss_contact_request">
                                                <input type="hidden" name="req_index" value="<?= $ci ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Dismiss</button>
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

                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
