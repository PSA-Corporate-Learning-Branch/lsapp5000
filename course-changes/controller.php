<?php

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_service.php';
require_once __DIR__ . '/../includes/course_change_comment_service.php';
require_once __DIR__ . '/../includes/course_change_link_service.php';

requireAuth();

function generateChangeId()
{
    return 'CHG' . date('Ymd') . '_' . strtoupper(substr(uniqid(), -6));
}

/**
 * Get email addresses of Course Stewards for a given course.
 * Looks up people linked to the course with Role = 'Course Steward' in courses_people.
 */
function getCourseStewardEmails(string $courseId): array
{
    global $db;
    $stmt = $db->prepare("
        SELECT p.email FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        WHERE cp.course_id = ? AND cp.role IN ('Course Steward', 'steward')
          AND cp.ended_at IS NULL
          AND p.email IS NOT NULL AND p.email != '' AND p.status = 'Active'
    ");
    $stmt->execute([$courseId]);
    return array_column($stmt->fetchAll(), 'email');
}

/**
 * Get email addresses of current course team members.
 */
function getCourseTeamEmails(string $courseId): array
{
    global $db;
    $stmt = $db->prepare("
        SELECT DISTINCT p.email FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        WHERE cp.course_id = ?
          AND cp.ended_at IS NULL
          AND p.email IS NOT NULL AND p.email != '' AND p.status = 'Active'
    ");
    $stmt->execute([$courseId]);
    return array_column($stmt->fetchAll(), 'email');
}

function splitNotificationRecipients(array $allRecipients, ?string $assigneeEmail = null): array
{
    $allRecipients = array_values(array_unique(array_filter($allRecipients)));
    $assigneeRecipients = [];
    $stakeholderRecipients = $allRecipients;

    if ($assigneeEmail) {
        $assigneeRecipients = in_array($assigneeEmail, $allRecipients, true) ? [$assigneeEmail] : [];
        $stakeholderRecipients = array_values(array_diff($allRecipients, [$assigneeEmail]));
    }

    return [$assigneeRecipients, $stakeholderRecipients];
}

function addTimelineEntry($changeid, $field, $previousValue, $newValue, $actorId)
{
    global $db;
    $stmt = $db->prepare("
        INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$changeid, $field, $previousValue, $newValue, $actorId, time()]);
}

function logFieldChanges($changeid, $newData, $existingData, $actorId)
{
    global $db;

    // Assignee is a people.id FK; log the change as before/after NAMES under the
    // 'assign_to' label so the timeline stays human-readable (and survives an
    // IDIR rename, unlike the old free-text value). (#108)
    $oldAssignee = (int)($existingData['assign_to_id'] ?? 0);
    $newAssignee = (int)($newData['assign_to_id'] ?? 0);
    if ($oldAssignee !== $newAssignee) {
        addTimelineEntry(
            $changeid,
            'assign_to',
            personDisplayName($db, $oldAssignee ?: null),
            personDisplayName($db, $newAssignee ?: null),
            $actorId
        );
    }

    $trackedFields = ['crm_ticket_reference', 'category', 'description', 'scope', 'approval_status', 'progress', 'urgent'];

    foreach ($trackedFields as $field) {
        $oldValue = $existingData[$field] ?? null;
        $newValue = $newData[$field] ?? null;

        // Convert boolean to string for comparison
        if ($field === 'urgent') {
            $oldValue = $oldValue ? 'true' : 'false';
            $newValue = $newValue ? 'true' : 'false';
        }

        if ($oldValue !== $newValue) {
            addTimelineEntry($changeid, $field, $oldValue, $newValue, $actorId);
        }
    }
}

function processLinks($changeid, $postData, $existingLinks, $actorId)
{
    global $db;

    // Build the validated submitted set. Keep the raw (browser round-tripped)
    // description for diffing; it is only sanitised when a link is actually
    // stored below.
    $submitted = [];
    if (!empty($postData['hyperlinks'])) {
        foreach ($postData['hyperlinks'] as $index => $rawLink) {
            $link = filter_var(trim((string)$rawLink), FILTER_SANITIZE_URL);
            if ($link === '' || $link === false) {
                continue; // a blank/cleared row means "remove this link"
            }
            if (!isSafeExternalUrl($link)) {
                throw new InvalidArgumentException('One or more links use an invalid or unsafe URL.');
            }
            $submitted[] = [
                'url' => $link,
                'description' => trim((string)($postData['descriptions'][$index] ?? '')),
            ];
        }
    }

    // Reconcile against what is stored so an unchanged link (re-submitted from
    // the pre-filled form) is left alone — no delete/reinsert, no spurious
    // timeline entry, no audit churn (#294).
    $diff = diffChangeLinks($existingLinks, $submitted);

    if (!empty($diff['delete'])) {
        $del = $db->prepare("DELETE FROM courses_changes_links WHERE id = ?");
        foreach ($diff['delete'] as $row) {
            $del->execute([$row['id']]);
            addTimelineEntry($changeid, 'link_removed', null, json_encode(['url' => $row['url'], 'description' => $row['description']]), $actorId);
        }
    }

    if (!empty($diff['insert'])) {
        $ins = $db->prepare("
            INSERT INTO courses_changes_links (changeid, url, description, created_at)
            VALUES (?, ?, ?, ?)
        ");
        foreach ($diff['insert'] as $link) {
            $description = filter_var($link['description'], FILTER_SANITIZE_SPECIAL_CHARS);
            $ins->execute([$changeid, $link['url'], $description, time()]);
            addTimelineEntry($changeid, 'link_added', null, json_encode(['url' => $link['url'], 'description' => $description]), $actorId);
        }
    }
}

function processFiles($changeid, $files, $actorId, $fromTempDir = false)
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

                $moved = $fromTempDir ? rename($tempFile, $targetPath) : move_uploaded_file($tempFile, $targetPath);
                if ($moved) {
                    $stmt = $db->prepare("
                        INSERT INTO courses_changes_files (changeid, filename, original_filename, uploaded_at, uploaded_by_id)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$changeid, $safeFilename, $safeOriginalName, time(), $actorId]);

                    // Log the file upload
                    addTimelineEntry($changeid, 'file_uploaded', null, $safeOriginalName, $actorId);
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

    // Get the authenticated user. $actorId is the people.id FK we persist;
    // $changedBy is the display name used only in email/GitHub text.
    $authenticatedUser = getAuthenticatedUser();
    $userData = getUserData($authenticatedUser);
    $actorId = $userData['id'] ?? null;
    $changedBy = $userData ? $userData['name'] : ($authenticatedUser ?: 'System');

    switch ($action) {
        case 'create':
            $courseid = $_POST['courseid'] ?? '';
            $category = $_POST['category'] ?? '';
            $description = sanitizeText($_POST['description'] ?? '');
            $scope = $_POST['scope'] ?? '';
            $urgent = isset($_POST['urgent']) ? 1 : 0;
            // The people-picker submits a people.id; resolvePersonId() also accepts
            // a legacy idir. Empty/unresolved => null (unassigned). Resolve the name
            // once here so both the email context and the GitHub issue body can use
            // it (the issue body runs even when notifications are skipped). (#108)
            $assignToId = resolvePersonId($db, (string)($_POST['assign_to'] ?? ''));
            $assigneeName = personDisplayName($db, $assignToId) ?? '';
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
                        changeid, courseid, assign_to_id, crm_ticket_reference, category,
                        description, scope, approval_status, urgent, progress,
                        date_created, date_modified, created_by_id
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                $stmt->execute([
                    $changeId, $courseid, $assignToId, $crmTicket, $category,
                    $description, $scope, $approvalStatus, $urgent, 'Not Started',
                    $currentTime, $currentTime, $actorId
                ]);

                // Add creation timeline entry
                addTimelineEntry($changeId, 'creation', null, "Change request created", $actorId);

                // Process links
                processLinks($changeId, $_POST, [], $actorId);

                // Process file uploads (from wizard session, review page session, or direct)
                $sessionFiles = [];
                if (!empty($_POST['from_wizard']) && !empty($_SESSION['change_request_draft']['temp_files'])) {
                    $sessionFiles = $_SESSION['change_request_draft']['temp_files'];
                } elseif (!empty($_POST['from_review']) && !empty($_SESSION['pending_change_files'])) {
                    $sessionFiles = $_SESSION['pending_change_files'];
                }

                if (!empty($sessionFiles)) {
                    $reconstructed = ['uploaded_files' => ['name' => [], 'tmp_name' => [], 'size' => [], 'error' => [], 'type' => []]];
                    foreach ($sessionFiles as $sf) {
                        if (is_file($sf['tmp_name'])) {
                            $reconstructed['uploaded_files']['name'][] = $sf['name'];
                            $reconstructed['uploaded_files']['tmp_name'][] = $sf['tmp_name'];
                            $reconstructed['uploaded_files']['size'][] = $sf['size'];
                            $reconstructed['uploaded_files']['error'][] = UPLOAD_ERR_OK;
                            $reconstructed['uploaded_files']['type'][] = $sf['type'];
                        }
                    }
                    processFiles($changeId, $reconstructed, $actorId, true);
                } else {
                    processFiles($changeId, $_FILES, $actorId);
                }

                // Add initial comment if provided — stored in its own table. (#106)
                if (!empty($_POST['initial_comment'])) {
                    addChangeComment($db, $changeId, $_POST['initial_comment'], $actorId);
                }

                $db->commit();

                // Send email notifications (unless skipped via review screen)
                $skipNotifications = !empty($_POST['skip_notifications']);

                if (!$skipNotifications) {
                    $courseNameStmt = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
                    $courseNameStmt->execute([$courseid]);
                    $courseNameForEmail = $courseNameStmt->fetchColumn() ?: $courseid;

                    $creatorEmail = $userData['email'] ?? '';
                    $assigneeEmail = '';
                    if ($assignToId) {
                        $assigneeStmt = $db->prepare("SELECT email FROM people WHERE id = ?");
                        $assigneeStmt->execute([$assignToId]);
                        $assigneeEmail = (string)($assigneeStmt->fetchColumn() ?: '');
                    }

                    $emailContext = [
                        'changeid' => $changeId,
                        'course_name' => $courseNameForEmail,
                        'category' => $category,
                        'description_preview' => mb_substr(strip_tags($description), 0, 200),
                        'scope' => $scope,
                        'creator_name' => $changedBy,
                        'assignee_name' => $assigneeName ?: 'Unassigned',
                        'assignment_status' => $assigneeName ? ('assigned to ' . $assigneeName) : 'currently unassigned',
                        'view_url' => absoluteUrl(APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeId)),
                        'submitter_email' => $creatorEmail,
                    ];

                    $notificationRecipients = $assigneeEmail ? [$assigneeEmail] : [];

                    // Auto-include all course team members (stewards, developers, etc.)
                    $teamEmails = getCourseTeamEmails($courseid);
                    $notificationRecipients = array_unique(array_merge($notificationRecipients, $teamEmails));

                    // If coming from review page or wizard, filter to only checked recipients
                    if ((!empty($_POST['from_review']) || !empty($_POST['from_wizard'])) && isset($_POST['notify_emails'])) {
                        $allowedEmails = $_POST['notify_emails'];
                        $notificationRecipients = array_intersect($notificationRecipients, $allowedEmails);
                    }

                    // Urgent requests always notify directors of Employees and Leaders teams
                    if ($urgent) {
                        $dirStmt = $db->prepare("
                            SELECT email FROM people
                            WHERE role IN ('Employees', 'Leaders')
                              AND director = 'Director'
                              AND email IS NOT NULL AND email <> ''
                              AND status = 'Active'
                        ");
                        $dirStmt->execute();
                        $directorEmails = array_column($dirStmt->fetchAll(), 'email');
                        $notificationRecipients = array_unique(array_merge($notificationRecipients, $directorEmails));
                    }

                    [$assigneeRecipients, $stakeholderRecipients] = splitNotificationRecipients($notificationRecipients, $assigneeEmail);

                    triggerEmailEvent('course.change.created', $emailContext, $assigneeRecipients);
                    triggerEmailEvent('course.change.created.stakeholder', $emailContext, $stakeholderRecipients);
                }

                // Create GitHub issue if the course has a linked repository
                try {
                    $repoStmt = $db->prepare("SELECT repository_url, course_name FROM courses WHERE course_id = ?");
                    $repoStmt->execute([$courseid]);
                    $courseRow = $repoStmt->fetch();
                    $repoUrl = $courseRow['repository_url'] ?? '';

                    if ($repoUrl) {
                        require_once __DIR__ . '/../includes/github_client.php';
                        $repoParts = parseGitHubRepoUrl($repoUrl);
                        if ($repoParts && getGitHubConfig()) {
                            $courseNameForIssue = $courseRow['course_name'] ?: $courseid;
                            $issueTitle = '[' . $changeId . '] ' . $category . ': ' . mb_substr(strip_tags($description), 0, 80);
                            $viewUrl = appAbsoluteBaseUrl() . 'course-changes/view.php?id=' . urlencode($changeId);

                            $issueBody = "## Course Change Request\n\n"
                                . "**Course:** $courseNameForIssue\n"
                                . "**Category:** $category\n"
                                . "**Scope:** $scope\n"
                                . "**Created by:** $changedBy\n"
                                . ($assigneeName ? "**Assigned to:** $assigneeName\n" : '')
                                . ($urgent ? "**Priority:** Urgent\n" : '')
                                . "\n---\n\n"
                                . "### Description\n\n" . $description . "\n\n"
                                . "---\n\n"
                                . "*This issue was automatically created by LSApp. "
                                . "View the full request: " . $viewUrl . "*";

                            $issue = createGitHubIssue($repoParts['owner'], $repoParts['repo'], $issueTitle, $issueBody);
                            if ($issue) {
                                $ghStmt = $db->prepare("UPDATE courses_changes SET github_issue_number = ?, github_issue_url = ? WHERE changeid = ?");
                                $ghStmt->execute([$issue['number'], $issue['html_url'], $changeId]);
                                addTimelineEntry($changeId, 'github_issue', null, 'Issue #' . $issue['number'] . ' created', $actorId);
                            }
                        }
                    }
                } catch (Exception $e) {
                    // GitHub issue creation is best-effort — don't fail the request
                    app_log('error', 'GitHub issue creation failed for $changeId', ['error' => $e->getMessage()]);
                }

                // Clean up session data
                unset($_SESSION['pending_change_request'], $_SESSION['pending_change_files'], $_SESSION['change_request_draft']);

                $_SESSION['success'] = 'Change request created successfully!';
                header('Location: view.php?id=' . urlencode($changeId) . '&new=1');
                exit;
            } catch (InvalidArgumentException $e) {
                $db->rollBack();
                $_SESSION['error'] = $e->getMessage();
                // nosemgrep: php.lang.security.injection.tainted-sql-string.tainted-sql-string
                header('Location: create.php?courseid=' . urlencode($courseid));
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

            // Prepare new data. The people-picker submits a people.id; resolve it
            // (also accepts a legacy idir) to the assign_to_id FK. (#108)
            $newData = [
                'assign_to_id' => resolvePersonId($db, (string)($_POST['assign_to'] ?? '')),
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
                logFieldChanges($changeId, $newData, $existingData, $actorId);

                // Update main record (stamp who modified it)
                $stmt = $db->prepare("
                    UPDATE courses_changes
                    SET assign_to_id = ?, crm_ticket_reference = ?, category = ?, description = ?,
                        scope = ?, approval_status = ?, urgent = ?, progress = ?, date_modified = ?,
                        modified_by_id = ?
                    WHERE changeid = ?
                ");

                $stmt->execute([
                    $newData['assign_to_id'], $newData['crm_ticket_reference'], $newData['category'],
                    $newData['description'], $newData['scope'], $newData['approval_status'],
                    $newData['urgent'], $newData['progress'], time(), $actorId, $changeId
                ]);

                // Process links (get existing ones first)
                $linkStmt = $db->prepare("SELECT * FROM courses_changes_links WHERE changeid = ?");
                $linkStmt->execute([$changeId]);
                $existingLinks = $linkStmt->fetchAll();

                processLinks($changeId, $_POST, $existingLinks, $actorId);

                // Process new file uploads
                processFiles($changeId, $_FILES, $actorId);

                // Add comment if provided — stored in its own table. (#106)
                if (!empty($_POST['new_comment'])) {
                    addChangeComment($db, $changeId, $_POST['new_comment'], $actorId);
                }

                $db->commit();

                $_SESSION['success'] = 'Change request updated successfully!';
                header('Location: view.php?id=' . urlencode($changeId));
                exit;
            } catch (InvalidArgumentException $e) {
                $db->rollBack();
                $_SESSION['error'] = $e->getMessage();
                header('Location: edit.php?id=' . urlencode($changeId));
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
