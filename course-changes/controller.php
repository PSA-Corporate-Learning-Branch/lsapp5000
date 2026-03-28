<?php

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_service.php';

requireAuth();

function generateChangeId()
{
    return 'CHG' . date('Ymd') . '_' . strtoupper(substr(uniqid(), -6));
}

function addTimelineEntry($changeid, $field, $previousValue, $newValue, $changedBy)
{
    global $db;
    $stmt = $db->prepare("
        INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by, changed_at)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$changeid, $field, $previousValue, $newValue, $changedBy, time()]);
}

function logFieldChanges($changeid, $newData, $existingData, $changedBy)
{
    $trackedFields = ['assign_to', 'crm_ticket_reference', 'category', 'description', 'scope', 'approval_status', 'progress', 'urgent'];

    foreach ($trackedFields as $field) {
        $oldValue = $existingData[$field] ?? null;
        $newValue = $newData[$field] ?? null;

        // Convert boolean to string for comparison
        if ($field === 'urgent') {
            $oldValue = $oldValue ? 'true' : 'false';
            $newValue = $newValue ? 'true' : 'false';
        }

        if ($oldValue !== $newValue) {
            addTimelineEntry($changeid, $field, $oldValue, $newValue, $changedBy);
        }
    }
}

function processLinks($changeid, $postData, $existingLinks, $changedBy)
{
    global $db;

    // Clear existing links
    $stmt = $db->prepare("DELETE FROM courses_changes_links WHERE changeid = ?");
    $stmt->execute([$changeid]);

    // Add new links
    if (!empty($postData['hyperlinks'])) {
        foreach ($postData['hyperlinks'] as $index => $link) {
            $link = filter_var(trim($link), FILTER_SANITIZE_URL);
            $description = $postData['descriptions'][$index] ?? '';
            $description = filter_var(trim($description), FILTER_SANITIZE_SPECIAL_CHARS);

            if (!empty($link)) {
                $stmt = $db->prepare("
                    INSERT INTO courses_changes_links (changeid, url, description, created_at)
                    VALUES (?, ?, ?, ?)
                ");
                $stmt->execute([$changeid, $link, $description, time()]);

                // Log the addition
                addTimelineEntry($changeid, 'link_added', null, json_encode(['url' => $link, 'description' => $description]), $changedBy);
            }
        }
    }
}

function processFiles($changeid, $files, $changedBy)
{
    global $db;
    $uploadedFiles = [];
    $maxSizeBytes = 10 * 1024 * 1024; // 10MB per file
    $allowedExtensions = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'png', 'jpg', 'jpeg', 'gif'];
    $allowedMimeTypes = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'text/csv',
        'text/plain',
        'image/png',
        'image/jpeg',
        'image/gif',
    ];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);

    if (!empty($files['uploaded_files']['name'][0])) {
        $uploadDir = UPLOADS_DIR . 'course-changes' . DIRECTORY_SEPARATOR;
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        foreach ($files['uploaded_files']['name'] as $index => $originalName) {
            if ($files['uploaded_files']['error'][$index] === UPLOAD_ERR_OK) {
                $tempFile = $files['uploaded_files']['tmp_name'][$index];
                $fileSize = (int)($files['uploaded_files']['size'][$index] ?? 0);
                if ($fileSize <= 0 || $fileSize > $maxSizeBytes) {
                    throw new Exception("Invalid file size for upload: $originalName");
                }

                $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
                if (!in_array($extension, $allowedExtensions, true)) {
                    throw new Exception("File type not allowed: $originalName");
                }

                $mimeType = finfo_file($finfo, $tempFile) ?: '';
                if (!in_array($mimeType, $allowedMimeTypes, true)) {
                    throw new Exception("File content type not allowed: $originalName");
                }

                $safeOriginalName = preg_replace('/[^a-zA-Z0-9._ -]/', '', $originalName);
                $safeFilename = $changeid . '_' . bin2hex(random_bytes(8)) . '.' . $extension;
                $targetPath = $uploadDir . $safeFilename;

                if (move_uploaded_file($tempFile, $targetPath)) {
                    $stmt = $db->prepare("
                        INSERT INTO courses_changes_files (changeid, filename, original_filename, uploaded_at, uploaded_by)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$changeid, $safeFilename, $safeOriginalName, time(), $changedBy]);

                    // Log the file upload
                    addTimelineEntry($changeid, 'file_uploaded', null, $safeOriginalName, $changedBy);
                    $uploadedFiles[] = $safeFilename;
                }
            }
        }
    }

    if ($finfo) {
        finfo_close($finfo);
    }

    return $uploadedFiles;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verify CSRF token
    requireCSRFToken();

    $action = $_POST['action'] ?? '';

    // Get the authenticated user
    $authenticatedUser = getAuthenticatedUser();
    $userData = getUserData($authenticatedUser);
    $changedBy = $userData ? $userData['Name'] : ($authenticatedUser ?: 'System');

    switch ($action) {
        case 'create':
            $courseid = $_POST['courseid'] ?? '';
            $category = $_POST['category'] ?? '';
            $description = sanitizeText($_POST['description'] ?? '');
            $scope = $_POST['scope'] ?? '';
            $urgent = isset($_POST['urgent']) ? 1 : 0;
            $assignTo = $_POST['assign_to'] ?? '';
            $crmTicket = sanitizeText($_POST['crm_ticket_reference'] ?? '');
            $approvalStatus = $_POST['approval_status'] ?? '';

            // Validation
            if (empty($courseid) || empty($category) || empty($description) || empty($scope)) {
                $_SESSION['error'] = 'All required fields must be filled out.';
                // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                header('Location: create.php?courseid=' . urlencode($courseid));
                exit;
            }

            // Generate unique change ID
            $changeId = generateChangeId();
            $currentTime = time();

            try {
                $db->beginTransaction();

                // Insert main change request
                $stmt = $db->prepare("
                    INSERT INTO courses_changes (
                        changeid, courseid, assign_to, crm_ticket_reference, category,
                        description, scope, approval_status, urgent, progress,
                        date_created, date_modified, created_by
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                $stmt->execute([
                    $changeId, $courseid, $assignTo, $crmTicket, $category,
                    $description, $scope, $approvalStatus, $urgent, 'Not Started',
                    $currentTime, $currentTime, $changedBy
                ]);

                // Add creation timeline entry
                addTimelineEntry($changeId, 'creation', null, "Change request created", $changedBy);

                // Process links
                processLinks($changeId, $_POST, [], $changedBy);

                // Process file uploads
                processFiles($changeId, $_FILES, $changedBy);

                // Add initial comment if provided
                if (!empty($_POST['initial_comment'])) {
                    $commentId = uniqid();
                    addTimelineEntry($changeId, 'comment', null, sanitizeText($_POST['initial_comment']), $changedBy);
                }

                $db->commit();

                // Send email notifications
                $courseNameStmt = $db->prepare("SELECT CourseName FROM courses WHERE CourseID = ?");
                $courseNameStmt->execute([$courseid]);
                $courseNameForEmail = $courseNameStmt->fetchColumn() ?: $courseid;

                $creatorEmail = $userData['Email'] ?? '';
                $assigneeEmail = '';
                if ($assignTo) {
                    $assigneeStmt = $db->prepare("SELECT Email, Name FROM people WHERE IDIR = ?");
                    $assigneeStmt->execute([$assignTo]);
                    $assigneeData = $assigneeStmt->fetch();
                    $assigneeEmail = $assigneeData['Email'] ?? '';
                }

                $emailContext = [
                    'changeid' => $changeId,
                    'course_name' => $courseNameForEmail,
                    'category' => $category,
                    'description_preview' => mb_substr(strip_tags($description), 0, 200),
                    'scope' => $scope,
                    'creator_name' => $changedBy,
                    'assignee_name' => $assignTo ?: 'Unassigned',
                    'view_url' => APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeId),
                    'submitter_email' => $creatorEmail,
                ];

                $dynamicRecipients = $assigneeEmail ? [$assigneeEmail] : [];
                triggerEmailEvent('course.change.created', $emailContext, $dynamicRecipients);

                $_SESSION['success'] = 'Change request created successfully!';
                header('Location: view.php?id=' . urlencode($changeId));
                exit;
            } catch (Exception $e) {
                $db->rollBack();
                $_SESSION['error'] = 'Error creating change request: ' . $e->getMessage();
                // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                header('Location: create.php?courseid=' . urlencode($courseid));
                exit;
            }
            // Note: break not needed after exit

        case 'update':
            $changeId = $_POST['changeid'] ?? '';

            if (empty($changeId)) {
                $_SESSION['error'] = 'Invalid change request ID.';
                header('Location: index.php');
                exit;
            }

            // Get existing data
            $stmt = $db->prepare("SELECT * FROM courses_changes WHERE changeid = ?");
            $stmt->execute([$changeId]);
            $existingData = $stmt->fetch();

            if (!$existingData) {
                $_SESSION['error'] = 'Change request not found.';
                header('Location: index.php');
                exit;
            }

            // Prepare new data
            $newData = [
                'assign_to' => $_POST['assign_to'] ?? '',
                'crm_ticket_reference' => sanitizeText($_POST['crm_ticket_reference'] ?? ''),
                'category' => $_POST['category'] ?? '',
                'description' => sanitizeText($_POST['description'] ?? ''),
                'scope' => $_POST['scope'] ?? '',
                'approval_status' => $_POST['approval_status'] ?? '',
                'urgent' => isset($_POST['urgent']) ? 1 : 0,
                'progress' => $_POST['progress'] ?? 'Not Started'
            ];

            try {
                $db->beginTransaction();

                // Log field changes
                logFieldChanges($changeId, $newData, $existingData, $changedBy);

                // Update main record
                $stmt = $db->prepare("
                    UPDATE courses_changes
                    SET assign_to = ?, crm_ticket_reference = ?, category = ?, description = ?,
                        scope = ?, approval_status = ?, urgent = ?, progress = ?, date_modified = ?
                    WHERE changeid = ?
                ");

                $stmt->execute([
                    $newData['assign_to'], $newData['crm_ticket_reference'], $newData['category'],
                    $newData['description'], $newData['scope'], $newData['approval_status'],
                    $newData['urgent'], $newData['progress'], time(), $changeId
                ]);

                // Process links (get existing ones first)
                $linkStmt = $db->prepare("SELECT * FROM courses_changes_links WHERE changeid = ?");
                $linkStmt->execute([$changeId]);
                $existingLinks = $linkStmt->fetchAll();

                processLinks($changeId, $_POST, $existingLinks, $changedBy);

                // Process new file uploads
                processFiles($changeId, $_FILES, $changedBy);

                // Add comment if provided
                if (!empty($_POST['new_comment'])) {
                    addTimelineEntry($changeId, 'comment', null, sanitizeText($_POST['new_comment']), $changedBy);
                }

                $db->commit();

                $_SESSION['success'] = 'Change request updated successfully!';
                header('Location: view.php?id=' . urlencode($changeId));
                exit;
            } catch (Exception $e) {
                $db->rollBack();
                $_SESSION['error'] = 'Error updating change request: ' . $e->getMessage();
                header('Location: edit.php?id=' . urlencode($changeId));
                exit;
            }
            // Note: break not needed after exit

        default:
            $_SESSION['error'] = 'Invalid action.';
            header('Location: index.php');
            exit;
    }
} else {
    header('Location: index.php');
    exit;
}
