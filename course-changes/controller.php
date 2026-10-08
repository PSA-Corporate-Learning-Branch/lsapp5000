<?php

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_service.php';
require_once __DIR__ . '/../includes/course_change_comment_service.php';
require_once __DIR__ . '/../includes/course_change_link_service.php';
require_once __DIR__ . '/../includes/course_change_file_service.php';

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

/**
 * Move already-validated uploads into place and record them.
 *
 * Validation is deliberately NOT done here — callers run
 * partitionChangeFileCandidates() before opening their transaction, so a
 * rejected file is skipped and reported rather than rolling back the user's
 * unrelated edits (#440).
 *
 * @param list<array{name: string, tmp_name: string, size: int, extension: string}> $validated
 * @return list<string> stored filenames
 */
function storeChangeFiles($changeid, array $validated, $actorId, $fromTempDir = false)
{
    global $db;

    if (!$validated) {
        return [];
    }

    $uploadDir = changeFileUploadsDir();
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $stmt = $db->prepare("
        INSERT INTO courses_changes_files (changeid, filename, original_filename, uploaded_at, uploaded_by_id)
        VALUES (?, ?, ?, ?, ?)
    ");

    $stored = [];
    foreach ($validated as $file) {
        $safeOriginalName = changeFileSafeName($file['name']);
        $safeFilename = changeFileStorageName($changeid, $file['extension']);
        $targetPath = $uploadDir . $safeFilename;

        $moved = $fromTempDir
            ? rename($file['tmp_name'], $targetPath)
            : move_uploaded_file($file['tmp_name'], $targetPath);

        if (!$moved) {
            throw new RuntimeException('Could not save the attachment "' . $safeOriginalName . '".');
        }

        $stmt->execute([$changeid, $safeFilename, $safeOriginalName, time(), $actorId]);
        addTimelineEntry($changeid, 'file_uploaded', null, $safeOriginalName, $actorId);
        $stored[] = $safeFilename;
    }

    return $stored;
}

/**
 * Remove the attachments the edit form ticked for removal.
 *
 * The remove controls are checkboxes inside the main edit form, not a nested
 * <form> — HTML forbids nesting and the browser silently adopts the inner
 * inputs into the outer form, which is exactly how #271 turned "Save" into a
 * delete. NestedFormTest pins that invariant.
 *
 * @param list<string|int> $fileIds
 * @return list<string> display names of the files actually removed
 */
function removeChangeFiles($changeid, array $fileIds, $actorId)
{
    global $db;

    $removed = [];
    foreach ($fileIds as $rawId) {
        $fileId = (int) $rawId;
        if ($fileId <= 0) {
            continue;
        }

        $result = deleteChangeFile($db, $changeid, $fileId);
        if ($result['removed']) {
            $name = (string) $result['original_filename'];
            addTimelineEntry($changeid, 'file_removed', $name, null, $actorId);
            $removed[] = $name;
        }
    }

    return $removed;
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

            // Validate attachments BEFORE the transaction. A rejected file must
            // cost the user that file, not the entire request (#440).
            $sessionFiles = [];
            if (!empty($_POST['from_wizard']) && !empty($_SESSION['change_request_draft']['temp_files'])) {
                $sessionFiles = $_SESSION['change_request_draft']['temp_files'];
            }

            $filesFromTempDir = !empty($sessionFiles);
            if ($filesFromTempDir) {
                $candidates = [];
                foreach ($sessionFiles as $sf) {
                    if (is_file($sf['tmp_name'])) {
                        $candidates[] = [
                            'name' => (string) $sf['name'],
                            'tmp_name' => (string) $sf['tmp_name'],
                            'size' => (int) $sf['size'],
                        ];
                    }
                }
            } else {
                $candidates = changeFileCandidates($_FILES);
            }

            // Partition, don't throw. An unusable attachment must not cost the
            // user an eight-step wizard — the request is created, and the
            // skipped file is reported alongside the success message.
            $filePartition = partitionChangeFileCandidates($candidates);
            $validatedFiles = $filePartition['accepted'];
            $rejectedFiles = $filePartition['rejected'];

            try {
                $db->beginTransaction();

                // Insert main change request
                $stmt = $db->prepare("
                    INSERT INTO courses_changes (
                        changeid, courseid, assign_to_id, crm_ticket_reference, category,
                        description, scope, approval_status, urgent, progress,
                        date_created, date_modified, created_by_id, modified_by_id
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                $stmt->execute([
                    $changeId, $courseid, $assignToId, $crmTicket, $category,
                    $description, $scope, $approvalStatus, $urgent, 'Not Started',
                    $currentTime, $currentTime, $actorId, $actorId
                ]);

                // Add creation timeline entry
                addTimelineEntry($changeId, 'creation', null, "Change request created", $actorId);

                // Process links
                processLinks($changeId, $_POST, [], $actorId);

                // Files were validated before the transaction opened; this only
                // moves them into place and records them.
                storeChangeFiles($changeId, $validatedFiles, $actorId, $filesFromTempDir);

                // Add initial comment if provided — stored in its own table. (#106)
                $initialComment = null;
                if (!empty($_POST['initial_comment'])) {
                    $initialComment = addChangeComment($db, $changeId, $_POST['initial_comment'], $actorId);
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
                        'assignee_email' => $assigneeEmail,
                        'progress' => 'Not Started',
                        'urgent' => $urgent,
                        'assignment_status' => $assigneeName ? ('assigned to ' . $assigneeName) : 'currently unassigned',
                        'view_url' => absoluteUrl(APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeId)),
                        'submitter_email' => $creatorEmail,
                    ];
                    if ($initialComment) {
                        $emailContext['comment_id'] = $initialComment['id'];
                        $emailContext['commenter_name'] = $changedBy;
                        $emailContext['comment_preview'] = mb_substr(strip_tags($_POST['initial_comment']), 0, 200);
                    }

                    $notificationRecipients = $assigneeEmail ? [$assigneeEmail] : [];

                    // Auto-include all course team members (stewards, developers, etc.)
                    $teamEmails = getCourseTeamEmails($courseid);
                    $notificationRecipients = array_unique(array_merge($notificationRecipients, $teamEmails));

                    // The wizard's final step lets the submitter uncheck recipients.
                    if (!empty($_POST['from_wizard']) && isset($_POST['notify_emails'])) {
                        $allowedEmails = array_map(
                            static fn($email) => strtolower(trim($email)),
                            is_array($_POST['notify_emails']) ? $_POST['notify_emails'] : []
                        );
                        $notificationRecipients = array_filter($notificationRecipients, static fn($email) => in_array(strtolower(trim($email)), $allowedEmails, true));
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
                    if (!empty($_POST['from_wizard'])) {
                        $emailContext['recipient_allowlist'] = array_merge(
                            is_array($_POST['notify_emails'] ?? null) ? $_POST['notify_emails'] : [],
                            $directorEmails ?? []
                        );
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
                unset($_SESSION['change_request_draft']);

                $_SESSION['success'] = 'Change request created successfully!';
                if ($rejectedFiles) {
                    $_SESSION['error'] = 'The request was created, but some attachments were skipped: '
                        . implode(' ', $rejectedFiles);
                }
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

            // Validate attachments BEFORE the transaction, and partition rather
            // than throw: a rejected upload must not roll back the description,
            // links and comment the user just wrote (#440).
            $filePartition = partitionChangeFileCandidates(changeFileCandidates($_FILES));
            $validatedFiles = $filePartition['accepted'];
            $rejectedFiles = $filePartition['rejected'];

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

                // Remove the attachments ticked for removal, then add new ones.
                // Both are part of the same transaction as the rest of the edit,
                // so a failure anywhere leaves the request exactly as it was.
                $removedFiles = removeChangeFiles($changeId, (array)($_POST['remove_files'] ?? []), $actorId);
                storeChangeFiles($changeId, $validatedFiles, $actorId);

                // Add comment if provided — stored in its own table. (#106)
                $newComment = null;
                if (!empty($_POST['new_comment'])) {
                    $newComment = addChangeComment($db, $changeId, $_POST['new_comment'], $actorId);
                }

                $db->commit();

                try {
                    // Full-form edits belong in the same summary as inline status, claim, and comment actions.
                    $changes = [];
                    foreach ($newData as $field => $value) {
                        if ((string)($existingData[$field] ?? '') === (string)($value ?? '')) {
                            continue;
                        }
                        if ($field === 'assign_to_id') {
                            $changes['assignee_name'] = [
                                'from' => personDisplayName($db, $existingData['assign_to_id']) ?: 'Unassigned',
                                'to' => personDisplayName($db, $value) ?: 'Unassigned',
                            ];
                        } else {
                            $changes[$field] = [
                                'from' => $field === 'description' ? 'Previous description' : ($existingData[$field] ?? ''),
                                'to' => $field === 'description' ? 'Updated description' : $value,
                            ];
                        }
                    }
                    if ($changes || $newComment) {
                        $courseName = $db->prepare('SELECT course_name FROM courses WHERE course_id = ?');
                        $courseName->execute([$existingData['courseid']]);
                        $people = $db->prepare("SELECT id, email FROM people WHERE id IN (?, ?, ?) AND status = 'Active'");
                        $people->execute([$existingData['created_by_id'], $existingData['assign_to_id'], $newData['assign_to_id']]);
                        $emails = $people->fetchAll(PDO::FETCH_KEY_PAIR);
                        $context = [
                            'changeid' => $changeId,
                            'course_name' => $courseName->fetchColumn() ?: $existingData['courseid'],
                            'view_url' => absoluteUrl(APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeId)),
                            'changes' => $changes,
                            'assignee_email' => $emails[$newData['assign_to_id']] ?? '',
                            'description_preview' => mb_substr(strip_tags($newData['description']), 0, 200),
                        ];
                        if ($newComment) {
                            $context['comment_id'] = $newComment['id'];
                            $context['commenter_name'] = $changedBy;
                            $context['comment_preview'] = mb_substr(strip_tags($_POST['new_comment']), 0, 200);
                        }
                        triggerEmailEvent('course.change.updated', $context, array_values(array_unique(array_filter(array_merge(
                            array_values($emails),
                            getCourseTeamEmails($existingData['courseid'])
                        )))));
                    }
                } catch (Throwable $emailError) {
                    app_log('error', 'Course change update notification failed', ['error' => $emailError->getMessage()]);
                }

                $_SESSION['success'] = $removedFiles
                    ? 'Change request updated. Removed: ' . implode(', ', $removedFiles) . '.'
                    : 'Change request updated successfully!';
                if ($rejectedFiles) {
                    $_SESSION['error'] = 'Your changes were saved, but some attachments were skipped: '
                        . implode(' ', $rejectedFiles);
                }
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
