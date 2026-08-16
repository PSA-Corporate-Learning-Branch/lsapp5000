<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/Parsedown.php';
require_once __DIR__ . '/includes/github_client.php';
require_once __DIR__ . '/includes/surveys_db.php';
require_once __DIR__ . '/includes/course_service.php';
require_once __DIR__ . '/includes/course_edit_service.php';
require_once __DIR__ . '/includes/scheduling_config_service.php';
require_once __DIR__ . '/includes/scheduling_gate.php';
require_once __DIR__ . '/includes/completion_model_service.php';
require_once __DIR__ . '/includes/course_technology_service.php';
require_once __DIR__ . '/includes/hosting_platform_service.php';
require_once __DIR__ . '/includes/course_relationship_service.php';
require_once __DIR__ . '/includes/course_outcome_service.php';
require_once __DIR__ . '/includes/analytics_course_tab.php';

requireAuth();

$base = APP_BASE_PATH;
$courseId = $_GET['id'] ?? 0;

if (!$courseId) {
    header("Location: $base/courses.php");
    exit;
}

// Handle note actions
$noteMessage = '';
$noteMessageType = '';
$isHtmxPost = !empty($_SERVER['HTTP_HX_REQUEST']);
$htmxSwapTarget = ''; // which section to re-render for htmx

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $currentUser = getAuthenticatedUser();
    $result = ['message' => '', 'type' => ''];

    // Map actions to service calls and htmx swap targets
    $targetMap = [
        'add_note' => 'notes', 'edit_note' => 'notes', 'delete_note' => 'notes',
        'add_link' => 'links', 'edit_link' => 'links', 'delete_link' => 'links',
        'add_related' => 'related', 'remove_related' => 'related',
        'add_outcome' => 'outcomes', 'remove_outcome' => 'outcomes',
        'add_team_member' => 'team', 'retire_team_member' => 'team',
        'reinstate_team_member' => 'team', 'delete_team_history' => 'team',
        'save_scheduling_config' => 'scheduling-config',
        'add_scheduling_note' => 'scheduling-notes',
        'edit_scheduling_note' => 'scheduling-notes',
        'delete_scheduling_note' => 'scheduling-notes',
        'create_scheduling_series' => 'scheduling-terms',
        'sync_repo' => 'repository', 'unpublish_repo' => 'repository',
        'set_publish_target' => 'repository',
        'convert_to_repo' => 'content-folder',
    ];

    switch ($action) {
        case 'add_note':
            $result = addCourseNote($db, $courseId, $_POST['note'] ?? '', $currentUser);
            break;
        case 'edit_note':
            $result = editCourseNote($db, (int)($_POST['note_id'] ?? 0), $_POST['note'] ?? '', $currentUser);
            break;
        case 'delete_note':
            $result = deleteCourseNote($db, (int)($_POST['note_id'] ?? 0), $currentUser);
            break;
        case 'add_link':
            $result = addCourseLink($db, $courseId, $_POST['url'] ?? '', (int)($_POST['link_type_id'] ?? 0), $_POST['description'] ?? '', $currentUser);
            break;
        case 'edit_link':
            $result = editCourseLink($db, (int)($_POST['link_id'] ?? 0), $_POST['url'] ?? '', (int)($_POST['link_type_id'] ?? 0), $_POST['description'] ?? '', $currentUser);
            break;
        case 'delete_link':
            $result = deleteCourseLink($db, (int)($_POST['link_id'] ?? 0), $currentUser);
            break;
        case 'add_related':
            if (isAdmin()) {
                $result = addCourseRelationship($db, (string)$courseId, $_POST['related_course_id'] ?? '', (int)($_POST['relationship_type_id'] ?? 0));
            }
            break;
        case 'remove_related':
            if (isAdmin()) {
                $result = removeCourseRelationship($db, (string)$courseId, $_POST['related_course_id'] ?? '', (int)($_POST['relationship_type_id'] ?? 0));
            }
            break;
        case 'add_outcome':
            // The outcome picker submits outcome_id (an existing learning_outcomes.id)
            // or outcome_new (free text) — a typed name is create-or-attach, making
            // the new outcome available to every other course.
            if (isAdmin()) {
                $result = addCourseOutcome($db, (string)$courseId, $_POST['outcome_id'] ?? '', $_POST['outcome_new'] ?? '');
            }
            break;
        case 'remove_outcome':
            if (isAdmin()) {
                $result = removeCourseOutcome($db, (string)$courseId, $_POST['outcome_id'] ?? '');
            }
            break;
        case 'add_team_member':
            // The people picker submits member_person = a people.id (or a legacy
            // idir); addCourseTeamMember() resolves either via resolvePersonId(). (#108)
            $result = addCourseTeamMember($db, $courseId, $_POST['member_person'] ?? '', $_POST['member_role'] ?? '');
            break;
        case 'retire_team_member':
            $result = retireCourseTeamMember($db, $courseId, $_POST['member_idir'] ?? '', $_POST['member_role'] ?? '', $_POST['member_date'] ?? '');
            break;
        case 'reinstate_team_member':
            if (isAdmin()) {
                $result = reinstateCourseTeamMember($db, $courseId, $_POST['member_idir'] ?? '', $_POST['member_role'] ?? '', $_POST['member_date'] ?? '');
            }
            break;
        case 'delete_team_history':
            if (isAdmin()) {
                $result = deleteCourseTeamHistory($db, $courseId, $_POST['member_idir'] ?? '', $_POST['member_role'] ?? '', $_POST['member_date'] ?? '');
            }
            break;
        case 'save_scheduling_config':
            if (isAdmin()) {
                $result = saveCourseSchedulingConfig($db, $courseId, [
                    'frequency_id' => $_POST['frequency_id'] ?? '',
                    'webinar_platform' => $_POST['webinar_platform'] ?? '',
                    'tech_support' => $_POST['tech_support'] ?? '',
                    'facilitator_signup' => $_POST['facilitator_signup'] ?? '',
                ]);
            }
            break;
        case 'add_scheduling_note':
            $result = addCourseSchedulingNote($db, $courseId, $_POST['note'] ?? '', $currentUser);
            break;
        case 'edit_scheduling_note':
            $result = editCourseSchedulingNote($db, (int)($_POST['note_id'] ?? 0), $_POST['note'] ?? '', $currentUser);
            break;
        case 'delete_scheduling_note':
            $result = deleteCourseSchedulingNote($db, (int)($_POST['note_id'] ?? 0), $currentUser);
            break;
        case 'create_scheduling_series':
            if (isAdmin()) {
                $termIdForSeries = (int)($_POST['term_id'] ?? 0);
                $pwRaw = $_POST['preferred_weekday'] ?? '';
                $preferredWeekday = null;
                if ($pwRaw !== '' && ctype_digit((string)$pwRaw)) {
                    $dow = (int)$pwRaw;
                    if ($dow >= 1 && $dow <= 5) {
                        $preferredWeekday = $dow;
                    }
                }
                if ($termIdForSeries > 0) {
                    $result = createCourseSeriesInTerm($db, $courseId, $termIdForSeries, $currentUser, $preferredWeekday);
                }
            }
            break;
        case 'sync_repo':
            if (isAdmin()) {
                require_once __DIR__ . '/includes/course_publish_service.php';
                $result = publishCourseRepo($db, $courseId, $_POST['publish_target'] ?? '');
            }
            break;
        case 'unpublish_repo':
            if (isAdmin()) {
                require_once __DIR__ . '/includes/course_publish_service.php';
                $result = unpublishCourseRepo($db, $courseId);
            }
            break;
        case 'set_publish_target':
            if (isAdmin()) {
                require_once __DIR__ . '/includes/course_publish_service.php';
                $result = setCoursePublishTarget($db, $courseId, $_POST['publish_target'] ?? '');
            }
            break;
        case 'convert_to_repo':
            if (isAdmin()) {
                require_once __DIR__ . '/includes/course_repo_convert_service.php';
                // Enqueue only — packaging a real folder (hundreds–thousands of
                // files) runs in the background worker, not the web request.
                $result = enqueueCourseRepoConversion(
                    $db,
                    $courseId,
                    trim($_POST['repo_name'] ?? ''),
                    sanitizeText(trim($_POST['repo_description'] ?? '')),
                    is_string($currentUser) ? $currentUser : null
                );
            }
            break;
    }

    $noteMessage = $result['message'];
    $noteMessageType = $result['type'];
    $htmxSwapTarget = $targetMap[$action] ?? '';

    if ($noteMessage && !$isHtmxPost) {
        // Scheduling actions need to land back on the scheduling tab
        $isSchedulingAction = in_array(
            $htmxSwapTarget,
            ['scheduling-config', 'scheduling-notes', 'scheduling-terms'],
            true
        );
        $tabQs = $isSchedulingAction ? '&tab=scheduling' : '';
        redirectWithFlash(
            $base . '/course.php?id=' . urlencode($courseId) . $tabQs,
            $noteMessage,
            $noteMessageType
        );
    }
}

// Pick up flash message (non-htmx only)
if (!$isHtmxPost) {
    $flash = getFlash();
    if ($flash) {
        $noteMessage = $flash['message'];
        $noteMessageType = $flash['type'];
    }
}


// Get course details with partner name
$courseStmt = $db->prepare("
    SELECT c.*, p.name AS partner_name, p.slug AS partner_slug,
           plat.name AS platform_name, plat.description AS platform_description,
           dm.slug AS delivery_method_slug, dm.name AS delivery_method_name,
           dm.description AS delivery_method_description,
           a.name AS audience, a.description AS audience_description,
           t.name AS topic, t.description AS topic_description
    FROM courses c
    LEFT JOIN partners p ON c.learninghub_partner_id = p.id
    -- courses.platform holds the platform NAME for legacy rows but the slug id for
    -- newer ones; match either so the name + description resolve in both cases.
    LEFT JOIN platforms plat ON c.platform = plat.id OR c.platform = plat.name
    LEFT JOIN delivery_methods dm ON c.delivery_method_id = dm.id
    LEFT JOIN audiences a ON c.audience_id = a.id
    LEFT JOIN topics t ON c.topic_id = t.id
    WHERE c.course_id = :id
");
$courseStmt->execute([':id' => $courseId]);
$course = $courseStmt->fetch();

if (!$course) {
    header("Location: $base/courses.php");
    exit;
}

// Look up requested_by and modified_by people via FK
$courseRequestedByPerson = null;
if (!empty($course['requested_by_person_id'])) {
    $rbStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, profile_image FROM people WHERE id = ?");
    $rbStmt->execute([$course['requested_by_person_id']]);
    $courseRequestedByPerson = $rbStmt->fetch(PDO::FETCH_ASSOC);
}
$courseModifiedByPerson = null;
if (!empty($course['modified_by_person_id'])) {
    $mbStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, profile_image FROM people WHERE id = ?");
    $mbStmt->execute([$course['modified_by_person_id']]);
    $courseModifiedByPerson = $mbStmt->fetch(PDO::FETCH_ASSOC);
}

// Get development partners
$devPartnersStmt = $db->prepare("
    SELECT dp.*
    FROM development_partners dp
    INNER JOIN courses_development_partners cdp ON dp.id = cdp.development_partner_id
    WHERE cdp.course_id = :courseId
    ORDER BY dp.name
");
$devPartnersStmt->execute([':courseId' => $courseId]);
$devPartners = $devPartnersStmt->fetchAll();

// Get all classes for this course
$classesStmt = $db->prepare("
    SELECT c.*,
           (SELECT GROUP_CONCAT(p.idir, ',')
              FROM classes_people cp JOIN people p ON p.id = cp.person_id
              WHERE cp.class_id = c.class_id AND cp.role = 'Facilitator' AND cp.ended_at IS NULL) AS facilitating
    FROM classes c
    WHERE c.course_id = :courseId
    ORDER BY c.start_date DESC
");
$classesStmt->execute([':courseId' => $courseId]);
$allCourseClasses = $classesStmt->fetchAll();
$totalClasses = count($allCourseClasses);

// Split into upcoming and past
$courseUpcoming = [];
$coursePast = [];
$todayDate = date('Y-m-d');
foreach ($allCourseClasses as $cls) {
    if (($cls['start_date'] ?? '9999') >= $todayDate) {
        $courseUpcoming[] = $cls;
    } else {
        $coursePast[] = $cls;
    }
}
usort($courseUpcoming, fn($a, $b) => ($a['start_date'] ?? '') <=> ($b['start_date'] ?? ''));

// Class tab
$courseClassTab = $_GET['cl_tab'] ?? 'upcoming';
if (!in_array($courseClassTab, ['upcoming', 'past', 'calendar'])) {
    $courseClassTab = 'upcoming';
}
$courseCalYear = (int)($_GET['cl_year'] ?? date('Y'));
$courseCalMonth = (int)($_GET['cl_month'] ?? date('n'));
if ($courseCalMonth < 1) {
    $courseCalMonth = 12;
    $courseCalYear--;
}
if ($courseCalMonth > 12) {
    $courseCalMonth = 1;
    $courseCalYear++;
}
$courseCalClasses = [];
if ($courseClassTab === 'calendar') {
    foreach ($allCourseClasses as $cls) {
        if (empty($cls['start_date'])) {
            continue;
        }
        if ((int)date('n', strtotime($cls['start_date'])) === $courseCalMonth && (int)date('Y', strtotime($cls['start_date'])) === $courseCalYear) {
            $day = (int)date('j', strtotime($cls['start_date']));
            $courseCalClasses[$day][] = $cls;
        }
    }
}
$classes = $allCourseClasses; // backward compat

// Get active change requests
$activeChangesStmt = $db->prepare("
    SELECT changeid, category, description, scope, urgent, progress,
           date_created
    FROM courses_changes
    WHERE courseid = :courseId AND progress != 'Closed'
    ORDER BY urgent DESC, date_created DESC
");
$activeChangesStmt->execute([':courseId' => $courseId]);
$activeChanges = $activeChangesStmt->fetchAll();

// Get completed change requests
$completedChangesStmt = $db->prepare("
    SELECT changeid, category, description, scope, urgent, progress,
           date_created, date_modified
    FROM courses_changes
    WHERE courseid = :courseId AND progress = 'Closed'
    ORDER BY date_modified DESC
    LIMIT 20
");
$completedChangesStmt->execute([':courseId' => $courseId]);
$completedChanges = $completedChangesStmt->fetchAll();

// Course activity timeline — aggregates change request comments, class notes, and audit entries
$activityStmt = $db->prepare("
    SELECT 'comment' AS type, cmt.created_at AS timestamp, ctp.name AS actor,
           cmt.comment AS detail, cc.changeid AS ref_id, cc.category AS ref_label
    FROM courses_changes_comments cmt
    JOIN courses_changes cc ON cmt.changeid = cc.changeid
    LEFT JOIN people ctp ON ctp.id = cmt.created_by_id
    WHERE cc.courseid = :cid1
    UNION ALL
    SELECT 'class_note' AS type, cn.id AS timestamp, '' AS actor,
           cn.note AS detail, cn.class_id AS ref_id, 'Class Note' AS ref_label
    FROM classes_notes cn
    JOIN classes cl ON cn.class_id = cl.class_id
    WHERE cl.course_id = :cid2
    UNION ALL
    SELECT 'audit' AS type, al.created_at AS timestamp, al.actor AS actor,
           COALESCE(al.changes_json, al.context_json) AS detail,
           al.entity_id AS ref_id, al.action AS ref_label
    FROM audit_log al
    WHERE al.entity_type = 'courses' AND al.entity_id = :cid3
    UNION ALL
    SELECT 'team_change' AS type, al.created_at AS timestamp, al.actor AS actor,
           al.context_json AS detail, al.entity_id AS ref_id, al.action AS ref_label
    FROM audit_log al
    WHERE al.entity_type = 'courses_people' AND al.context_json LIKE :cid4
    ORDER BY timestamp DESC
    LIMIT 50
");
$activityStmt->execute([':cid1' => $courseId, ':cid2' => $courseId, ':cid3' => $courseId, ':cid4' => '%' . $courseId . '%']);
$activityTimeline = $activityStmt->fetchAll();

// Get course links
$linksStmt = $db->prepare("
    SELECT cl.*, lt.name AS link_type_name, lt.url_type, p.idir AS created_by
    FROM courses_links cl
    LEFT JOIN link_types lt ON lt.id = cl.link_type_id
    LEFT JOIN people p ON p.id = cl.created_by_id
    WHERE cl.course_id = ?
    ORDER BY cl.sort_order, lt.display_order, lt.name
");
$linksStmt->execute([$courseId]);
$courseLinks = $linksStmt->fetchAll();
$linkTypes = $db->query("SELECT id, name, url_type FROM link_types ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);

// Get typed course-to-course relationships (both directions) + data for the add form
$relatedCourses = getRelatedCoursesForCourse($db, (string)$courseId);
$relationshipTypes = listRelationshipTypes($db);
$candStmt = $db->prepare("SELECT course_id, course_name FROM courses WHERE course_id <> ? ORDER BY course_name, course_id");
$candStmt->execute([$courseId]);
$relationshipCandidates = $candStmt->fetchAll(PDO::FETCH_ASSOC);

// Get course notes
$notesStmt = $db->prepare("
    SELECT cn.*, p.name AS author_name, p.preferred_name, p.last_name
    FROM courses_notes cn
    LEFT JOIN people p ON p.id = cn.created_by_id
    WHERE cn.course_id = ?
    ORDER BY cn.created_at DESC
");
$notesStmt->execute([$courseId]);
$courseNotes = $notesStmt->fetchAll();

// Sync history for this course
$syncStmt = $db->prepare("
    SELECT cc.*, sr.started_at as sync_date
    FROM course_changes cc
    JOIN sync_runs sr ON cc.sync_id = sr.sync_id
    WHERE cc.course_id = :courseId
    ORDER BY cc.created_at DESC
    LIMIT 10
");
$syncStmt->execute([':courseId' => $courseId]);
$syncChanges = $syncStmt->fetchAll();

$parsedown = new Parsedown();
$parsedown->setSafeMode(true);

// Build registration + hosted-content URLs, separated by concern.
//
// Registration = where a learner enrols (the *registration platform* side):
// PSALS courses register in ELM via elm_course_id; otherwise an explicit
// registration_link.
$registrationUrl = null;
if ($course['platform'] === 'PSA Learning System' && $course['elm_course_id']) {
    $registrationUrl = 'https://learning.gov.bc.ca/psc/CHIPSPLM/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_CRS_DTL_FL.GBL?Page=LM_CRS_DTL_FL&Action=U&ForceSearch=Y&LM_CI_ID=' . $course['elm_course_id'];
} elseif ($course['registration_link'] && isSafeExternalUrl($course['registration_link'])) {
    // Only treat a safe http(s) link as the registration URL — the stored value
    // may be an attacker-planted javascript: URL (course-request path), and it is
    // rendered into the "View Registration" href below.
    $registrationUrl = $course['registration_link'];
}

// Hosted content = where the actual course content lives/runs (the *hosting
// platform* side). In priority: the published course site (this course's repo
// deployed to the private/public course hosts), else a dedicated elearning/
// webinar link, else the live path.
//
// Resolve the published-site URL here (was previously inline in the Repository
// sidebar panel) so it can feed the "View Hosted Content" action. The panel's
// admin sync section reuses these same vars.
require_once __DIR__ . '/includes/course_publish_service.php';
$publishTarget = $course['repo_publish_target'] ?? '';
$publishSlug = coursePublishSlug($course['repository_url'] ?? '');
$isPublished = in_array($publishTarget, ['private', 'public'], true) && $publishSlug !== null;
$targetLabel = '';
$siteUrl = '';
if ($isPublished) {
    $targetLabel = $publishTarget === 'private' ? 'IDIR-protected' : 'Public';
    $siteBase = $publishTarget === 'private'
        ? (COURSES_PRIVATE_URL !== '' ? COURSES_PRIVATE_URL : ($base . '/courses'))
        : COURSES_PUBLIC_URL;
    $siteUrl = $siteBase !== '' ? rtrim($siteBase, '/') . '/' . rawurlencode($publishSlug) . '/' : '';
}
// Only linkable once the site has actually been deployed (reachable to all viewers).
$publishedSiteUrl = ($isPublished && !empty($course['repo_published_at']) && $siteUrl !== '') ? $siteUrl : null;

$hostedContentUrl = null;
if ($publishedSiteUrl !== null) {
    $hostedContentUrl = $publishedSiteUrl;
} else {
    $eLearningLinkStmt = $db->prepare("SELECT cl.url FROM courses_links cl JOIN link_types lt ON lt.id = cl.link_type_id WHERE cl.course_id = :id AND lt.slug = 'elearning-webinar-link' ORDER BY cl.sort_order, cl.id LIMIT 1");
    $eLearningLinkStmt->execute([':id' => $courseId]);
    $eLearningLinkUrl = $eLearningLinkStmt->fetchColumn();
    if ($eLearningLinkUrl) {
        $hostedContentUrl = $eLearningLinkUrl;
    } elseif ($course['path_live']) {
        $hostedContentUrl = $course['path_live'];
    }
}

// Registration-platform completeness, judged against the completion model.
//  - No platform set: allowed but flagged — a subtle warning for Resource/Public
//    content (which legitimately needs no enrolment), escalating to a danger for
//    any other model (where enrolment is expected).
//  - Explicit "No registration": fine for Resource/Public, but a danger-level
//    contradiction for any other model (the course needs enrolment yet is marked
//    as needing none).
$isResourceModel = (($course['completion_model'] ?? '') === 'resource');
$registrationPlatformMissing = empty($course['platform']);
$registrationIsNone = (($course['platform'] ?? '') === 'No registration');
$registrationAlertLevel = null;   // null | 'warning' | 'danger'
$registrationAlertKind = null;    // null | 'missing' | 'contradiction'
if ($registrationPlatformMissing) {
    $registrationAlertKind = 'missing';
    $registrationAlertLevel = $isResourceModel ? 'warning' : 'danger';
} elseif ($registrationIsNone && !$isResourceModel) {
    $registrationAlertKind = 'contradiction';
    $registrationAlertLevel = 'danger';
}

$courseIsActive = (($course['status'] ?? '') === 'Active');
$isPsalsCourse = (($course['platform'] ?? '') === 'PSA Learning System');

// PSA Learning System identifier completeness for an ACTIVE course: it needs both
// its ELM Item Code (drives the sync/HUB feed) and its ELM Course ID (builds the
// registration link). Flagged right by the registration actions, mirroring the
// course editor. This is the dedicated PSALS warning, so the generic activation
// banner below is scoped to non-PSALS courses to avoid doubling up.
$psalsActive = $isPsalsCourse && $courseIsActive;
$psalsItemCodeMissing = $psalsActive && empty($course['item_code']);
$psalsCourseIdMissing = $psalsActive && empty($course['elm_course_id']);

// Hard registration-config errors that make an *Active* (non-PSALS) course invalid
// — it is live, yet learners have no working way to enrol. Same rule the editor
// enforces before a course can be set Active; surfaced here as a loud banner for
// any course that reached (or remains) Active while misconfigured.
$activationConfigErrors = ($courseIsActive && !$isPsalsCourse)
    ? courseActivationConfigErrors($course)
    : [];

// Look up survey if course has a CHEFS form ID
$surveyLink = null;
if (!empty($course['chefs_form_id'])) {
    $svStmt = getSurveysDb()->prepare("SELECT id, name FROM surveys WHERE form_id = ?");
    $svStmt->execute([$course['chefs_form_id']]);
    $surveyRow = $svStmt->fetch();
    if ($surveyRow) {
        $surveyLink = ['id' => $surveyRow['id'], 'name' => $surveyRow['name']];
    }
}

// Fetch resource reviews linked to this course
$reviewsStmt = $db->prepare("
    SELECT review_id, status, resource_name, resource_type, created_by, created_at,
           principle_overall_percent, recommended_updates
    FROM resource_reviews
    WHERE course_id = ?
    ORDER BY created_at DESC
");
$reviewsStmt->execute([$courseId]);
$courseReviews = $reviewsStmt->fetchAll(PDO::FETCH_ASSOC);

// Determine the display platform name
$platformDisplay = $course['platform_name'] ?? $course['platform'] ?? null;

// Resolve the course's completion model (data-driven lookup) for the header badge.
// Slug is a soft FK to completion_models.slug; an unmatched/blank slug yields no badge.
$courseModel = null;
if (!empty($course['completion_model'])) {
    $courseModel = getCompletionModelBySlug($db, (string)$course['completion_model']);
}

// Multi-select course-tech taxonomies for the "Key Details" grid on the info tab.
$courseHostingPlatforms = getHostingPlatformsForCourse($db, $course['course_id']);
$courseTechnologies = getCourseTechnologiesForCourse($db, $course['course_id']);

// Learning outcomes for the info-tab panel; the full outcome list feeds the
// admin picker (options are both the no-JS control and the combobox's data).
$courseOutcomes = getCourseOutcomes($db, $course['course_id']);
$allLearningOutcomes = isAdmin() ? getAllLearningOutcomes($db) : [];

// Per-term flags for the Key Details grid. Blank terms get a warning treatment;
// completion 'undefined' counts as unset, and course technology is only "missing"
// for non-classroom courses (a classroom course needs none).
$registrationMissing = empty($platformDisplay);
$deliveryMissing     = empty($course['delivery_method_name']);
$completionUndefined = !$courseModel || (($courseModel['slug'] ?? '') === 'undefined');
$isClassroomDelivery = (($course['delivery_method_slug'] ?? '') === 'classroom');
$technologiesEmpty   = empty($courseTechnologies);
$technologiesMissing = $technologiesEmpty && !$isClassroomDelivery;
$topicMissing        = empty($course['topic']);
$audienceMissing     = empty($course['audience']);

// Fetch GitHub repo stats if repository_url is set
$repoStats = null;
if (!empty($course['repository_url'])) {
    $repoParts = parseGitHubRepoUrl($course['repository_url']);
    if ($repoParts) {
        $repoStats = getCachedRepoStats($repoParts['owner'], $repoParts['repo']);
    }
}

$page_title = $course['course_name'];

// Scheduling tab is relevant for live-session delivery methods regardless of
// which learning partner owns the course. It stays hidden until the scheduling
// feature is switched on; super users can preview it beforehand.
$showSchedulingTab = in_array(
    $course['delivery_method_slug'] ?? '',
    ['classroom', 'webinar', 'blended'],
    true
) && schedulingVisibleToCurrentUser();

// Main page tabs: info (default), survey, reviews, stats (front-end analytics, #424), changes
$validTabs = ['info', 'survey', 'reviews', 'stats', 'changes'];
if ($showSchedulingTab) {
    $validTabs[] = 'scheduling';
}
$mainTab = $_GET['tab'] ?? 'info';
if (!in_array($mainTab, $validTabs, true)) {
    $mainTab = 'info';
}
$isMainTabHtmx = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['tab']);
// POST actions that swap a nested section inside the scheduling tab must NOT
// trigger the main-tab fragment flush at the top of the tabs container — they
// handle their own ob_end_clean at the section boundary.
if ($isHtmxPost && in_array(
    $htmxSwapTarget,
    ['scheduling-config', 'scheduling-notes', 'scheduling-terms'],
    true
)) {
    $isMainTabHtmx = false;
}

// Scheduling config (loaded for the scheduling tab)
$schedulingConfig = null;
$schedulingFrequencies = [];
$schedulingConfigNotes = [];
$courseSchedulers = [];
$schedulingTerms = [];
if ($mainTab === 'scheduling') {
    $schedulingConfig = getCourseSchedulingConfig($db, $courseId);
    $schedulingFrequencies = listSchedulingFrequencies($db, true);
    $schedulingConfigNotes = listCourseSchedulingNotes($db, $courseId);
    $courseSchedulers = getCourseSchedulers($db, $courseId);

    // Scheduling terms to list in the sidebar:
    //  - any draft or open term (so admins can add tentative classes)
    //  - plus any term of any status that already has classes for this course
    $stStmt = $db->prepare(
        "SELECT t.id, t.name, t.status, t.start_date, t.end_date,"
        . " (SELECT COUNT(*) FROM scheduling_classes WHERE term_id = t.id AND course_id = ?) AS class_count"
        . " FROM scheduling_terms t"
        . " WHERE t.status IN ('draft', 'open')"
        . "    OR EXISTS (SELECT 1 FROM scheduling_classes sc WHERE sc.term_id = t.id AND sc.course_id = ?)"
        . " ORDER BY t.start_date DESC"
    );
    $stStmt->execute([$courseId, $courseId]);
    $schedulingTerms = $stStmt->fetchAll();
}

// Changes sub-tabs: active, completed, timeline
$changesTab = $_GET['ch_tab'] ?? 'active';
if (!in_array($changesTab, ['active', 'completed', 'timeline'])) {
    $changesTab = 'active';
}
$isChangesTabHtmx = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['ch_tab']);

// Existing htmx for class sub-tabs
$isHtmxRequest = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['cl_tab']);
if ($isHtmxRequest || $isHtmxPost || $isMainTabHtmx || $isChangesTabHtmx) {
    ob_start();
} else {
    $extraHeadScripts = [];
    if (!empty($surveyLink)) {
        $extraHeadScripts[] = APP_BASE_PATH . '/assets/vendor/chartjs/chart.umd.min.js';
    }
    include 'includes/header.php';
}

// Has survey?
$hasSurvey = !empty($surveyLink);
// Has reviews?
$hasReviews = !empty($courseReviews);
// Has changes?
$hasActiveChanges = !empty($activeChanges);
$changeTotalCount = count($activeChanges) + count($completedChanges ?? []);
?>

<style>
.collapse-horizontal { transition: none !important; }
#mainContent { transition: none !important; }
@media (max-width: 768px) {
    #filterSidebar { position: fixed; top: 0; left: 0; height: 100vh; z-index: 1050; width: 300px !important; }
    #mainContent { margin-left: 0 !important; width: 100% !important; }
}
/* Key Details taxonomy cards: subtle hover feedback + underline links on hover. */
[data-pf-anchor="course-key-details"] .card { transition: background-color .12s ease; }
[data-pf-anchor="course-key-details"] .card:hover { background-color: var(--bs-secondary-bg); }
[data-pf-anchor="course-key-details"] .card.bg-warning-subtle:hover { background-color: var(--bs-warning-border-subtle); }
[data-pf-anchor="course-key-details"] a:hover { text-decoration: underline !important; }
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">

            <div class="d-grid gap-2 mb-3" data-pf-anchor="course-actions">
                <?php if ($registrationUrl) : ?>
                    <a href="<?= htmlspecialchars($registrationUrl) ?>" target="_blank" rel="noopener" class="btn btn-primary">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>View Registration
                    </a>
                <?php elseif ($registrationAlertLevel !== null) : ?>
                    <div class="alert alert-<?= $registrationAlertLevel ?> py-2 px-2 small mb-0 d-flex align-items-start gap-2" role="alert">
                        <i class="bi bi-exclamation-triangle<?= $registrationAlertLevel === 'danger' ? '-fill' : '' ?> mt-1 flex-shrink-0" aria-hidden="true"></i>
                        <div>
                            <?php if ($registrationAlertKind === 'contradiction') : ?>
                                <strong>Marked &ldquo;No registration&rdquo;.</strong>
                                This course&rsquo;s completion model expects learners to enrol &mdash; set a registration platform or switch it to the Resource/Public model.
                            <?php elseif ($registrationAlertLevel === 'danger') : ?>
                                <strong>No registration platform set.</strong>
                                Learners have no way to enrol in this course.
                            <?php else : ?>
                                <strong>No registration platform set.</strong>
                                That&rsquo;s fine for Resource/Public content.
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if ($psalsItemCodeMissing || $psalsCourseIdMissing) : ?>
                    <div class="alert alert-danger py-2 px-2 small mb-0 d-flex align-items-start gap-2" role="alert">
                        <i class="bi bi-exclamation-triangle-fill mt-1 flex-shrink-0" aria-hidden="true"></i>
                        <div>
                            <strong>Incomplete PSA Learning System setup.</strong>
                            This active course is missing
                            <?php if ($psalsItemCodeMissing && $psalsCourseIdMissing) : ?>
                                its <strong>ELM Item Code</strong> and <strong>ELM Course ID</strong> &mdash; it can&rsquo;t sync to the HUB feed and learners have no registration link.
                            <?php elseif ($psalsItemCodeMissing) : ?>
                                its <strong>ELM Item Code</strong> &mdash; it can&rsquo;t sync to the HUB feed without one.
                            <?php else : ?>
                                its <strong>ELM Course ID</strong> &mdash; the registration link can&rsquo;t be built without it.
                            <?php endif; ?>
                            <a href="<?= $base ?>/course_edit.php?id=<?= urlencode($courseId) ?>" class="alert-link">Edit course</a>.
                        </div>
                    </div>
                <?php endif; ?>
                <?php if ($hostedContentUrl) : ?>
                    <a href="<?= htmlspecialchars($hostedContentUrl) ?>" target="_blank" rel="noopener" class="btn <?= $registrationUrl ? 'btn-outline-primary' : 'btn-primary' ?>">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>View Hosted Content
                    </a>
                <?php endif; ?>
                <a href="<?= $base ?>/course-changes/create.php?courseid=<?= urlencode($courseId) ?>" class="btn btn-outline-success">Request Change</a>
                <?php if ($course['platform'] === 'PSA Learning System' && $course['elm_course_id']) : ?>
                    <a href="https://learning.gov.bc.ca/psp/CHIPSPLM/EMPLOYEE/ELM/c/LM_COURSESTRUCTURE.LM_CI_LA_CMP.GBL?LM_CI_ID=<?= htmlspecialchars($course['elm_course_id']) ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Edit in ELM
                    </a>
                <?php endif; ?>
                
                <a href="<?= $base ?>/course_edit.php?id=<?= urlencode($courseId) ?>" class="btn btn-outline-primary">Edit Course</a>
                <?php if (isSuperUser()) : ?>
                    <a href="<?= $base ?>/delete.php?type=course&amp;id=<?= urlencode($courseId) ?>"
                       class="btn btn-outline-danger" title="Permanently delete this course (super only)">
                        <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete Course&hellip;
                    </a>
                <?php endif; ?>
                <?php
                $courseMethod = strtolower($course['delivery_method_name'] ?? '');
                $hasCalendarDelivery = str_contains($courseMethod, 'webinar') || str_contains($courseMethod, 'blended') || str_contains($courseMethod, 'classroom');
                if ($hasCalendarDelivery) : ?>
                <a href="<?= $base ?>/class-bulk-insert.php?courseid=<?= urlencode($courseId) ?>" class="btn btn-outline-success">
                    <i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Request New Class
                </a>
                    <?php
                    $hasScheduledClasses = $db->prepare("SELECT COUNT(*) FROM classes WHERE course_id = ? AND start_date IS NOT NULL");
                    $hasScheduledClasses->execute([$courseId]);
                    if ((int)$hasScheduledClasses->fetchColumn() > 0) : ?>
                <a href="<?= $base ?>/documentation/ical-subscribe.php?scope=course:<?= urlencode($courseId) ?>" class="btn btn-outline-secondary">
                    <i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Calendar Subscribe
                </a>
                    <?php endif;
                endif; ?>
            </div>

            <!-- Scheduling -->
            <?php if ($course['class_days'] || $course['start_time'] || $course['end_time'] || $course['min_enroll'] || $course['max_enroll']) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Scheduling<?= docInfoIcon('docs/guides/class-scheduling.md', 'About class scheduling') ?></h2>
            <div class="p-2 bg-body-secondary rounded small" data-pf-anchor="course-scheduling">
                <?php if ($course['class_days']) : ?>
                    <div class="d-flex justify-content-between"><span class="text-body-secondary">Duration</span><span><?= htmlspecialchars($course['class_days']) ?> day(s)</span></div>
                <?php endif; ?>
                <?php if ($course['start_time'] || $course['end_time']) : ?>
                    <div class="d-flex justify-content-between"><span class="text-body-secondary">Times</span><span><?= htmlspecialchars($course['start_time'] ?? '') ?> &ndash; <?= htmlspecialchars($course['end_time'] ?? '') ?></span></div>
                <?php endif; ?>
                <?php if ($course['min_enroll'] || $course['max_enroll']) : ?>
                    <div class="d-flex justify-content-between"><span class="text-body-secondary">Enrollment</span><span><?= (int)($course['min_enroll'] ?? 0) ?: '?' ?> &ndash; <?= (int)($course['max_enroll'] ?? 0) ?: '?' ?></span></div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- People: corporate partner + development partners + course team -->
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">People</h2>

            <!-- Partners -->
            <?php if ($course['partner_name'] || !empty($devPartners)) : ?>
                <?php if ($course['partner_name']) : ?>
                <div class="p-2 bg-body-secondary rounded mb-2 d-flex align-items-center gap-2" data-pf-anchor="course-partner">
                    <i class="bi bi-building fs-3 text-body-secondary" aria-hidden="true"></i>
                    <div>
                        <div class="text-body-secondary small">Corporate Partner</div>
                        <a href="<?= $base ?>/partner_view.php?id=<?= (int)$course['learninghub_partner_id'] ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars($course['partner_name']) ?></a>
                    </div>
                </div>
                <?php endif; ?>
                <?php if (!empty($devPartners)) : ?>
                <div class="p-2 bg-body-secondary rounded mb-2" data-pf-anchor="course-development-partners">
                    <div class="text-body-secondary fw-semibold mb-1">Development Partners</div>
                    <?php foreach ($devPartners as $dp) : ?>
                        <div class="small">
                            <a href="<?= $base ?>/partners-development/view.php?id=<?= urlencode($dp['id']) ?>" class="text-decoration-none"><?= htmlspecialchars($dp['name']) ?></a>
                            <?php if ($dp['status'] !== 'active') : ?>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars(ucfirst($dp['status'])) ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            <?php endif; ?>

            <!-- Course Team -->
            <?php if ($isHtmxPost && $htmxSwapTarget === 'team') {
                ob_end_clean();
                // Announce the change to assistive tech (the swap doesn't move focus).
                htmxAnnounce($noteMessage ?: 'Course team updated.');
            } ?>
            <?php
            $isExternalPartner = $course['partner_name'] && $course['partner_name'] !== 'PSA Corporate Learning Branch';
            if ($isExternalPartner) :
                // Show partner contacts instead of course team
                $partnerContactStmt = $db->prepare("
                    SELECT pc.*, p.profile_image, p.idir as people_idir, p.title as people_title
                    FROM partner_contacts pc
                    LEFT JOIN people p ON p.id = pc.person_id
                    WHERE pc.partner_id = ? AND pc.retired_at IS NULL
                    ORDER BY pc.name
                ");
                $partnerContactStmt->execute([(int)$course['learninghub_partner_id']]);
                $partnerContacts = $partnerContactStmt->fetchAll();
                ?>
            <div data-pf-anchor="course-partner-contacts">
            <h3 class="h6 text-body-secondary mt-3 mb-2">Partner Contacts<?= docInfoIcon('docs/guides/partners.md', 'About Learning Partners') ?></h3>
            <p class="text-body-secondary small mb-2">This course is managed by <?= htmlspecialchars($course['partner_name']) ?>, not directly by the Corporate Learning Branch.</p>
                <?php if (!empty($partnerContacts)) : ?>
                    <?php foreach ($partnerContacts as $contact) :
                        $contactName = $contact['name'];
                        $contactTitle = ($contact['title'] && $contact['title'] !== 'Unknown') ? $contact['title'] : ($contact['people_title'] ?? '');
                        $hasPersonLink = !empty($contact['people_idir']);
                        $contactIdir = $contact['idir'] ?? '';
                        ?>
                <div class="mb-2 p-2 bg-body-secondary rounded">
                    <div class="d-flex align-items-center gap-2">
                        <?php if ($hasPersonLink) : ?>
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($contactIdir) ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
                        <?php else : ?>
                        <span class="flex-shrink-0">
                        <?php endif; ?>
                            <?php if (!empty($contact['profile_image'])) : ?>
                                <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($contactIdir) ?>" alt="" class="rounded-circle" width="36" height="36" style="object-fit: cover;">
                            <?php else : ?>
                                <?= profilePlaceholder($contactName, 36) ?>
                            <?php endif; ?>
                        <?php if ($hasPersonLink) : ?>
                        </a>
                        <?php else : ?>
                        </span>
                        <?php endif; ?>
                        <div style="min-width: 0;">
                            <?php if ($hasPersonLink) : ?>
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($contactIdir) ?>" class="text-decoration-none fw-semibold small d-block text-truncate"><?= htmlspecialchars($contactName) ?></a>
                            <?php else : ?>
                                <span class="fw-semibold small d-block text-truncate"><?= htmlspecialchars($contactName) ?></span>
                            <?php endif; ?>
                            <?php if ($contactTitle) : ?>
                                <div class="text-body-secondary text-truncate" style="font-size: 0.75rem;"><?= htmlspecialchars($contactTitle) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                    <?php endforeach; ?>
                <?php else : ?>
                <p class="text-body-secondary small">No contacts listed for this partner.</p>
                <?php endif; ?>
            </div><!-- /[data-pf-anchor="course-partner-contacts"] -->

            <?php else : ?>
            <div id="course-team-section">
            <h3 class="h6 text-body-secondary mt-3 mb-2">Course Team<?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h3>
                <?php if ($noteMessage && $htmxSwapTarget === 'team') : ?>
                <div class="alert alert-<?= htmlspecialchars($noteMessageType) ?> py-1 px-2 small mb-2" role="alert"><?= htmlspecialchars($noteMessage) ?></div>
                <?php endif; ?>
                <?php
            // Get ALL people for this course (active and retired).
            // ended_at IS NULL means the member is still on the team.
                $allTeamStmt = $db->prepare("
                SELECT cp.role, p.idir, cp.date, cp.ended_at,
                       p.name, p.email, p.preferred_name, p.last_name, p.title, p.profile_image
                FROM courses_people cp
                JOIN people p ON p.id = cp.person_id
                WHERE cp.course_id = ?
                ORDER BY cp.role, cp.date DESC
            ");
                $allTeamStmt->execute([$courseId]);
                $allTeamMembers = $allTeamStmt->fetchAll();

            // Group active assignments by role for required-role warnings.
                $teamByRole = [];
                foreach ($allTeamMembers as $m) {
                    if ($m['ended_at'] === null) {
                        $teamByRole[$m['role']][] = $m;
                    }
                }

            // Build person-centric: for each IDIR, split rows into active
            // roles (ended_at IS NULL) and history (ended_at IS NOT NULL).
                $roleOrder = [];
                try {
                    foreach ($db->query("SELECT name, sort_order FROM course_team_roles ORDER BY sort_order, name") as $r) {
                        $roleOrder[$r['name']] = (int)$r['sort_order'];
                    }
                } catch (PDOException $e) {
                    // Table may not exist yet
                }

                $personMap = [];
                foreach ($allTeamMembers as $m) {
                    $idir = $m['idir'];
                    if (!isset($personMap[$idir])) {
                        $personMap[$idir] = [
                        'info' => $m,
                        'roles' => [],
                        'history' => [],
                        ];
                    }
                    if ($m['ended_at'] === null) {
                        $personMap[$idir]['roles'][$m['role']] = $m['date'];
                    } else {
                        $personMap[$idir]['history'][] = $m;
                    }
                }

                // Split the main team view from "former members". A person with
                // only history rows (no active roles) is strictly former. Someone
                // with both active and retired assignments appears on the main
                // team AND in the history section (for their retired roles).
                $formerMembers = [];
                foreach ($personMap as $idir => $entry) {
                    if (!empty($entry['history'])) {
                        $formerMembers[$idir] = $entry;
                    }
                    if (empty($entry['roles'])) {
                        unset($personMap[$idir]);
                    }
                }

            // Sort each person's roles by the predefined sort_order
                foreach ($personMap as &$entry) {
                    uksort($entry['roles'], function ($a, $b) use ($roleOrder) {
                        return ($roleOrder[$a] ?? 999) <=> ($roleOrder[$b] ?? 999);
                    });
                }
                unset($entry);

            // Load predefined roles for warnings and dropdown
                $predefinedRoles = [];
                try {
                    $predefinedRoles = $db->query("SELECT * FROM course_team_roles ORDER BY sort_order, name")->fetchAll(PDO::FETCH_ASSOC);
                } catch (PDOException $e) {
                    // Table may not exist yet
                }

                $hasSteward = isset($teamByRole['Course Steward']);
                $hasDeveloper = isset($teamByRole['Developer']);
                ?>

                <?php if (!$hasSteward) : ?>
                <div class="alert alert-danger py-1 px-2 small mb-2" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>No Course Steward assigned
                </div>
                <?php endif; ?>
                <?php if (!$hasDeveloper) : ?>
                <div class="alert alert-warning py-1 px-2 small mb-2" role="alert">
                    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>No Developer assigned
                </div>
                <?php endif; ?>

                <?php if (!empty($personMap)) : ?>
                    <?php foreach ($personMap as $idir => $entry) :
                        $person = $entry['info'];
                        $roles = $entry['roles'];
                        ?>
                    <div class="mb-2 p-2 bg-body-secondary rounded">
                        <div class="d-flex align-items-center gap-2">
                            <a href="<?= $base ?>/person.php?id=<?= urlencode($idir) ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
                                <?php if (!empty($person['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($idir) ?>" alt="" class="rounded-circle" width="36" height="36" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($person), 36) ?>
                                <?php endif; ?>
                            </a>
                            <div style="min-width: 0; flex: 1;">
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($idir) ?>" class="text-decoration-none fw-semibold small d-block text-truncate"><?= htmlspecialchars(displayName($person)) ?></a>
                                <?php if ($person['title']) : ?>
                                    <div class="text-body-secondary text-truncate" style="font-size: 0.75rem;"><?= htmlspecialchars($person['title']) ?></div>
                                <?php endif; ?>
                                <div class="d-flex flex-wrap gap-1 mt-1 align-items-center">
                                    <?php foreach ($roles as $role => $date) : ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis d-inline-flex align-items-center gap-1">
                                            <?= htmlspecialchars($role) ?>
                                            <?php if (isAdmin()) : ?>
                                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="d-inline"
                                                  hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-team-section" hx-swap="outerHTML"
                                                  hx-confirm="Retire <?= htmlspecialchars(displayName($person)) ?> from <?= htmlspecialchars($role) ?>? Their service record will be preserved.">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="retire_team_member">
                                                <input type="hidden" name="member_idir" value="<?= htmlspecialchars($idir) ?>">
                                                <input type="hidden" name="member_role" value="<?= htmlspecialchars($role) ?>">
                                                <input type="hidden" name="member_date" value="<?= htmlspecialchars($date) ?>">
                                                <button type="submit" class="btn-close btn-close-sm" style="font-size: 0.55rem;" aria-label="Retire from <?= htmlspecialchars($role) ?>" title="Retire from <?= htmlspecialchars($role) ?>"></button>
                                            </form>
                                            <?php endif; ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else : ?>
                <p class="text-body-secondary small">No team members assigned.</p>
                <?php endif; ?>

                <?php if (!empty($formerMembers)) : ?>
                <details class="mt-3">
                    <summary class="text-body-secondary small" style="cursor: pointer;">Former members (<?= count($formerMembers) ?>)</summary>
                    <?php foreach ($formerMembers as $idir => $entry) :
                        $person = $entry['info'];
                        foreach ($entry['history'] as $prev) : ?>
                        <div class="d-flex align-items-center gap-2 mt-2 ms-2 small">
                            <a href="<?= $base ?>/person.php?id=<?= urlencode($idir) ?>" class="text-decoration-none text-truncate" style="min-width: 0; flex: 1;">
                                <?= htmlspecialchars(displayName($person)) ?>
                            </a>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis" style="font-size: 0.65rem;"><?= htmlspecialchars($prev['role']) ?></span>
                            <span class="text-body-tertiary" style="font-size: 0.7rem;">
                                <?= htmlspecialchars(substr($prev['date'], 0, 10)) ?>–<?= htmlspecialchars(substr((string)$prev['ended_at'], 0, 10)) ?>
                            </span>
                            <?php if (isAdmin()) : ?>
                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="d-inline"
                                  hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-team-section" hx-swap="outerHTML"
                                  hx-confirm="Reinstate <?= htmlspecialchars(displayName($person)) ?> as <?= htmlspecialchars($prev['role']) ?>?">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="reinstate_team_member">
                                <input type="hidden" name="member_idir" value="<?= htmlspecialchars($prev["idir"]) ?>">
                                <input type="hidden" name="member_role" value="<?= htmlspecialchars($prev['role']) ?>">
                                <input type="hidden" name="member_date" value="<?= htmlspecialchars($prev['date']) ?>">
                                <button type="submit" class="btn btn-sm text-success py-0 px-1 border-0" aria-label="Reinstate" title="Reinstate"><i class="bi bi-arrow-counterclockwise"></i></button>
                            </form>
                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="d-inline"
                                  hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-team-section" hx-swap="outerHTML"
                                  hx-confirm="Permanently delete this historical entry? (Use only to undo a mistaken add — retiring preserves the record.)">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete_team_history">
                                <input type="hidden" name="member_idir" value="<?= htmlspecialchars($prev["idir"]) ?>">
                                <input type="hidden" name="member_role" value="<?= htmlspecialchars($prev['role']) ?>">
                                <input type="hidden" name="member_date" value="<?= htmlspecialchars($prev['date']) ?>">
                                <button type="submit" class="btn btn-sm text-danger py-0 px-1 border-0" aria-label="Permanently delete" title="Permanently delete"><i class="bi bi-trash3"></i></button>
                            </form>
                            <?php endif; ?>
                        </div>
                        <?php endforeach;
                    endforeach; ?>
                </details>
                <?php endif; ?>

            <details class="mb-3">
                <summary class="btn btn-sm btn-outline-success w-100">Add team member</summary>
                <div class="p-2 mt-2 border rounded">
                    <!-- The <people-picker> auto-submits this form on selection;
                         hx-post makes that a partial swap of #course-team-section.
                         Falls back to a normal submit + reload with no JS. -->
                    <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>"
                          hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-team-section" hx-swap="outerHTML">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_team_member">
                        <div class="mb-2">
                            <label class="form-label" for="member_role">Role <span class="text-danger" aria-hidden="true">*</span></label>
                            <select name="member_role" id="member_role" class="form-select form-select-sm" required aria-label="New team member role">
                                <option value="">Select role...</option>
                                <?php foreach ($predefinedRoles as $r) : ?>
                                    <option value="<?= htmlspecialchars($r['name']) ?>"><?= htmlspecialchars($r['name']) ?><?= $r['importance'] === 'required' ? ' *' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?= peoplePickerField($db, [
                            'name' => 'member_person',
                            'scope' => 'active',
                            'label' => 'Pick a person to add',
                            'placeholder' => 'Type a name or IDIR…',
                            'required' => true,
                        ]) ?>
                    </form>
                </div>
            </details>
            </div><!-- /#course-team-section -->
                <?php if ($isHtmxPost && $htmxSwapTarget === 'team') {
                    exit;
                } ?>
            <?php endif; /* isExternalPartner */ ?>


            <!-- Publishing: hosting / repo / content folder / LearningHUB / Open Access -->
            <?php $showPublishing = !empty($courseHostingPlatforms) || !empty($course['repository_url']) || !empty($course['legacy_content_folder']) || isAdmin(); ?>
            <?php if ($showPublishing) : ?>
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Publishing<?= docInfoIcon('docs/guides/course-repo-publishing.md', 'About course repo publishing') ?></h2>
            <div class="card mb-3" data-pf-anchor="course-publishing">
                <div class="list-group list-group-flush">

            <!-- Hosting Platform(s): where the course content lives/runs -->
                <?php if (!empty($courseHostingPlatforms)) : ?>
            <div class="list-group-item py-2 d-flex flex-wrap align-items-baseline gap-2" data-pf-anchor="course-hosting-platform">
                <span class="text-body-secondary small"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>Hosting</span>
                <span class="fw-semibold small"><?= htmlspecialchars(implode(', ', array_column($courseHostingPlatforms, 'name'))) ?></span>
            </div>
                <?php endif; ?>

                <?php if (!empty($course['repository_url'])) : ?>
            <div class="list-group-item py-2" id="course-repository" data-pf-anchor="course-repository">
                <div class="text-body-secondary fw-semibold mb-1"><i class="bi bi-github me-1" aria-hidden="true"></i>Repository</div>
                    <?php if ($repoStats) : ?>
                    <div class="small">
                        <a href="<?= htmlspecialchars($repoStats['html_url']) ?>" target="_blank" rel="noopener" class="text-decoration-none"><?= htmlspecialchars($repoStats['full_name']) ?></a>
                    </div>
                    <div class="d-flex flex-wrap gap-2 mt-1 small text-body-secondary">
                        <?php if ($repoStats['language']) : ?>
                            <span><?= htmlspecialchars($repoStats['language']) ?></span>
                        <?php endif; ?>
                        <?php if ($repoStats['open_issues_count']) : ?>
                            <span><?= number_format($repoStats['open_issues_count']) ?> issues</span>
                        <?php endif; ?>
                    </div>
                    <?php else : ?>
                    <div class="small">
                        <?php if (isSafeExternalUrl($course['repository_url'])) : ?>
                            <a href="<?= htmlspecialchars($course['repository_url']) ?>" target="_blank" rel="noopener" class="text-decoration-none"><?= htmlspecialchars($course['repository_url']) ?></a>
                        <?php else : ?>
                            <span class="text-break"><?= htmlspecialchars($course['repository_url']) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php /* The public "view site" link is the sidebar "View Hosted Content"
                         action; admins flip the publish target inline here. The target is
                         set (and folders reconciled) without a download — deploy/refresh is
                         the separate Sync repo button. */ ?>

                    <?php if (isAdmin() && $publishSlug !== null) : ?>
                    <div class="border-top mt-2 pt-2 small">
                        <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="mb-2">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="set_publish_target">
                            <label for="publish_target_select" class="form-label mb-1 text-body-secondary">Course site</label>
                            <div class="d-flex gap-1">
                                <select class="form-select form-select-sm" id="publish_target_select" name="publish_target">
                                    <option value="" <?= $isPublished ? '' : 'selected' ?>>Not published</option>
                                    <option value="private" <?= $publishTarget === 'private' ? 'selected' : '' ?>>Private (IDIR-protected)</option>
                                    <option value="public" <?= $publishTarget === 'public' ? 'selected' : '' ?>>Public</option>
                                </select>
                                <button type="submit" class="btn btn-sm btn-outline-primary flex-shrink-0">Apply</button>
                            </div>
                        </form>
                        <?php if ($isPublished) : ?>
                            <div class="text-body-secondary mb-2">
                                <?php if (!empty($course['repo_published_at'])) : ?>
                                    Last synced <?= htmlspecialchars($course['repo_published_at']) ?>
                                <?php else : ?>
                                    Not yet synced.
                                <?php endif; ?>
                            </div>
                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="sync_repo">
                                <input type="hidden" name="publish_target" value="<?= htmlspecialchars($publishTarget) ?>">
                                <button type="submit" class="btn btn-sm btn-primary w-100">
                                    <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Sync repo
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
            </div>
                <?php endif; ?>

                <?php if (!empty($course['legacy_content_folder'])) :
                    $contentSource = $course['legacy_content_source'] ?? 'learning';
                    $contentSourceCfg = getContentInventorySource($contentSource);
                    $contentBaseUrl = $contentSourceCfg['base_url'] ?? LEARNING_INVENTORY_BASE_URL;
                    $contentSourceLabel = $contentSourceCfg['label'] ?? 'Learning (Intranet)';
                    ?>
            <div class="list-group-item py-2" id="course-content-folder" data-pf-anchor="course-content-folder">
                <div class="text-body-secondary fw-semibold mb-1"><i class="bi bi-folder me-1" aria-hidden="true"></i>Content Folder</div>
                <div class="small mb-1"><code><?= htmlspecialchars($course['legacy_content_folder']) ?></code></div>
                <div class="small text-body-secondary mb-2"><?= htmlspecialchars($contentSourceLabel) ?></div>
                <div class="d-flex flex-column gap-1">
                    <a href="<?= $base ?>/content-inventory/folder-detail.php?path=<?= urlencode($course['legacy_content_folder']) ?>&amp;source=<?= urlencode($contentSource) ?>" class="btn btn-sm btn-outline-primary btn-sm">
                        <i class="bi bi-folder2-open me-1" aria-hidden="true"></i>Browse
                    </a>
                    <a href="<?= htmlspecialchars($contentBaseUrl . $course['legacy_content_folder']) ?>/" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary btn-sm">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Open on Server
                    </a>
                </div>
                    <?php if (isAdmin() && empty($course['repository_url'])) :
                        require_once __DIR__ . '/includes/course_repo_convert_service.php';
                        $convJob = latestCourseRepoConversion($db, $courseId);
                        $convActive = $convJob && in_array($convJob['status'], ['pending', 'running'], true);
                        ?>
                        <?php if ($convActive) : ?>
                        <div class="border-top mt-2 pt-2 small">
                            <div class="d-flex align-items-center gap-2 text-body-emphasis">
                                <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                                Converting <code><?= htmlspecialchars($convJob['repo_name']) ?></code> to a GitHub repo…
                            </div>
                            <div class="text-body-secondary mt-1">
                                Queued <?= htmlspecialchars((string)$convJob['created_at']) ?>. This runs in the background —
                                <a href="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>#course-content-folder">reload</a> to check.
                            </div>
                        </div>
                        <?php else :
                        // Suggest a repo name from the course short code, falling back to the folder.
                            $suggestSource = (string)($course['course_short'] ?? '') !== '' ? $course['course_short'] : $course['legacy_content_folder'];
                            $suggestedRepo = strtolower(trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $suggestSource), '-'));
                            $convertOrg = getGitHubConfig()['org'] ?? 'the org';
                            ?>
                            <?php if ($convJob && $convJob['status'] === 'error') : ?>
                            <div class="alert alert-warning py-2 small mt-2 mb-0" role="alert">
                                Last conversion failed: <?= htmlspecialchars((string)$convJob['message']) ?>
                            </div>
                            <?php endif; ?>
                        <details class="border-top mt-2 pt-2 small">
                            <summary class="text-body-secondary" style="cursor: pointer;">
                                <i class="bi bi-github me-1" aria-hidden="true"></i>Convert to GitHub repo
                            </summary>
                            <p class="text-body-secondary mt-2 mb-2">
                                Packages this folder's contents into a new private repository in
                                <code><?= htmlspecialchars($convertOrg) ?></code>, then links it to this course so you can publish it as a course site. Runs in the background — you'll see the link here when it finishes.
                            </p>
                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="convert_to_repo">
                                <div class="mb-2">
                                    <label for="repo_name" class="form-label mb-1">Repository name</label><?= docInfoIcon('docs/guides/course-repo-scaffolding.md', 'About course repo scaffolding') ?>
                                    <input type="text" class="form-control form-control-sm" id="repo_name" name="repo_name"
                                           value="<?= htmlspecialchars($suggestedRepo) ?>"
                                           pattern="[A-Za-z0-9._-]+" required
                                           aria-describedby="repo_name_help">
                                    <div id="repo_name_help" class="form-text">Letters, numbers, dots, dashes, underscores.</div>
                                </div>
                                <div class="mb-2">
                                    <label for="repo_description" class="form-label mb-1">Description <span class="text-body-secondary">(optional)</span></label>
                                    <input type="text" class="form-control form-control-sm" id="repo_description" name="repo_description"
                                           value="<?= htmlspecialchars((string)($course['course_name'] ?? '')) ?>" maxlength="350">
                                </div>
                                <button type="submit" class="btn btn-sm btn-primary w-100"
                                        onclick="return confirm('Queue this content folder to be converted into a new GitHub repository?');">
                                    <i class="bi bi-github me-1" aria-hidden="true"></i>Convert to repository
                                </button>
                            </form>
                        </details>
                        <?php endif; ?>
                    <?php endif; ?>
            </div>
                <?php endif; ?>

            <!-- LearningHUB Status -->
                <?php
                $hubInclude = (int)($course['hub_published'] ?? 0) === 1;
                $hubPersist = (int)($course['hub_persistent'] ?? 0) === 1;
                $hubSync = !empty($course['hub_include_sync']);
                ?>
                <?php if (isAdmin()) : ?>
            <div class="list-group-item py-2" data-pf-anchor="course-learninghub">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="fw-semibold small">LearningHUB</span>
                    <?php if ($hubInclude) : ?>
                        <span class="badge bg-success-subtle text-success-emphasis">Published</span>
                    <?php else : ?>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis">Not Published</span>
                    <?php endif; ?>
                </div>
                <div class="small text-body-secondary">
                    <?php if ($hubSync) : ?>
                        <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Managed by sync
                    <?php else : ?>
                        <i class="bi bi-hand-index me-1" aria-hidden="true"></i>Manually managed
                    <?php endif; ?>
                    <?php if ($hubPersist) : ?>
                        <span class="ms-2"><i class="bi bi-pin-angle me-1" aria-hidden="true"></i>Persistent</span>
                    <?php endif; ?>
                </div>
                    <?php if ($hubPersist && ($course['hub_persist_state'] ?? '') === 'inactive') : ?>
                    <div class="small text-body-secondary mt-1">
                        <span class="badge bg-warning-subtle text-warning-emphasis">Retired</span>
                        <span class="ms-1">Launch button replaced by the message below</span>
                    </div>
                    <?php endif; ?>
                    <?php if ($hubPersist && !empty($course['hub_persist_message'])) : ?>
                    <div class="small text-body-secondary mt-1 fst-italic"><?= htmlspecialchars($course['hub_persist_message']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($course['hub_expires_at'])) : ?>
                    <div class="small text-body-secondary mt-1">Expires: <?= htmlspecialchars($course['hub_expires_at']) ?></div>
                    <?php endif; ?>
                    <?php if ($hubInclude && $course['course_name_slug']) : ?>
                    <div class="small mt-1">
                        <a href="https://corporatelearning.gww.gov.bc.ca/learninghub/course/<?= htmlspecialchars($course['course_name_slug']) ?>/" target="_blank" rel="noopener" class="text-decoration-none">
                            <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>View on LearningHUB
                        </a>
                    </div>
                    <?php endif; ?>
            </div>

            <!-- Open Access -->
                    <?php
                    $openAccess = !empty($course['open_access_optin']);
                    ?>
            <div class="list-group-item py-2" data-pf-anchor="course-open-access">
                <div class="d-flex justify-content-between align-items-center">
                    <span class="fw-semibold small">Open Access<?= docInfoIcon('docs/guides/open-access.md', 'About Open Access') ?></span>
                    <?php if ($openAccess) : ?>
                        <span class="badge bg-primary-subtle text-primary-emphasis">Opted In</span>
                    <?php else : ?>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis">Not Opted In</span>
                    <?php endif; ?>
                </div>
            </div>
                <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Links -->
            <?php if ($isHtmxPost && $htmxSwapTarget === 'links') {
                ob_end_clean();
            } ?>
            <div id="course-links-section">
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Links
                <?php if (count($courseLinks) > 0) : ?>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($courseLinks) ?></span>
                <?php endif; ?>
            </h2>

                <?php foreach ($courseLinks as $link) :
                    $isLinkOwner = ($link['created_by'] === getAuthenticatedUser());
                    $editLinkId = 'edit-link-' . $link['id'];
                    ?>
                <div class="mb-2 p-2 bg-body-secondary rounded">
                    <div class="d-flex justify-content-between align-items-start">
                        <div class="text-truncate">
                            <?php if (($link['url_type'] ?? 'url') === 'path') : ?>
                                <div class="fw-semibold small"><?= htmlspecialchars($link['link_type_name'] ?? 'Path') ?></div>
                                <code class="small text-break"><?= htmlspecialchars($link['url']) ?></code>
                            <?php elseif (isSafeExternalUrl($link['url'])) : ?>
                                <a href="<?= htmlspecialchars($link['url']) ?>" target="_blank" rel="noopener" class="text-decoration-none fw-semibold small"><?= htmlspecialchars($link['link_type_name'] ?? 'Link') ?></a>
                            <?php else : ?>
                                <span class="fw-semibold small"><?= htmlspecialchars($link['link_type_name'] ?? 'Link') ?></span>
                                <code class="small text-break"><?= htmlspecialchars($link['url']) ?></code>
                            <?php endif; ?>
                            <?php if ($link['description']) : ?>
                                <div class="text-body-secondary" style="font-size: 0.75rem;"><?= htmlspecialchars($link['description']) ?></div>
                            <?php endif; ?>
                        </div>
                        <?php if ($isLinkOwner || isAdmin()) : ?>
                            <div class="d-flex gap-1 flex-shrink-0">
                                <button type="button" class="btn btn-sm py-0 px-1 border-0 text-body-secondary"
                                        onclick="document.getElementById('<?= $editLinkId ?>').classList.toggle('d-none')"
                                        aria-label="Edit link"><i class="bi bi-pencil"></i></button>
                                <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="d-inline"
                                      hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-links-section" hx-swap="outerHTML">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_link">
                                    <input type="hidden" name="link_id" value="<?= $link['id'] ?>">
                                    <button type="submit" class="btn btn-sm py-0 px-1 border-0 text-danger" aria-label="Delete link"><i class="bi bi-trash"></i></button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php if ($isLinkOwner || isAdmin()) : ?>
                        <div id="<?= $editLinkId ?>" class="d-none mt-1">
                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>"
                                  hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-links-section" hx-swap="outerHTML">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="edit_link">
                                <input type="hidden" name="link_id" value="<?= $link['id'] ?>">
                                <select name="link_type_id" class="form-select form-select-sm mb-1" required aria-label="Link type">
                                    <?php foreach ($linkTypes as $lt) : ?>
                                        <option value="<?= $lt['id'] ?>" <?= (int)$link['link_type_id'] === (int)$lt['id'] ? 'selected' : '' ?>><?= htmlspecialchars($lt['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <input type="text" name="url" class="form-control form-control-sm mb-1" value="<?= htmlspecialchars($link['url']) ?>" placeholder="https://... or \\server\path" required aria-label="Link URL">
                                <input type="text" name="description" class="form-control form-control-sm mb-1" value="<?= htmlspecialchars($link['description'] ?? '') ?>" placeholder="Description (optional)" aria-label="Link description">
                                <button type="submit" class="btn btn-sm btn-primary">Save</button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>

                <?php if (empty($courseLinks)) : ?>
                <p class="text-body-secondary small">No links yet.</p>
                <?php endif; ?>

            <details>
                <summary class="btn btn-sm btn-outline-success w-100">Add a link</summary>
                <div class="p-2 mt-2 border rounded">
                    <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>"
                          hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-links-section" hx-swap="outerHTML">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_link">
                        <select name="link_type_id" class="form-select form-select-sm mb-1" required aria-label="Link type">
                            <option value="">-- Select Type --</option>
                            <?php foreach ($linkTypes as $lt) : ?>
                                <option value="<?= $lt['id'] ?>"><?= htmlspecialchars($lt['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="url" class="form-control form-control-sm mb-1" placeholder="https://... or \\server\path" required aria-label="Link URL">
                        <input type="text" name="description" class="form-control form-control-sm mb-1" placeholder="Description (optional)" aria-label="Link description">
                        <button type="submit" class="btn btn-sm btn-success w-100">Add Link</button>
                    </form>
                </div>
            </details>
            </div><!-- /#course-links-section -->
            <?php if ($isHtmxPost && $htmxSwapTarget === 'links') {
                exit;
            } ?>

            <!-- Related Courses -->
            <?php if ($isHtmxPost && $htmxSwapTarget === 'related') {
                ob_end_clean();
                htmxAnnounce($noteMessage ?: 'Related courses updated.');
            } ?>
            <?php
            // Group related courses into display headings: a directional type
            // splits into a forward (outgoing, owned/removable) heading and an
            // inverse (incoming, read-only) heading; a symmetric type collapses
            // into one heading, removable from either side.
            $relGroups = [];
            foreach ($relatedCourses as $rc) {
                if ($rc['directionality'] === 'symmetric') {
                    $gKey = 'sym-' . $rc['relationship_type_id'];
                    $gLabel = $rc['type_name'];
                    $gRemovable = true;
                } elseif ($rc['direction'] === 'outgoing') {
                    $gKey = 'out-' . $rc['relationship_type_id'];
                    $gLabel = $rc['type_name'];
                    $gRemovable = true;
                } else {
                    $gKey = 'in-' . $rc['relationship_type_id'];
                    $gLabel = ($rc['inverse_name'] ?? '') !== '' ? $rc['inverse_name'] : $rc['type_name'] . ' (incoming)';
                    $gRemovable = false;
                }
                if (!isset($relGroups[$gKey])) {
                    $relGroups[$gKey] = ['label' => $gLabel, 'removable' => $gRemovable, 'type_id' => (int)$rc['relationship_type_id'], 'items' => [], 'seen' => []];
                }
                // Dedupe within a heading by the other course. Canonicalization
                // normally guarantees one symmetric row per pair, but a type
                // flipped directional->symmetric while reciprocal edges already
                // existed could surface both directions — never list a course twice.
                if (isset($relGroups[$gKey]['seen'][$rc['other_course_id']])) {
                    continue;
                }
                $relGroups[$gKey]['seen'][$rc['other_course_id']] = true;
                $relGroups[$gKey]['items'][] = $rc;
            }
            ?>
            <div id="course-related-section" data-pf-anchor="course-related">
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Related Courses<?= docInfoIcon('docs/guides/course-relationships.md', 'About course relationships') ?>
                <?php if (count($relatedCourses) > 0) : ?>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($relatedCourses) ?></span>
                <?php endif; ?>
            </h2>

                <?php if ($noteMessage && $htmxSwapTarget === 'related') : ?>
                <div class="alert alert-<?= htmlspecialchars($noteMessageType ?: 'info') ?> py-1 px-2 small mb-2" role="alert"><?= htmlspecialchars($noteMessage) ?></div>
                <?php endif; ?>

                <?php foreach ($relGroups as $group) : ?>
                <div class="mb-2">
                    <div class="text-body-secondary fw-semibold small"><?= htmlspecialchars($group['label']) ?></div>
                    <?php foreach ($group['items'] as $item) : ?>
                    <div class="d-flex justify-content-between align-items-start p-2 bg-body-secondary rounded mb-1">
                        <div class="text-truncate">
                            <a href="<?= $base ?>/course.php?id=<?= urlencode($item['other_course_id']) ?>" class="text-decoration-none small"><?= htmlspecialchars($item['other_course_title'] ?? $item['other_course_id']) ?></a>
                            <?php if (($item['other_course_status'] ?? '') && $item['other_course_status'] !== 'Active') : ?>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($item['other_course_status']) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($group['removable'] && isAdmin()) : ?>
                        <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="d-inline flex-shrink-0"
                              hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-related-section" hx-swap="outerHTML">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="remove_related">
                            <input type="hidden" name="related_course_id" value="<?= htmlspecialchars($item['other_course_id']) ?>">
                            <input type="hidden" name="relationship_type_id" value="<?= (int)$group['type_id'] ?>">
                            <button type="submit" class="btn btn-sm py-0 px-1 border-0 text-danger" aria-label="Remove relationship"><i class="bi bi-trash"></i></button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>

                <?php if (empty($relatedCourses)) : ?>
                <p class="text-body-secondary small">No related courses yet.</p>
                <?php endif; ?>

                <?php if (isAdmin() && !empty($relationshipTypes) && !empty($relationshipCandidates)) : ?>
                <details>
                    <summary class="btn btn-sm btn-outline-success w-100">Add a related course</summary>
                    <div class="p-2 mt-2 border rounded">
                        <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>"
                              hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-related-section" hx-swap="outerHTML">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="add_related">
                            <label for="add-related-type" class="form-label small mb-1">Relationship</label>
                            <select name="relationship_type_id" id="add-related-type" class="form-select form-select-sm mb-1" required>
                                <?php foreach ($relationshipTypes as $rt) : ?>
                                    <option value="<?= (int)$rt['id'] ?>"><?= htmlspecialchars($rt['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <label for="add-related-course" class="form-label small mb-1">Course</label>
                            <select name="related_course_id" id="add-related-course" class="form-select form-select-sm mb-1" required>
                                <option value="">-- Select Course --</option>
                                <?php foreach ($relationshipCandidates as $cand) : ?>
                                    <option value="<?= htmlspecialchars($cand['course_id']) ?>"><?= htmlspecialchars(($cand['course_name'] ?? $cand['course_id']) . ' (' . $cand['course_id'] . ')') ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-sm btn-success w-100">Add Relationship</button>
                        </form>
                    </div>
                </details>
                <?php endif; ?>
            </div><!-- /#course-related-section -->
            <?php if ($isHtmxPost && $htmxSwapTarget === 'related') {
                exit;
            } ?>

            <!-- History -->
            <?php if ($courseRequestedByPerson || $courseModifiedByPerson || $course['requested'] || $course['effective_date'] || $course['responsibility'] || $course['service_line']) : ?>
            <div data-pf-anchor="course-history">
            <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">History</h2>
                <?php
                $showRequestedCard = $courseRequestedByPerson || !empty($course['requested']);
                $showModifiedCard = $courseModifiedByPerson || !empty($course['modified_at']);
                ?>
                <?php if ($showRequestedCard) : ?>
            <div class="p-2 bg-body-tertiary rounded mb-2">
                <div class="small text-body-secondary text-uppercase fw-semibold mb-1">Requested<?= !empty($course['requested']) ? ' ' . date('M j, Y', strtotime($course['requested'])) : '' ?></div>
                    <?php if ($courseRequestedByPerson && strcasecmp($courseRequestedByPerson['idir'], 'Imported') === 0) : ?>
                    <div class="small text-body-secondary">Imported from legacy system</div>
                    <?php elseif ($courseRequestedByPerson) : ?>
                <div class="d-flex align-items-center gap-2">
                    <a href="<?= $base ?>/person.php?id=<?= urlencode($courseRequestedByPerson['idir']) ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
                        <?php if (!empty($courseRequestedByPerson['profile_image'])) : ?>
                            <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($courseRequestedByPerson['idir']) ?>" alt="" class="rounded-circle" width="36" height="36" style="object-fit: cover;">
                        <?php else : ?>
                            <?= profilePlaceholder(displayName($courseRequestedByPerson), 36) ?>
                        <?php endif; ?>
                    </a>
                    <div style="min-width: 0;">
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($courseRequestedByPerson['idir']) ?>" class="text-decoration-none fw-semibold small d-block text-truncate"><?= htmlspecialchars(displayName($courseRequestedByPerson)) ?></a>
                        <?php if ($courseRequestedByPerson['title']) : ?>
                            <div class="text-body-secondary text-truncate" style="font-size: 0.75rem;"><?= htmlspecialchars($courseRequestedByPerson['title']) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                    <?php endif; ?>
            </div>
                <?php endif; ?>

                <?php if ($showModifiedCard) : ?>
            <div class="p-2 bg-body-tertiary rounded mb-2">
                <div class="small text-body-secondary text-uppercase fw-semibold mb-1">Modified<?= !empty($course['modified_at']) ? ' ' . date('M j, Y', strtotime($course['modified_at'])) : '' ?></div>
                    <?php if ($courseModifiedByPerson) : ?>
                <div class="d-flex align-items-center gap-2">
                    <a href="<?= $base ?>/person.php?id=<?= urlencode($courseModifiedByPerson['idir']) ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
                        <?php if (!empty($courseModifiedByPerson['profile_image'])) : ?>
                            <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($courseModifiedByPerson['idir']) ?>" alt="" class="rounded-circle" width="36" height="36" style="object-fit: cover;">
                        <?php else : ?>
                            <?= profilePlaceholder(displayName($courseModifiedByPerson), 36) ?>
                        <?php endif; ?>
                    </a>
                    <div style="min-width: 0;">
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($courseModifiedByPerson['idir']) ?>" class="text-decoration-none fw-semibold small d-block text-truncate"><?= htmlspecialchars(displayName($courseModifiedByPerson)) ?></a>
                        <?php if ($courseModifiedByPerson['title']) : ?>
                            <div class="text-body-secondary text-truncate" style="font-size: 0.75rem;"><?= htmlspecialchars($courseModifiedByPerson['title']) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                    <?php endif; ?>
            </div>
                <?php endif; ?>
                <?php if ($course['effective_date'] || $course['responsibility'] || $course['service_line']) : ?>
            <div class="p-2 bg-body-secondary rounded small">
                    <?php if ($course['effective_date']) : ?>
                    <div class="d-flex justify-content-between"><span class="text-body-secondary">Effective</span><span><?= htmlspecialchars($course['effective_date']) ?></span></div>
                    <?php endif; ?>
                    <?php if ($course['responsibility']) : ?>
                    <div class="d-flex justify-content-between"><span class="text-body-secondary">Responsibility</span><span><?= htmlspecialchars($course['responsibility']) ?></span></div>
                    <?php endif; ?>
                    <?php if ($course['service_line']) : ?>
                    <div class="d-flex justify-content-between"><span class="text-body-secondary">Service Line</span><span><?= htmlspecialchars($course['service_line']) ?></span></div>
                    <?php endif; ?>
            </div>
                <?php endif; ?>
            </div><!-- /[data-pf-anchor="course-history"] -->
            <?php endif; ?>

        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <div class="d-flex align-items-center mb-3">
                <button class="btn btn-outline-secondary me-3" type="button"
                        data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                        aria-expanded="true" aria-controls="filterSidebar"
                        aria-label="Toggle sidebar">
                    <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                </button>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0">
                        <li class="breadcrumb-item"><a href="<?= $base ?>/courses.php" class="text-decoration-none">Courses</a></li>
                        <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($course['course_short'] ?? $course['course_name']) ?></li>
                    </ol>
                </nav>
            </div>
            <?php if ($noteMessage) : ?>
                <div class="alert alert-<?= htmlspecialchars($noteMessageType ?: 'info') ?> alert-dismissible mb-3" role="alert">
                    <?= htmlspecialchars($noteMessage) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>
            <?php if (!empty($activationConfigErrors)) : ?>
                <div class="alert alert-danger d-flex align-items-start mb-3" role="alert">
                    <i class="bi bi-exclamation-octagon-fill me-2 fs-4 flex-shrink-0" aria-hidden="true"></i>
                    <div>
                        <strong>This active course is misconfigured.</strong>
                        Learners can&rsquo;t enrol until this is fixed
                        &mdash; <a href="<?= $base ?>/course_edit.php?id=<?= urlencode($courseId) ?>" class="alert-link">edit the course</a>.
                        <?php if (count($activationConfigErrors) === 1) : ?>
                            <div class="mt-1"><?= htmlspecialchars($activationConfigErrors[0]) ?></div>
                        <?php else : ?>
                            <ul class="mb-0 mt-1">
                                <?php foreach ($activationConfigErrors as $problem) : ?>
                                    <li><?= htmlspecialchars($problem) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
            <?php $pendingEffective = pendingEffectiveDate($course['effective_date'] ?? ''); ?>
            <?php if ($pendingEffective !== null) : ?>
                <div class="alert alert-warning d-flex align-items-center mb-3" role="alert">
                    <i class="bi bi-calendar-event me-2 fs-5" aria-hidden="true"></i>
                    <div>
                        <strong>Not yet effective.</strong>
                        This course becomes effective on <strong><?= htmlspecialchars($pendingEffective) ?></strong>. It can&rsquo;t be set Active and won&rsquo;t publish to the LearningHUB until then.
                    </div>
                </div>
            <?php endif; ?>
            <div class="mb-2">
                <?php
                $statusBg = match ($course['status'] ?? '') {
                    'Active' => 'success',
                    'Inactive', 'Cancelled' => 'secondary',
                    'Requested' => 'warning',
                    default => 'info',
                };
                ?>
                <span class="badge bg-<?= $statusBg ?>-subtle text-<?= $statusBg ?>-emphasis"><?= htmlspecialchars($course['status'] ?? 'Unknown') ?></span>
            </div>
            <h1 class="h4 mb-2"><?= htmlspecialchars($course['course_name']) ?><?= docInfoIcon('docs/guides/courses.md', 'About courses') ?></h1>
            <?php if ($course['course_short'] && $course['course_short'] !== $course['course_name']) : ?>
                <p class="text-body-secondary mb-2"><?= htmlspecialchars($course['course_short']) ?></p>
            <?php endif; ?>


            <!-- Main tabs -->
            <?php if ($isMainTabHtmx) {
                ob_end_clean();
                $mainTabAnnounce = [
                    'info' => 'Showing the course info tab.',
                    'survey' => 'Showing the survey tab.',
                    'reviews' => 'Showing the reviews tab.',
                    'stats' => 'Showing the front-end stats tab.',
                    'scheduling' => 'Showing the scheduling tab.',
                    'changes' => 'Showing the course changes tab.',
                ];
                htmxAnnounce($mainTabAnnounce[$mainTab] ?? 'Tab updated.');
            } ?>
            <div id="course-main-tabs">
            <ul class="nav nav-tabs mb-3">
                <li class="nav-item">
                    <a id="course-tab-info" class="nav-link <?= $mainTab === 'info' ? 'active' : '' ?>" <?= $mainTab === 'info' ? 'aria-current="page"' : '' ?>
                       href="?id=<?= urlencode($courseId) ?>&tab=info"
                       hx-get="?id=<?= urlencode($courseId) ?>&tab=info" hx-target="#course-main-tabs" hx-swap="outerHTML" hx-push-url="true">Course Info</a>
                </li>
                <?php if ($hasSurvey) : ?>
                <li class="nav-item">
                    <a id="course-tab-survey" class="nav-link <?= $mainTab === 'survey' ? 'active' : '' ?>" <?= $mainTab === 'survey' ? 'aria-current="page"' : '' ?>
                       href="?id=<?= urlencode($courseId) ?>&tab=survey"
                       hx-get="?id=<?= urlencode($courseId) ?>&tab=survey" hx-target="#course-main-tabs" hx-swap="outerHTML" hx-push-url="true">
                        <i class="bi bi-clipboard2-data me-1" aria-hidden="true"></i>Survey
                    </a>
                </li>
                <?php endif; ?>
                <li class="nav-item">
                    <a id="course-tab-reviews" class="nav-link <?= $mainTab === 'reviews' ? 'active' : '' ?>" <?= $mainTab === 'reviews' ? 'aria-current="page"' : '' ?>
                       href="?id=<?= urlencode($courseId) ?>&tab=reviews"
                       hx-get="?id=<?= urlencode($courseId) ?>&tab=reviews" hx-target="#course-main-tabs" hx-swap="outerHTML" hx-push-url="true">
                        <i class="bi bi-journal-check me-1" aria-hidden="true"></i>Reviews
                        <?php if ($hasReviews) : ?>
                        <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill ms-1"><?= count($courseReviews) ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a id="course-tab-stats" class="nav-link <?= $mainTab === 'stats' ? 'active' : '' ?>" <?= $mainTab === 'stats' ? 'aria-current="page"' : '' ?>
                       href="?id=<?= urlencode($courseId) ?>&tab=stats"
                       hx-get="?id=<?= urlencode($courseId) ?>&tab=stats" hx-target="#course-main-tabs" hx-swap="outerHTML" hx-push-url="true">
                        <i class="bi bi-graph-up me-1" aria-hidden="true"></i>Front-end Stats
                    </a>
                </li>
                <?php if ($showSchedulingTab) : ?>
                <li class="nav-item">
                    <a id="course-tab-scheduling" class="nav-link <?= $mainTab === 'scheduling' ? 'active' : '' ?>" <?= $mainTab === 'scheduling' ? 'aria-current="page"' : '' ?>
                       href="?id=<?= urlencode($courseId) ?>&tab=scheduling"
                       hx-get="?id=<?= urlencode($courseId) ?>&tab=scheduling" hx-target="#course-main-tabs" hx-swap="outerHTML" hx-push-url="true">
                        <i class="bi bi-calendar3 me-1" aria-hidden="true"></i>Scheduling
                    </a>
                </li>
                <?php endif; ?>
                <li class="nav-item">
                    <a id="course-tab-changes" class="nav-link <?= $mainTab === 'changes' ? 'active' : '' ?>" <?= $mainTab === 'changes' ? 'aria-current="page"' : '' ?>
                       href="?id=<?= urlencode($courseId) ?>&tab=changes"
                       hx-get="?id=<?= urlencode($courseId) ?>&tab=changes" hx-target="#course-main-tabs" hx-swap="outerHTML" hx-push-url="true">
                        Course Changes
                        <?php if ($hasActiveChanges) : ?>
                            <span class="badge text-bg-warning ms-1"><?= count($activeChanges) ?></span>
                        <?php endif; ?>
                    </a>
                </li>
            </ul>

            <?php if ($mainTab === 'info') : ?>
                <?php
            // "Key Details" — a responsive grid of the course's classification, one card
            // per taxonomy term showing its name AND description (no badges). Blank terms
            // (and the "undefined" completion model) get a warning treatment. Topic and
            // Audience sit at the end; Hosting Platform lives in the sidebar Publishing group.
                ?>
            <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-2 mb-3" data-pf-anchor="course-key-details">

                <!-- Registration Platform -->
                <div class="col">
                    <div class="card h-100 <?= $registrationMissing ? 'border-warning-subtle bg-warning-subtle' : '' ?>">
                        <div class="card-body p-3">
                            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                <span class="d-inline-flex align-items-center gap-2 text-uppercase small fw-semibold <?= $registrationMissing ? 'text-warning-emphasis' : 'text-body-secondary' ?>" style="letter-spacing:.03em;">
                                    <i class="bi bi-hdd-network" aria-hidden="true"></i>Registration
                                </span>
                                <?php if ($registrationMissing) : ?>
                                    <i class="bi bi-exclamation-triangle-fill text-warning-emphasis flex-shrink-0" title="Needs attention" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>
                            <?php if (!$registrationMissing) : ?>
                                <div class="mb-1 d-flex flex-wrap align-items-baseline gap-2">
                                    <a href="<?= $base ?>/courses.php?platforms[]=<?= urlencode($platformDisplay) ?>" class="fw-semibold text-body text-decoration-none"><?= htmlspecialchars($platformDisplay) ?></a>
                                    <?php if ($isPsalsCourse) : ?>
                                        <span class="small text-body-secondary d-inline-flex flex-wrap align-items-baseline gap-1">
                                            <?php if (!empty($course['item_code'])) : ?>
                                                <code class="text-body-emphasis"><?= htmlspecialchars($course['item_code']) ?></code>
                                                <button type="button" class="btn btn-sm btn-link p-0 text-body-secondary copy-btn" data-copy="<?= htmlspecialchars($course['item_code']) ?>" aria-label="Copy item code"><i class="bi bi-clipboard" aria-hidden="true"></i></button>
                                            <?php else : ?>
                                                <span class="text-warning-emphasis">not set</span>
                                            <?php endif; ?>
                                            <span class="ms-2">Course ID</span>
                                            <?php if (!empty($course['elm_course_id'])) : ?>
                                                <code class="text-body-emphasis"><?= htmlspecialchars($course['elm_course_id']) ?></code>
                                                <button type="button" class="btn btn-sm btn-link p-0 text-body-secondary copy-btn" data-copy="<?= htmlspecialchars($course['elm_course_id']) ?>" aria-label="Copy course ID"><i class="bi bi-clipboard" aria-hidden="true"></i></button>
                                            <?php else : ?>
                                                <span class="text-warning-emphasis">not set</span>
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($course['platform_description'])) : ?>
                                    <div class="text-body-secondary small mb-0"><?= htmlspecialchars($course['platform_description']) ?></div>
                                <?php endif; ?>
                            <?php else : ?>
                                <div class="fw-semibold text-warning-emphasis mb-1">Not set</div>
                                <div class="small text-warning-emphasis mb-0">No registration platform recorded.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Delivery Method -->
                <div class="col">
                    <div class="card h-100 <?= $deliveryMissing ? 'border-warning-subtle bg-warning-subtle' : '' ?>">
                        <div class="card-body p-3">
                            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                <span class="d-inline-flex align-items-center gap-2 text-uppercase small fw-semibold <?= $deliveryMissing ? 'text-warning-emphasis' : 'text-body-secondary' ?>" style="letter-spacing:.03em;">
                                    <i class="bi bi-easel" aria-hidden="true"></i>Delivery
                                </span>
                                <?php if ($deliveryMissing) : ?>
                                    <i class="bi bi-exclamation-triangle-fill text-warning-emphasis flex-shrink-0" title="Needs attention" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>
                            <?php if (!$deliveryMissing) : ?>
                                <div class="fw-semibold mb-1"><a href="<?= $base ?>/courses.php?delivery[]=<?= urlencode($course['delivery_method_name']) ?>" class="text-body text-decoration-none"><?= htmlspecialchars($course['delivery_method_name']) ?></a></div>
                                <?php if (!empty($course['delivery_method_description'])) : ?>
                                    <div class="text-body-secondary small mb-0"><?= htmlspecialchars($course['delivery_method_description']) ?></div>
                                <?php endif; ?>
                            <?php else : ?>
                                <div class="fw-semibold text-warning-emphasis mb-1">Not set</div>
                                <div class="small text-warning-emphasis mb-0">No delivery method recorded.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Completion Model -->
                <div class="col">
                    <div class="card h-100 <?= $completionUndefined ? 'border-warning-subtle bg-warning-subtle' : '' ?>">
                        <div class="card-body p-3">
                            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                <span class="d-inline-flex align-items-center gap-2 text-uppercase small fw-semibold <?= $completionUndefined ? 'text-warning-emphasis' : 'text-body-secondary' ?>" style="letter-spacing:.03em;">
                                    <i class="bi bi-mortarboard" aria-hidden="true"></i>Completion<?= docInfoIcon('docs/guides/completion-models.md', 'About completion models') ?>
                                </span>
                                <?php if ($completionUndefined) : ?>
                                    <i class="bi bi-exclamation-triangle-fill text-warning-emphasis flex-shrink-0" title="Needs attention" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>
                            <?php if ($courseModel) : ?>
                                <div class="fw-semibold mb-1 <?= $completionUndefined ? 'text-warning-emphasis' : '' ?>"><?= htmlspecialchars($courseModel['name']) ?></div>
                                <?php if (!empty($courseModel['description'])) : ?>
                                    <div class="small mb-0 <?= $completionUndefined ? 'text-warning-emphasis' : 'text-body-secondary' ?>"><?= htmlspecialchars($courseModel['description']) ?></div>
                                <?php endif; ?>
                            <?php else : ?>
                                <div class="fw-semibold text-warning-emphasis mb-1">Not set</div>
                                <div class="small text-warning-emphasis mb-0">No completion model recorded.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Course Technologies -->
                <div class="col">
                    <div class="card h-100 <?= $technologiesMissing ? 'border-warning-subtle bg-warning-subtle' : '' ?>">
                        <div class="card-body p-3">
                            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                <span class="d-inline-flex align-items-center gap-2 text-uppercase small fw-semibold <?= $technologiesMissing ? 'text-warning-emphasis' : 'text-body-secondary' ?>" style="letter-spacing:.03em;">
                                    <i class="bi bi-tools" aria-hidden="true"></i>Technologies
                                </span>
                                <?php if ($technologiesMissing) : ?>
                                    <i class="bi bi-exclamation-triangle-fill text-warning-emphasis flex-shrink-0" title="Needs attention" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>
                            <?php if (!$technologiesEmpty) : ?>
                                <?php $lastTechKey = array_key_last($courseTechnologies); ?>
                                <?php foreach ($courseTechnologies as $techKey => $tech) : ?>
                                    <div class="<?= $techKey === $lastTechKey ? 'mb-0' : 'mb-2' ?>">
                                        <div class="fw-semibold"><?= htmlspecialchars($tech['name']) ?></div>
                                        <?php if (!empty($tech['description'])) : ?>
                                            <div class="text-body-secondary small"><?= htmlspecialchars($tech['description']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php elseif ($technologiesMissing) : ?>
                                <div class="fw-semibold text-warning-emphasis mb-1">Not set</div>
                                <div class="small text-warning-emphasis mb-0">No course technologies recorded.</div>
                            <?php else : ?>
                                <div class="fw-semibold text-body-tertiary mb-1">&mdash;</div>
                                <div class="small text-body-secondary mb-0">Not typically used for classroom delivery.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Topic -->
                <div class="col">
                    <div class="card h-100 <?= $topicMissing ? 'border-warning-subtle bg-warning-subtle' : '' ?>">
                        <div class="card-body p-3">
                            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                <span class="d-inline-flex align-items-center gap-2 text-uppercase small fw-semibold <?= $topicMissing ? 'text-warning-emphasis' : 'text-body-secondary' ?>" style="letter-spacing:.03em;">
                                    <i class="bi bi-bookmark" aria-hidden="true"></i>Topic
                                </span>
                                <?php if ($topicMissing) : ?>
                                    <i class="bi bi-exclamation-triangle-fill text-warning-emphasis flex-shrink-0" title="Needs attention" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>
                            <?php if (!$topicMissing) : ?>
                                <div class="fw-semibold mb-1"><a href="<?= $base ?>/courses.php?topics[]=<?= urlencode($course['topic']) ?>" class="text-body text-decoration-none"><?= htmlspecialchars($course['topic']) ?></a></div>
                                <?php if (!empty($course['topic_description'])) : ?>
                                    <div class="text-body-secondary small mb-0"><?= htmlspecialchars($course['topic_description']) ?></div>
                                <?php endif; ?>
                            <?php else : ?>
                                <div class="fw-semibold text-warning-emphasis mb-1">Not set</div>
                                <div class="small text-warning-emphasis mb-0">No topic recorded.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Audience -->
                <div class="col">
                    <div class="card h-100 <?= $audienceMissing ? 'border-warning-subtle bg-warning-subtle' : '' ?>">
                        <div class="card-body p-3">
                            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                <span class="d-inline-flex align-items-center gap-2 text-uppercase small fw-semibold <?= $audienceMissing ? 'text-warning-emphasis' : 'text-body-secondary' ?>" style="letter-spacing:.03em;">
                                    <i class="bi bi-people" aria-hidden="true"></i>Audience
                                </span>
                                <?php if ($audienceMissing) : ?>
                                    <i class="bi bi-exclamation-triangle-fill text-warning-emphasis flex-shrink-0" title="Needs attention" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>
                            <?php if (!$audienceMissing) : ?>
                                <div class="fw-semibold mb-1"><a href="<?= $base ?>/courses.php?audiences[]=<?= urlencode($course['audience']) ?>" class="text-body text-decoration-none"><?= htmlspecialchars($course['audience']) ?></a></div>
                                <?php if (!empty($course['audience_description'])) : ?>
                                    <div class="text-body-secondary small mb-0"><?= htmlspecialchars($course['audience_description']) ?></div>
                                <?php endif; ?>
                            <?php else : ?>
                                <div class="fw-semibold text-warning-emphasis mb-1">Not set</div>
                                <div class="small text-warning-emphasis mb-0">No audience recorded.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

            </div>

            <div class="row">
            <div class="col-md-8">


                    <!-- Description -->
                    <?php if ($course['course_description']) : ?>
                    <div class="card mb-3">
                        <div class="card-header"><h2 class="h6 mb-0">Description</h2></div>
                        <div class="card-body" style="font-size: 1.05rem; line-height: 1.7;"><?= $parsedown->text($course['course_description']) ?></div>
                    </div>
                    <?php endif; ?>

                    <!-- Abstract -->
                    <?php if ($course['course_abstract'] && $course['course_abstract'] !== $course['course_description']) : ?>
                    <div class="card mb-3">
                        <div class="card-header"><h2 class="h6 mb-0">Abstract</h2></div>
                        <div class="card-body" data-show>
                                <?= $parsedown->text($course['course_abstract']) ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Learning Outcomes -->
                    <?php if ($isHtmxPost && $htmxSwapTarget === 'outcomes') {
                        ob_end_clean();
                        htmxAnnounce($noteMessage ?: 'Learning outcomes updated.');
                    } ?>
                    <div id="course-outcomes-section" data-pf-anchor="course-outcomes">
                    <?php if (!empty($courseOutcomes) || isAdmin()) : ?>
                    <div class="card mb-3">
                        <div class="card-header"><h2 class="h6 mb-0">Learning Outcomes
                            <?php if (count($courseOutcomes) > 0) : ?>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($courseOutcomes) ?></span>
                            <?php endif; ?>
                        </h2></div>
                        <div class="card-body">
                            <?php if ($noteMessage && $htmxSwapTarget === 'outcomes') : ?>
                                <div class="alert alert-<?= htmlspecialchars($noteMessageType ?: 'info') ?> py-1 px-2 small mb-2" role="alert"><?= htmlspecialchars($noteMessage) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($courseOutcomes)) : ?>
                            <ul class="mb-0 ps-3">
                                <?php foreach ($courseOutcomes as $outcome) : ?>
                                <li class="mb-1">
                                    <?= htmlspecialchars($outcome['name']) ?>
                                    <?php if (isAdmin()) : ?>
                                    <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="d-inline"
                                          hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-outcomes-section" hx-swap="outerHTML">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="remove_outcome">
                                        <input type="hidden" name="outcome_id" value="<?= (int)$outcome['id'] ?>">
                                        <button type="submit" class="btn btn-sm py-0 px-1 border-0 text-danger" aria-label="Remove outcome: <?= htmlspecialchars($outcome['name'], ENT_QUOTES) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
                                    </form>
                                    <?php endif; ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php else : ?>
                            <p class="text-body-secondary small mb-0">No learning outcomes recorded yet.</p>
                            <?php endif; ?>

                            <?php if (isAdmin()) : ?>
                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="mt-3"
                                  hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-outcomes-section" hx-swap="outerHTML">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="add_outcome">
                                <outcome-picker class="d-block" data-placeholder="Type to search or create an outcome…">
                                    <label class="form-label small mb-1" for="outcome-picker-select">Add an outcome</label>
                                    <div class="input-group input-group-sm">
                                        <select name="outcome_id" id="outcome-picker-select" class="form-select">
                                            <option value="">Choose an existing outcome…</option>
                                            <?php foreach ($allLearningOutcomes as $lo) : ?>
                                                <option value="<?= (int)$lo['id'] ?>"><?= htmlspecialchars($lo['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-outline-success" data-op-add>Add</button>
                                    </div>
                                    <details class="mt-2" data-op-new>
                                        <summary class="small text-body-secondary">New outcome (becomes available to all courses)</summary>
                                        <div class="input-group input-group-sm mt-1">
                                            <input type="text" class="form-control" name="outcome_new" maxlength="500" autocomplete="off"
                                                   aria-label="New outcome text" placeholder="e.g. Recognize key risk areas where fraud can occur">
                                            <button type="submit" class="btn btn-outline-success">Create &amp; add</button>
                                        </div>
                                    </details>
                                </outcome-picker>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    </div><!-- /#course-outcomes-section -->
                    <?php if ($isHtmxPost && $htmxSwapTarget === 'outcomes') {
                        exit;
                    } ?>

                    <!-- Prerequisites -->
                    <?php if ($course['prerequisites']) : ?>
                    <div class="card mb-3 border-warning-subtle">
                        <div class="card-header bg-warning-subtle"><h2 class="h6 mb-0"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Prerequisites</h2></div>
                        <div class="card-body"><?= htmlspecialchars($course['prerequisites']) ?></div>
                    </div>
                    <?php endif; ?>

                    <!-- Pre-work / Post-work: material links (courses.pre_work/post_work),
                         stored as URLs. Only real links render — imported junk is skipped. -->
                    <?php
                    $preWorkUrl  = isSafeExternalUrl(trim((string)($course['pre_work']  ?? ''))) ? trim((string)$course['pre_work'])  : '';
                    $postWorkUrl = isSafeExternalUrl(trim((string)($course['post_work'] ?? ''))) ? trim((string)$course['post_work']) : '';
                    ?>
                    <?php if ($preWorkUrl || $postWorkUrl) : ?>
                    <div class="card mb-3">
                        <div class="card-header"><h2 class="h6 mb-0">Pre-work</h2></div>
                        <div class="card-body d-flex flex-wrap gap-2">
                            <?php if ($preWorkUrl) : ?>
                            <a href="<?= htmlspecialchars($preWorkUrl) ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm">
                                <i class="bi bi-journal-arrow-up me-1" aria-hidden="true"></i>Pre-work
                            </a>
                            <?php endif; ?>
                            <?php if ($postWorkUrl) : ?>
                            <a href="<?= htmlspecialchars($postWorkUrl) ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm">
                                <i class="bi bi-journal-check me-1" aria-hidden="true"></i>Post-work
                            </a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Keywords -->
                    <?php if ($course['keywords']) : ?>
                    <div class="card mb-3">
                        <div class="card-header"><h2 class="h6 mb-0">Keywords</h2></div>
                        <div class="card-body">
                            <?php foreach (preg_split('/[,;]+/', $course['keywords']) as $keyword) : ?>
                                <?php
                                $keyword = trim($keyword);
                                if (!$keyword) {
                                    continue;
                                }
                                ?>
                                <a href="<?= $base ?>/courses.php?search=<?= urlencode($keyword) ?>" class="badge bg-secondary-subtle text-secondary-emphasis text-decoration-none me-1 mb-1"><?= htmlspecialchars($keyword) ?></a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="col-md-4">
                    
                    <?php if ($isHtmxPost && $htmxSwapTarget === 'notes') {
                        ob_end_clean();
                    } ?>
                    
                    <!-- Request Notes -->
                    <?php if ($course['course_notes']) : ?>
                        <div class="card mb-3">
                            <div class="card-header">
                                <h2 class="h6 mb-0">Request Notes</h2>
                                <div class="text-body-secondary small">Notes from initial submission.</div>
                            </div>
                            <div class="card-body small">
                                <div id="request-notes" data-show>
                                    <?= $parsedown->text($course['course_notes']) ?>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                    
                    <!-- Notes -->
                    <div class="card mb-3" id="course-notes-section">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h2 class="h6 mb-0">Notes
                                <?php if (count($courseNotes) > 0) : ?>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($courseNotes) ?></span>
                                <?php endif; ?>
                            </h2>
                        </div>
                        <div class="card-body">
                            <?php if ($noteMessage && $htmxSwapTarget === 'notes') : ?>
                                <div class="alert alert-<?= htmlspecialchars($noteMessageType) ?> py-2 small" role="alert">
                                    <?= htmlspecialchars($noteMessage) ?>
                                </div>
                            <?php endif; ?>

                            <details class="mb-3">
                                <summary class="btn btn-sm btn-outline-success">Add a note</summary>
                                <div class="p-2 mt-2 border rounded">
                                    <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>"
                                          hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-notes-section" hx-swap="outerHTML">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="add_note">
                                        <div class="mb-2">
                                            <textarea name="note" class="form-control form-control-sm" rows="3" placeholder="Write a note..." aria-label="Course note" data-easymde data-easymde-min-height="100px"></textarea>
                                        </div>
                                        <button type="submit" class="btn btn-sm btn-success">Add Note</button>
                                    </form>
                                </div>
                            </details>

                            <?php foreach ($courseNotes as $note) :
                                $authorDisplay = '';
                                if ($note['preferred_name'] && $note['last_name']) {
                                    $authorDisplay = $note['preferred_name'] . ' ' . $note['last_name'];
                                } elseif ($note['author_name']) {
                                    $authorDisplay = $note['author_name'];
                                } else {
                                    $authorDisplay = $note['created_by'] ?: 'Unknown';
                                }
                                $isOwner = ($note['created_by'] === getAuthenticatedUser());
                                $editId = 'edit-note-' . $note['id'];
                                ?>
                                <div class="mb-2 p-2 bg-body-secondary rounded small">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <strong><?= htmlspecialchars($authorDisplay) ?></strong>
                                        <div class="d-flex gap-1">
                                            <span class="text-body-tertiary" style="font-size: 0.75rem;">
                                                <?= date('M j, Y g:ia', strtotime($note['created_at'])) ?>
                                                <?= $note['updated_at'] ? ' (edited)' : '' ?>
                                            </span>
                                            <?php if ($isOwner || isAdmin()) : ?>
                                                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 border-0"
                                                        onclick="document.getElementById('<?= $editId ?>').classList.toggle('d-none')"
                                                        aria-label="Edit note"><i class="bi bi-pencil"></i></button>
                                                <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" class="d-inline"
                                                      hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-notes-section" hx-swap="outerHTML">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete_note">
                                                    <input type="hidden" name="note_id" value="<?= $note['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0"
                                                            aria-label="Delete note"><i class="bi bi-trash"></i></button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="text-body-secondary"><?= $parsedown->text($note['note']) ?></div>

                                    <?php if ($isOwner || isAdmin()) : ?>
                                        <div id="<?= $editId ?>" class="d-none mt-2">
                                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>"
                                                  hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>" hx-target="#course-notes-section" hx-swap="outerHTML">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="edit_note">
                                                <input type="hidden" name="note_id" value="<?= $note['id'] ?>">
                                                <textarea name="note" class="form-control form-control-sm mb-1" rows="2" aria-label="Edit course note" data-easymde data-easymde-min-height="100px"><?= htmlspecialchars($note['note']) ?></textarea>
                                                <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>

                            <?php if (empty($courseNotes)) : ?>
                                <p class="text-body-secondary small mb-0">No notes yet.</p>
                            <?php endif; ?>
                        </div>
                    </div><!-- /#course-notes-section -->
                    <?php if ($isHtmxPost && $htmxSwapTarget === 'notes') {
                        exit;
                    } ?>
                </div>
            </div>

            <!-- Classes (only for delivery methods with scheduled sessions) -->
                <?php if ($isHtmxRequest) {
                    ob_end_clean();
                    $clTabAnnounce = [
                        'upcoming' => 'Showing upcoming classes.',
                        'past' => 'Showing past classes.',
                        'calendar' => 'Showing the classes calendar.',
                    ];
                    htmxAnnounce($clTabAnnounce[$courseClassTab] ?? 'Classes updated.');
                } ?>
            <div id="course-classes-tabs">
                <?php if ($totalClasses > 0 && $hasCalendarDelivery) : ?>
            <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h2 class="h5 mb-0">Classes <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= $totalClasses ?></span></h2>
                </div>

                <ul class="nav nav-tabs mb-3">
                    <li class="nav-item"><a id="cl-tab-upcoming" class="nav-link <?= $courseClassTab === 'upcoming' ? 'active' : '' ?>" <?= $courseClassTab === 'upcoming' ? 'aria-current="page"' : '' ?> href="?id=<?= urlencode($courseId) ?>&cl_tab=upcoming" hx-get="?id=<?= urlencode($courseId) ?>&cl_tab=upcoming" hx-target="#course-classes-tabs" hx-swap="outerHTML" hx-push-url="true">Upcoming (<?= count($courseUpcoming) ?>)</a></li>
                    <li class="nav-item"><a id="cl-tab-past" class="nav-link <?= $courseClassTab === 'past' ? 'active' : '' ?>" <?= $courseClassTab === 'past' ? 'aria-current="page"' : '' ?> href="?id=<?= urlencode($courseId) ?>&cl_tab=past" hx-get="?id=<?= urlencode($courseId) ?>&cl_tab=past" hx-target="#course-classes-tabs" hx-swap="outerHTML" hx-push-url="true">Past (<?= count($coursePast) ?>)</a></li>
                    <li class="nav-item"><a id="cl-tab-calendar" class="nav-link <?= $courseClassTab === 'calendar' ? 'active' : '' ?>" <?= $courseClassTab === 'calendar' ? 'aria-current="page"' : '' ?> href="?id=<?= urlencode($courseId) ?>&cl_tab=calendar" hx-get="?id=<?= urlencode($courseId) ?>&cl_tab=calendar" hx-target="#course-classes-tabs" hx-swap="outerHTML" hx-push-url="true">Calendar</a></li>
                </ul>

                    <?php if ($courseClassTab === 'calendar') :
                        $cpM = $courseCalMonth - 1;
                        $cpY = $courseCalYear;
                        if ($cpM < 1) {
                            $cpM = 12;
                            $cpY--;
                        }
                        $cnM = $courseCalMonth + 1;
                        $cnY = $courseCalYear;
                        if ($cnM > 12) {
                            $cnM = 1;
                            $cnY++;
                        }
                        $cFirstDow = (int)date('w', mktime(0, 0, 0, $courseCalMonth, 1, $courseCalYear));
                        $cDaysInMonth = (int)date('t', mktime(0, 0, 0, $courseCalMonth, 1, $courseCalYear));
                        $cTodayDay = (date('n') == $courseCalMonth && date('Y') == $courseCalYear) ? (int)date('j') : 0;
                        ?>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <a id="cl-cal-prev" href="?id=<?= urlencode($courseId) ?>&cl_tab=calendar&cl_month=<?= $cpM ?>&cl_year=<?= $cpY ?>" class="btn btn-sm btn-outline-secondary" aria-label="Previous month" hx-get="?id=<?= urlencode($courseId) ?>&cl_tab=calendar&cl_month=<?= $cpM ?>&cl_year=<?= $cpY ?>" hx-target="#course-classes-tabs" hx-swap="outerHTML" hx-push-url="true"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
                    <h3 class="h5 mb-0"><?= date('F Y', mktime(0, 0, 0, $courseCalMonth, 1, $courseCalYear)) ?></h3>
                    <a id="cl-cal-next" href="?id=<?= urlencode($courseId) ?>&cl_tab=calendar&cl_month=<?= $cnM ?>&cl_year=<?= $cnY ?>" class="btn btn-sm btn-outline-secondary" aria-label="Next month" hx-get="?id=<?= urlencode($courseId) ?>&cl_tab=calendar&cl_month=<?= $cnM ?>&cl_year=<?= $cnY ?>" hx-target="#course-classes-tabs" hx-swap="outerHTML" hx-push-url="true"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered mb-0" style="table-layout: fixed;">
                        <thead><tr><?php foreach (['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $dn) :
                            ?><th scope="col" class="text-center small text-body-secondary p-2"><?= $dn ?></th><?php
                                   endforeach; ?></tr></thead>
                        <tbody>
                        <?php $cDay = 1;
                        $cStarted = false;
                        for ($cW = 0; $cW < 6 && $cDay <= $cDaysInMonth; $cW++) :
                            ?><tr>
                            <?php for ($cDow = 0; $cDow < 7; $cDow++) :
                                if (!$cStarted && $cDow < $cFirstDow) :
                                    ?><td class="bg-body-tertiary p-1" style="height: 90px;"></td><?php continue;
                                endif;
                                $cStarted = true;
                                if ($cDay > $cDaysInMonth) :
                                    ?><td class="bg-body-tertiary p-1"></td><?php continue;
                                endif;
                                $cIsToday = $cDay === $cTodayDay;
                                $cDayCls = $courseCalClasses[$cDay] ?? []; ?>
                            <td class="p-1 align-top <?= $cIsToday ? 'bg-primary-subtle' : '' ?>" style="height: 90px;">
                                <div class="d-flex justify-content-between"><span class="small fw-semibold <?= $cIsToday ? 'text-primary-emphasis' : 'text-body-secondary' ?>"><?= $cDay ?></span><?php if (count($cDayCls)) :
                                    ?><span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill" style="font-size: 0.6rem;"><?= count($cDayCls) ?></span><?php
                                                                                                           endif; ?></div>
                                <?php foreach (array_slice($cDayCls, 0, 2) as $cc) :
                                    $ccS = match ($cc['status'] ?? '') {
                                        'Active' => 'success', 'Cancelled','Inactive' => 'danger', 'Closed' => 'secondary', default => 'warning'
                                    }; ?>
                                <a href="<?= $base ?>/class.php?id=<?= urlencode($cc['class_id']) ?>" class="d-block text-decoration-none mb-1 rounded px-1 bg-<?= $ccS ?>-subtle text-<?= $ccS ?>-emphasis" style="font-size: 0.65rem; overflow: hidden; white-space: nowrap; text-overflow: ellipsis;" title="<?= htmlspecialchars(classLocation($cc)) ?>"><?= htmlspecialchars(classLocation($cc)) ?></a>
                                <?php endforeach; ?>
                                <?php if (count($cDayCls) > 2) :
                                    ?><span class="small text-body-secondary" style="font-size: 0.6rem;">+<?= count($cDayCls) - 2 ?></span><?php
                                endif; ?>
                            </td>
                                <?php $cDay++; ?>
                            <?php endfor; ?></tr>
                        <?php endfor; ?>
                        </tbody>
                    </table>
                </div>

                    <?php else :
                        $displayList = $courseClassTab === 'past' ? $coursePast : $courseUpcoming;
                        ?>
                        <?php if (!empty($displayList)) : ?>
                <div class="card">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Date</th>
                                        <th scope="col">Location</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Facilitator</th>
                                        <th scope="col">Enrolled</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($displayList as $class) :
                                        $classStatusBg = match ($class['status'] ?? '') {
                                            'Active' => 'success', 'Cancelled' => 'danger', 'Closed','Completed' => 'secondary', default => 'warning'
                                        };
                                        // Resolve facilitator names
                                        $facilLinks = [];
    if (!empty($class['facilitating'])) {
        $facilIdirs = array_filter(preg_split('/[\s,]+/', trim($class['facilitating'])));
        foreach ($facilIdirs as $fi) {
            $fpRow = $db->prepare("SELECT idir, name, preferred_name, last_name FROM people WHERE idir = ?");
            $fpRow->execute([$fi]);
            $fpData = $fpRow->fetch(PDO::FETCH_ASSOC);
            $name = $fpData ? displayName($fpData, 'short') : $fi;
            $idir = $fpData['idir'] ?? $fi;
            $facilLinks[] = '<a href="' . $base . '/person.php?id=' . urlencode($idir) . '" class="text-decoration-none">' . htmlspecialchars($name) . '</a>';
        }
    }
    ?>
                                    <tr>
                                        <td class="text-nowrap">
                                            <a href="<?= $base ?>/class.php?id=<?= urlencode($class['class_id']) ?>" class="text-decoration-none">
                                            <?php if ($class['start_date']) : ?>
                                                <?= date('M j, Y', strtotime($class['start_date'])) ?>
                                            <?php else : ?>
                                                <span class="text-warning">TBD</span>
                                            <?php endif; ?>
                                            </a>
                                        </td>
                                        <td><?= htmlspecialchars(classLocation($class)) ?></td>
                                        <td><span class="badge bg-<?= $classStatusBg ?>-subtle text-<?= $classStatusBg ?>-emphasis"><?= htmlspecialchars($class['status'] ?? 'N/A') ?></span></td>
                                        <td class="small"><?= !empty($facilLinks) ? implode(', ', $facilLinks) : '—' ?></td>
                                        <td>
                                            <?= (int)($class['enrolled'] ?? 0) ?>/<?= (int)($class['max_enroll'] ?? 0) ?: '?' ?>
                                            <?php if (($class['waitlisted'] ?? 0) > 0) : ?>
                                                <small class="text-warning ms-1"><?= (int)$class['waitlisted'] ?> wait</small>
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
                <p class="text-body-secondary">No <?= $courseClassTab ?> classes.</p>
                        <?php endif; ?>
                    <?php endif; ?>
            </div>
                <?php endif; ?>
            </div><!-- /#course-classes-tabs -->
                <?php if ($isHtmxRequest) {
                    exit;
                } ?>

            <?php endif; ?>
            <?php // end of info tab ?>

            <?php if ($mainTab === 'survey' && $hasSurvey) : ?>
                <?php
            // Load survey data inline (any sync flash renders in the page-top alert)
                $svDb = getSurveysDb();
                $svSurvey = $svDb->prepare("SELECT * FROM surveys WHERE id = ?");
                $svSurvey->execute([$surveyLink['id']]);
                $svSurvey = $svSurvey->fetch();

                if ($svSurvey) :
                    $svQuestions = json_decode($svSurvey['questions_json'] ?? '[]', true) ?: [];

                    // Filters
                    $svClass = trim($_GET['sv_class'] ?? '');
                    $svStart = trim($_GET['sv_start'] ?? '');
                    $svEnd = trim($_GET['sv_end'] ?? '');

                    $svWhere = ['survey_id = ?'];
                    $svParams = [$surveyLink['id']];
                    if ($svClass) {
                        $svWhere[] = 'class_code = ?';
                        $svParams[] = $svClass;
                    }
                    if ($svStart) {
                        $svWhere[] = 'submitted_at >= ?';
                        $svParams[] = $svStart;
                    }
                    if ($svEnd) {
                        $svWhere[] = 'submitted_at <= ?';
                        $svParams[] = $svEnd . ' 23:59:59';
                    }

                    $svStmt = $svDb->prepare("SELECT response_json, class_code, submitted_at FROM responses WHERE " . implode(' AND ', $svWhere) . " ORDER BY submitted_at DESC");
                    $svStmt->execute($svParams);
                    $svResponses = $svStmt->fetchAll();

                    $svClassCodes = $svDb->prepare("SELECT DISTINCT class_code FROM responses WHERE survey_id = ? AND class_code IS NOT NULL AND class_code != '' ORDER BY class_code");
                    $svClassCodes->execute([$surveyLink['id']]);
                    $svClassCodes = $svClassCodes->fetchAll(PDO::FETCH_COLUMN);

                    // Compile
                    $svCompiled = [];
                    foreach ($svResponses as $row) {
                        $data = json_decode($row['response_json'], true);
                        if (!$data) {
                            continue;
                        }
                        foreach ($svQuestions as $key => $q) {
                            $value = $data[$key] ?? null;
                            if ($value === null || $value === '') {
                                continue;
                            }
                            if (!isset($svCompiled[$key])) {
                                $svCompiled[$key] = ['total' => 0, 'values' => []];
                            }
                            $svCompiled[$key]['total']++;
                            if ($q['inputType'] === 'text') {
                                $svCompiled[$key]['values'][] = $value;
                            } else {
                                $svCompiled[$key]['values'][$value] = ($svCompiled[$key]['values'][$value] ?? 0) + 1;
                            }
                        }
                    }

                    $svChartColors = ['#0d6efd', '#6610f2', '#6f42c1', '#d63384', '#dc3545', '#fd7e14', '#ffc107', '#198754', '#20c997', '#0dcaf0'];
                    ?>
                <div class="row">
                    <!-- Report content -->
                    <div class="col-md-9">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h2 class="h5 mb-0"><?= htmlspecialchars($svSurvey['name'] ?: 'Survey Report') ?></h2>
                            <span class="badge bg-primary-subtle text-primary-emphasis fs-6"><?= count($svResponses) ?> responses</span>
                        </div>

                        <?php if (empty($svResponses)) : ?>
                            <div class="card">
                                <div class="card-body text-center py-5 text-body-secondary">
                                    <i class="bi bi-clipboard-data fs-1 d-block mb-3" aria-hidden="true"></i>
                                    <p>No responses found<?= $svClass || $svStart || $svEnd ? ' for the selected filters' : '' ?>.</p>
                                </div>
                            </div>
                        <?php else : ?>
                            <?php
                            $svSkipKeys = ['courseCode', 'classCode'];
                            foreach ($svQuestions as $key => $q) :
                                if (!isset($svCompiled[$key]) || in_array($key, $svSkipKeys)) {
                                    continue;
                                }
                                $data = $svCompiled[$key];
                                ?>
                                <?php if ($q['inputType'] === 'text') : ?>
                                <div class="card mb-3">
                                    <div class="card-header">
                                        <h3 class="h6 mb-0"><?= htmlspecialchars($q['label']) ?></h3>
                                        <span class="small text-body-secondary"><?= $data['total'] ?> responses</span>
                                    </div>
                                    <div class="card-body">
                                        <details>
                                            <summary class="small fw-semibold mb-2" style="cursor: pointer;">Show all responses</summary>
                                            <ul class="list-group list-group-flush small">
                                                <?php foreach ($data['values'] as $text) : ?>
                                                <li class="list-group-item"><?= htmlspecialchars($text) ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </details>
                                    </div>
                                </div>
                                <?php else : ?>
                                <div class="card mb-3">
                                    <div class="card-header">
                                        <h3 class="h6 mb-0"><?= htmlspecialchars($q['label']) ?></h3>
                                        <span class="small text-body-secondary"><?= $data['total'] ?> responses</span>
                                    </div>
                                    <div class="card-body">
                                        <div class="row">
                                            <div class="col-md-5">
                                                <canvas
                                                    id="sv-chart-<?= htmlspecialchars($key) ?>"
                                                    style="max-height: 200px;"
                                                    aria-hidden="true"
                                                ></canvas>
                                            </div>
                                            <div class="col-md-7">
                                                <?php
                                                $svChartColorIndex = 0;
                                                $options = $q['values'] ?? [];
                                                foreach ($options as $optKey => $optLabel) :
                                                    $count = $data['values'][$optKey] ?? 0;
                                                    $pct = $data['total'] > 0 ? round(($count / $data['total']) * 100) : 0;
                                                    ?>
                                                    <div class="mb-2">
                                                        <div class="d-flex justify-content-between small">
                                                            <span><?= htmlspecialchars($optLabel) ?></span>
                                                            <span class="text-body-secondary"><?= $count ?> (<?= $pct ?>%)</span>
                                                        </div>
                                                        <div class="progress" style="height: 6px;">
                                                            <div class="progress-bar" style="width: <?= $pct ?>%; --bs-progress-bar-bg:<?= $svChartColors[$svChartColorIndex] ?>"></div>
                                                        </div>
                                                    </div>
                                                
                                                    <?php
                                                        // Increment color index, and loop back to the start once we reach the end
                                                        $svChartColorIndex + 1 < count($svChartColors) ? $svChartColorIndex++ : $svChartColorIndex = 0;
                                                    ?>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <!-- Filters sidebar (right) -->
                    <div class="col-md-3">
                        <div class="card mb-3">
                            <div class="card-header">
                                <h3 class="h6 mb-0">Filters</h3>
                            </div>
                            <div class="card-body">
                                <form method="get">
                                    <input type="hidden" name="id" value="<?= urlencode($courseId) ?>">
                                    <input type="hidden" name="tab" value="survey">

                                        <?php if (!empty($svClassCodes)) : ?>
                                    <div class="mb-3">
                                        <label class="form-label small fw-semibold">Class</label>
                                        <div class="form-check">
                                            <input class="form-check-input" type="radio" name="sv_class" value="" id="sv-class-all" <?= !$svClass ? 'checked' : '' ?>>
                                            <label class="form-check-label small" for="sv-class-all">All classes</label>
                                        </div>
                                            <?php foreach ($svClassCodes as $cc) : ?>
                                        <div class="form-check">
                                            <input class="form-check-input" type="radio" name="sv_class" value="<?= htmlspecialchars($cc) ?>" id="sv-class-<?= md5($cc) ?>" <?= $svClass === $cc ? 'checked' : '' ?>>
                                            <label class="form-check-label small" for="sv-class-<?= md5($cc) ?>"><?= htmlspecialchars($cc) ?></label>
                                        </div>
                                            <?php endforeach; ?>
                                    </div>
                                        <?php endif; ?>

                                    <div class="mb-3">
                                        <label for="sv_start" class="form-label small fw-semibold">From</label>
                                        <input type="date" name="sv_start" id="sv_start" class="form-control form-control-sm" value="<?= htmlspecialchars($svStart) ?>">
                                    </div>
                                    <div class="mb-3">
                                        <label for="sv_end" class="form-label small fw-semibold">To</label>
                                        <input type="date" name="sv_end" id="sv_end" class="form-control form-control-sm" value="<?= htmlspecialchars($svEnd) ?>">
                                    </div>

                                    <button type="submit" class="btn btn-primary btn-sm w-100 mb-2">Apply</button>
                                    <a href="?id=<?= urlencode($courseId) ?>&tab=survey" class="btn btn-outline-secondary btn-sm w-100">Clear</a>
                                </form>
                            </div>
                        </div>

                            <?php if (!empty($svResponses)) : ?>
                        <form method="post" action="<?= $base ?>/surveys/export-csv.php">
                                <?= csrfField() ?>
                            <input type="hidden" name="id" value="<?= $surveyLink['id'] ?>">
                            <input type="hidden" name="class" value="<?= htmlspecialchars($svClass) ?>">
                            <input type="hidden" name="start" value="<?= htmlspecialchars($svStart) ?>">
                            <input type="hidden" name="end" value="<?= htmlspecialchars($svEnd) ?>">
                            <button type="submit" class="btn btn-outline-secondary btn-sm w-100">
                                <i class="bi bi-download me-1" aria-hidden="true"></i> Export CSV
                            </button>
                        </form>
                            <?php endif; ?>

                            <?php if (isAdmin()) : ?>
                        <a href="<?= $base ?>/surveys/edit.php?id=<?= $surveyLink['id'] ?>" class="btn btn-outline-secondary btn-sm w-100 mt-2">
                            <i class="bi bi-gear me-1" aria-hidden="true"></i> Manage Survey
                        </a>
                        <form method="post" action="<?= $base ?>/surveys/sync.php">
                                <?= csrfField() ?>
                            <input type="hidden" name="id" value="<?= $surveyLink['id'] ?>">
                            <input type="hidden" name="return_url" value="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=survey">
                            <button type="submit" class="btn btn-outline-primary btn-sm w-100 mt-2">
                                <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i> Sync Responses
                            </button>
                        </form>
                            <?php endif; ?>
                    </div>
                </div>

                    <?php if (!empty($svResponses)) : ?>
                <script>
                        <?php
                        foreach ($svQuestions as $key => $q) :
                            if ($q['inputType'] === 'text' || !isset($svCompiled[$key])) {
                                continue;
                            }
                            $options = $q['values'] ?? [];
                            $labels = [];
                            $values = [];
                            foreach ($options as $optKey => $optLabel) {
                                $labels[] = $optLabel;
                                $values[] = $svCompiled[$key]['values'][$optKey] ?? 0;
                            }
                            ?>
                new Chart(document.getElementById(<?= json_encode('sv-chart-' . $key) ?>), {
                    type: 'pie',
                    data: {
                        labels: <?= json_encode($labels) ?>,
                        datasets: [{
                            data: <?= json_encode($values) ?>,
                            backgroundColor: <?= json_encode(array_slice($svChartColors, 0, count($labels))) ?>
                        }]
                    },
                    options: { responsive: true, plugins: { legend: { display: false } } }
                });
                        <?php endforeach; ?>
                </script>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($mainTab === 'reviews') : ?>
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">Resource Reviews<?= docInfoIcon('docs/guides/resource-reviews.md', 'About Resource Reviews') ?></h2>
                <a href="<?= RESOURCE_REVIEW_BASE_PATH ?>/create.php?courseid=<?= urlencode($courseId) ?>" class="btn btn-success btn-sm">
                    <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New Review
                </a>
            </div>
                <?php if ($hasReviews) : ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <thead>
                        <tr>
                            <th>Resource</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th>Alignment</th>
                            <th>Updates</th>
                            <th>Reviewed By</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courseReviews as $rv) : ?>
                        <tr>
                            <td>
                                <a href="<?= RESOURCE_REVIEW_BASE_PATH ?>/view.php?id=<?= urlencode($rv['review_id']) ?>" class="text-decoration-none fw-medium">
                                    <?= htmlspecialchars($rv['resource_name']) ?>
                                </a>
                            </td>
                            <td class="small text-body-secondary"><?= htmlspecialchars($rv['resource_type'] ?? '') ?></td>
                            <td>
                                <?php if ($rv['status'] === 'Completed') : ?>
                                    <span class="badge bg-success-subtle text-success-emphasis">Completed</span>
                                <?php else : ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Draft</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($rv['principle_overall_percent']) : ?>
                                    <span class="fw-semibold"><?= (int)$rv['principle_overall_percent'] ?>%</span>
                                <?php else : ?>
                                    <span class="text-body-secondary">&mdash;</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($rv['recommended_updates'] === 'Critical Updates') : ?>
                                    <span class="badge bg-danger-subtle text-danger-emphasis">Critical</span>
                                <?php elseif ($rv['recommended_updates'] === 'If Time Allows') : ?>
                                    <span class="badge bg-info-subtle text-info-emphasis">If Time Allows</span>
                                <?php else : ?>
                                    <span class="text-body-secondary">&mdash;</span>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($rv['created_by']) ?>" class="text-decoration-none">
                                    <?= htmlspecialchars($rv['created_by']) ?>
                                </a>
                            </td>
                            <td class="small text-body-secondary text-nowrap"><?= date('M j, Y', strtotime($rv['created_at'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
                <?php else : ?>
            <p class="text-body-secondary">No resource reviews yet for this course.</p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($mainTab === 'stats') : ?>
                <?php analyticsRenderCourseTab(getAnalyticsDb(), $courseId, $base, $_GET, isAdmin()); ?>
            <?php endif; ?>

            <?php if ($mainTab === 'changes') : ?>
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">Course Changes<?= docInfoIcon('docs/guides/change-requests.md', 'About Change Requests') ?></h2>
                <a href="<?= $base ?>/course-changes/create.php?courseid=<?= urlencode($courseId) ?>" class="btn btn-success btn-sm">New Change Request</a>
            </div>

                <?php if ($isChangesTabHtmx) {
                    ob_end_clean();
                    $changesTabAnnounce = [
                        'active' => 'Showing active change requests.',
                        'completed' => 'Showing completed change requests.',
                        'timeline' => 'Showing the change request timeline.',
                    ];
                    htmxAnnounce($changesTabAnnounce[$changesTab] ?? 'Change requests updated.');
                } ?>
            <div id="course-changes-tabs">
            <ul class="nav nav-tabs mb-3">
                <li class="nav-item">
                    <a id="chg-tab-active" class="nav-link <?= $changesTab === 'active' ? 'active' : '' ?>"
                       href="?id=<?= urlencode($courseId) ?>&tab=changes&ch_tab=active"
                       hx-get="?id=<?= urlencode($courseId) ?>&tab=changes&ch_tab=active" hx-target="#course-changes-tabs" hx-swap="outerHTML" hx-push-url="true">
                        Active <?php if (count($activeChanges) > 0) :
                            ?><span class="badge bg-warning-subtle text-warning-emphasis ms-1"><?= count($activeChanges) ?></span><?php
                               endif; ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a id="chg-tab-completed" class="nav-link <?= $changesTab === 'completed' ? 'active' : '' ?>"
                       href="?id=<?= urlencode($courseId) ?>&tab=changes&ch_tab=completed"
                       hx-get="?id=<?= urlencode($courseId) ?>&tab=changes&ch_tab=completed" hx-target="#course-changes-tabs" hx-swap="outerHTML" hx-push-url="true">
                        Completed <?php if (count($completedChanges) > 0) :
                            ?><span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= count($completedChanges) ?></span><?php
                                  endif; ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a id="chg-tab-timeline" class="nav-link <?= $changesTab === 'timeline' ? 'active' : '' ?>"
                       href="?id=<?= urlencode($courseId) ?>&tab=changes&ch_tab=timeline"
                       hx-get="?id=<?= urlencode($courseId) ?>&tab=changes&ch_tab=timeline" hx-target="#course-changes-tabs" hx-swap="outerHTML" hx-push-url="true">
                        Timeline <?php if (count($activityTimeline) > 0) :
                            ?><span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= count($activityTimeline) ?></span><?php
                                 endif; ?>
                    </a>
                </li>
            </ul>

                <?php if ($changesTab === 'active') : ?>
                    <?php if (!empty($activeChanges)) : ?>
                        <?php foreach ($activeChanges as $change) : ?>
                        <div class="border rounded p-3 mb-2 <?= $change['urgent'] ? 'border-danger' : '' ?>">
                            <div class="d-flex justify-content-between align-items-start mb-1">
                                <div class="d-flex align-items-center gap-2">
                                    <a href="<?= $base ?>/course-changes/view.php?id=<?= htmlspecialchars($change['changeid']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars($change['category']) ?></a>
                                    <?php if ($change['urgent']) : ?>
                                        <span class="badge bg-danger">Urgent</span>
                                    <?php endif; ?>
                                    <span class="badge bg-<?= match ($change['scope']) {
                                        'Minor' => 'success', 'Moderate' => 'warning', 'Major' => 'danger', default => 'secondary'
                                                          } ?>-subtle text-<?= match ($change['scope']) {
                                                          'Minor' => 'success', 'Moderate' => 'warning', 'Major' => 'danger', default => 'secondary'
                                                          } ?>-emphasis"><?= htmlspecialchars($change['scope'] ?? '') ?></span>
                                    <span class="badge bg-<?= match ($change['progress']) {
                                        'In Progress' => 'warning', 'In Review' => 'info', 'Ready to Publish' => 'primary', default => 'secondary'
                                                          } ?>-subtle text-<?= match ($change['progress']) {
                                                          'In Progress' => 'warning', 'In Review' => 'info', 'Ready to Publish' => 'primary', default => 'secondary'
                                                          } ?>-emphasis"><?= htmlspecialchars($change['progress'] ?: 'Not Started') ?></span>
                                </div>
                                <small class="text-body-secondary"><?= date('M j, Y', $change['date_created']) ?></small>
                            </div>
                            <?php
                            $shortDesc = strip_tags($parsedown->text($change['description'] ?? ''));
                            if (strlen($shortDesc) > 200) {
                                $shortDesc = substr($shortDesc, 0, 197) . '...';
                            }
                            ?>
                            <p class="mb-0 text-body-secondary"><?= htmlspecialchars($shortDesc) ?></p>
                        </div>
                        <?php endforeach; ?>
                    <?php else : ?>
                    <p class="text-body-secondary">No active change requests.</p>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($changesTab === 'completed') : ?>
                    <?php if (!empty($completedChanges)) : ?>
                        <?php foreach ($completedChanges as $change) : ?>
                        <div class="border rounded p-2 mb-2 bg-success-subtle border-success-subtle">
                            <div class="d-flex justify-content-between align-items-center">
                                <div class="d-flex align-items-center gap-2">
                                    <a href="<?= $base ?>/course-changes/view.php?id=<?= htmlspecialchars($change['changeid']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars($change['category']) ?></a>
                                    <span class="badge bg-success-subtle text-success-emphasis"><?= htmlspecialchars($change['scope'] ?? '') ?></span>
                                </div>
                                <small class="text-body-secondary">Closed <?= date('M j, Y', $change['date_modified']) ?></small>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else : ?>
                    <p class="text-body-secondary">No completed change requests.</p>
                    <?php endif; ?>

                    <?php if (!empty($syncChanges)) : ?>
                <h3 class="h6 mt-4 mb-2">Sync History</h3>
                <div class="card">
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col">Change</th>
                                    <th scope="col">Field</th>
                                    <th scope="col">Old</th>
                                    <th scope="col">New</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($syncChanges as $sc) : ?>
                                <tr>
                                    <td class="text-nowrap"><?= date('M j, Y', strtotime($sc['created_at'])) ?></td>
                                    <td>
                                        <span class="badge bg-<?= match ($sc['change_type']) {
                                            'new' => 'success', 'updated' => 'primary', 'reactivated' => 'info', 'removed_from_hub' => 'warning', default => 'secondary'
                                                              } ?>-subtle text-<?= match ($sc['change_type']) {
                                                              'new' => 'success', 'updated' => 'primary', 'reactivated' => 'info', 'removed_from_hub' => 'warning', default => 'secondary'
                                                              } ?>-emphasis">
                                            <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $sc['change_type']))) ?>
                                        </span>
                                    </td>
                                    <td class="small"><code><?= htmlspecialchars($sc['field_name'] ?? '') ?></code></td>
                                    <td class="small text-body-secondary" title="<?= htmlspecialchars($sc['old_value'] ?? '') ?>"><?= htmlspecialchars(mb_strimwidth($sc['old_value'] ?? '', 0, 40, '...')) ?></td>
                                    <td class="small" title="<?= htmlspecialchars($sc['new_value'] ?? '') ?>"><?= htmlspecialchars(mb_strimwidth($sc['new_value'] ?? '', 0, 40, '...')) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="card-footer text-end">
                        <a href="<?= $base ?>/sync/history.php?course_id=<?= urlencode($courseId) ?>" class="small">View full sync history</a>
                    </div>
                </div>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($changesTab === 'timeline') : ?>
                    <?php if (!empty($activityTimeline)) : ?>
                <div class="card">
                    <div class="card-body p-0">
                        <div class="list-group list-group-flush">
                            <?php foreach ($activityTimeline as $event) :
                                $icon = match ($event['type']) {
                                    'comment' => 'bi-chat-text',
                                    'class_note' => 'bi-journal-text',
                                    'audit' => 'bi-shield-check',
                                    'team_change' => 'bi-people',
                                    default => 'bi-circle',
                                };
                                $label = match ($event['type']) {
                                    'comment' => 'Comment on ' . htmlspecialchars($event['ref_label'] ?? ''),
                                    'class_note' => 'Class note',
                                    'audit' => ucfirst($event['ref_label'] ?? 'change'),
                                    'team_change' => 'Team member ' . ($event['ref_label'] === 'insert' ? 'added' : ($event['ref_label'] === 'delete' ? 'removed' : 'updated')),
                                    default => $event['type'],
                                };
                                $ts = is_numeric($event['timestamp'])
                                    ? (int)$event['timestamp']
                                    : strtotime($event['timestamp']);
                                $detail = $event['detail'] ?? '';
    if ($event['type'] === 'audit' && $detail && $detail[0] === '{') {
        $changes = json_decode($detail, true);
        if ($changes) {
            $fields = array_keys($changes);
            $detail = 'Changed: ' . implode(', ', array_slice($fields, 0, 5));
            if (count($fields) > 5) {
                $detail .= ' +' . (count($fields) - 5) . ' more';
            }
        }
    }
    if ($event['type'] === 'team_change' && $detail && $detail[0] === '{') {
        $ctx = json_decode($detail, true);
        if ($ctx) {
            // New rows: snake_case ('role'); historical rows: PascalCase ('Role').
            $detail = ($ctx['role'] ?? $ctx['Role'] ?? 'Role') . ': ' . ($ctx['IDIR'] ?? '');
        }
    }
    ?>
                                <div class="list-group-item px-3 py-2">
                                    <div class="d-flex justify-content-between align-items-start">
                                        <div>
                                            <i class="bi <?= $icon ?> text-body-secondary me-1" aria-hidden="true"></i>
                                            <strong class="small"><?= $label ?></strong>
                                            <?php if ($event['actor']) : ?>
                                                <span class="text-body-secondary small">by <?= htmlspecialchars($event['actor']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <small class="text-body-secondary text-nowrap"><?= $ts ? date('M j, Y g:ia', $ts) : '' ?></small>
                                    </div>
                                    <?php if ($detail) : ?>
                                        <div class="small text-body-secondary mt-1"><?= htmlspecialchars(mb_strimwidth($detail, 0, 200, '...')) ?></div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                    <?php else : ?>
                    <p class="text-body-secondary">No activity recorded yet.</p>
                    <?php endif; ?>
                <?php endif; ?>

            </div><!-- /#course-changes-tabs -->
                <?php if ($isChangesTabHtmx) {
                    exit;
                } ?>
            <?php endif; ?>
            <?php // end of changes tab ?>

            <?php if ($mainTab === 'scheduling') : ?>
            <div class="row">
                <!-- Scheduling config + notes -->
                <div class="col-lg-7">
                    <?php if ($isHtmxPost && $htmxSwapTarget === 'scheduling-config') {
                        ob_end_clean();
                    } ?>
                    <div id="scheduling-config-section" class="mb-4">
                        <h2 class="h5 mb-3">Scheduling Configuration</h2>
                        <?php if ($noteMessage && $htmxSwapTarget === 'scheduling-config') : ?>
                            <div class="alert alert-<?= htmlspecialchars($noteMessageType) ?> py-2 small" role="alert">
                                <?= htmlspecialchars($noteMessage) ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($courseSchedulers) : ?>
                            <div class="card border-info-subtle bg-info-subtle mb-3">
                                <div class="card-body py-2 px-3">
                                    <label class="form-label small fw-semibold mb-1 d-block">
                                        <i class="bi bi-person-check me-1" aria-hidden="true"></i>Scheduler<?= count($courseSchedulers) > 1 ? 's' : '' ?>
                                    </label>
                                    <div class="d-flex flex-wrap gap-2">
                                        <?php foreach ($courseSchedulers as $sc) :
                                            $scName = trim(($sc['preferred_name'] ?? '') . ' ' . ($sc['last_name'] ?? ''));
                                            if (!$scName) {
                                                $scName = $sc['name'] ?? $sc['idir'];
                                            }
                                            ?>
                                            <a href="<?= $base ?>/person.php?id=<?= urlencode($sc['idir']) ?>"
                                               class="d-inline-flex align-items-center gap-1 text-decoration-none">
                                                <?php if (!empty($sc['profile_image'])) : ?>
                                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($sc['idir']) ?>"
                                                         alt="" class="rounded-circle" width="24" height="24"
                                                         style="object-fit: cover;">
                                                <?php else : ?>
                                                    <?= profilePlaceholder($scName, 24) ?>
                                                <?php endif; ?>
                                                <span class="fw-semibold small"><?= htmlspecialchars($scName) ?></span>
                                                <?php if (!empty($sc['title'])) : ?>
                                                    <span class="small text-body-secondary">· <?= htmlspecialchars($sc['title']) ?></span>
                                                <?php endif; ?>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="form-text small mt-1">
                                        Assign or change via the Scheduler role in the Course Team sidebar.
                                    </div>
                                </div>
                            </div>
                        <?php else : ?>
                            <div class="card border-warning-subtle bg-warning-subtle mb-3">
                                <div class="card-body py-2 px-3 small">
                                    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
                                    <strong>No scheduler assigned.</strong>
                                    This course will default to the team's designated class scheduler.
                                    Assign one via the Scheduler role in the Course Team sidebar.
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if (isAdmin()) : ?>
                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=scheduling"
                                  hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=scheduling"
                                  hx-target="#scheduling-config-section" hx-swap="outerHTML"
                                  class="card bg-body-tertiary-subtle">
                                <div class="card-body">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="save_scheduling_config">

                                    <div class="mb-3">
                                        <label for="frequency_id" class="form-label small mb-1">Frequency</label>
                                        <div class="d-flex gap-2 align-items-start">
                                            <select id="frequency_id" name="frequency_id" class="form-select form-select-sm">
                                                <option value="">— not set —</option>
                                                <?php foreach ($schedulingFrequencies as $f) : ?>
                                                    <option value="<?= (int)$f['id'] ?>"
                                                        <?= (int)($schedulingConfig['frequency_id'] ?? 0) === (int)$f['id'] ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($f['label']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <a href="<?= $base ?>/scheduling/frequencies.php"
                                               class="btn btn-sm btn-outline-secondary text-nowrap"
                                               title="Manage frequencies">
                                                <i class="bi bi-gear" aria-hidden="true"></i>
                                            </a>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label class="form-label small mb-1 d-block">Webinar Platform</label>
                                        <?php $wp = (string)($schedulingConfig['webinar_platform'] ?? ''); ?>
                                        <div class="form-check form-check-inline">
                                            <input class="form-check-input" type="radio" name="webinar_platform"
                                                   id="webinar_platform_teams" value="Teams"
                                                   <?= $wp === 'Teams' ? 'checked' : '' ?>>
                                            <label class="form-check-label" for="webinar_platform_teams">Teams</label>
                                        </div>
                                        <div class="form-check form-check-inline">
                                            <input class="form-check-input" type="radio" name="webinar_platform"
                                                   id="webinar_platform_zoom" value="Zoom"
                                                   <?= $wp === 'Zoom' ? 'checked' : '' ?>>
                                            <label class="form-check-label" for="webinar_platform_zoom">Zoom</label>
                                        </div>
                                        <div class="form-check form-check-inline">
                                            <input class="form-check-input" type="radio" name="webinar_platform"
                                                   id="webinar_platform_none" value=""
                                                   <?= $wp === '' ? 'checked' : '' ?>>
                                            <label class="form-check-label text-body-secondary" for="webinar_platform_none">— not set —</label>
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="tech_support" class="form-label small mb-1">Tech Support</label>
                                        <input type="text" id="tech_support" name="tech_support"
                                               class="form-control form-control-sm"
                                               value="<?= htmlspecialchars((string)($schedulingConfig['tech_support'] ?? '')) ?>"
                                               placeholder="When tech support is needed">
                                    </div>

                                    <div class="mb-3">
                                        <label for="facilitator_signup" class="form-label small mb-1">Facilitator Signup</label>
                                        <input type="text" id="facilitator_signup" name="facilitator_signup"
                                               class="form-control form-control-sm"
                                               value="<?= htmlspecialchars((string)($schedulingConfig['facilitator_signup'] ?? '')) ?>"
                                               placeholder="How facilitators are assigned">
                                    </div>

                                    <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                </div>
                            </form>
                        <?php else : ?>
                            <?php if ($schedulingConfig) : ?>
                                <div class="card bg-body-tertiary-subtle">
                                    <div class="card-body">
                                        <dl class="row mb-0">
                                            <?php if (!empty($schedulingConfig['frequency_label'])) : ?>
                                                <dt class="col-sm-4">Frequency</dt>
                                                <dd class="col-sm-8"><?= htmlspecialchars($schedulingConfig['frequency_label']) ?></dd>
                                            <?php endif; ?>

                                            <?php if (!empty($schedulingConfig['webinar_platform'])) : ?>
                                                <dt class="col-sm-4">Webinar Platform</dt>
                                                <dd class="col-sm-8"><?= htmlspecialchars($schedulingConfig['webinar_platform']) ?></dd>
                                            <?php endif; ?>

                                            <?php if (!empty($schedulingConfig['tech_support'])) : ?>
                                                <dt class="col-sm-4">Tech Support</dt>
                                                <dd class="col-sm-8"><?= htmlspecialchars($schedulingConfig['tech_support']) ?></dd>
                                            <?php endif; ?>

                                            <?php if (!empty($schedulingConfig['facilitator_signup'])) : ?>
                                                <dt class="col-sm-4">Facilitator Signup</dt>
                                                <dd class="col-sm-8"><?= htmlspecialchars($schedulingConfig['facilitator_signup']) ?></dd>
                                            <?php endif; ?>
                                        </dl>
                                    </div>
                                </div>
                            <?php else : ?>
                                <div class="card bg-body-tertiary-subtle">
                                    <div class="card-body text-center py-4">
                                        <p class="text-body-secondary mb-0">No scheduling configuration for this course.</p>
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div><!-- /#scheduling-config-section -->
                    <?php if ($isHtmxPost && $htmxSwapTarget === 'scheduling-config') {
                        exit;
                    } ?>

                    <?php if ($isHtmxPost && $htmxSwapTarget === 'scheduling-notes') {
                        ob_end_clean();
                    } ?>
                    <div id="scheduling-notes-section" class="card mb-4">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h2 class="h6 mb-0">Scheduling Notes
                                <?php if (count($schedulingConfigNotes) > 0) : ?>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($schedulingConfigNotes) ?></span>
                                <?php endif; ?>
                            </h2>
                        </div>
                        <div class="card-body">
                            <?php if ($noteMessage && $htmxSwapTarget === 'scheduling-notes') : ?>
                                <div class="alert alert-<?= htmlspecialchars($noteMessageType) ?> py-2 small" role="alert">
                                    <?= htmlspecialchars($noteMessage) ?>
                                </div>
                            <?php endif; ?>

                            <details class="mb-3">
                                <summary class="btn btn-sm btn-outline-success">Add a scheduling note</summary>
                                <div class="p-2 mt-2 border rounded">
                                    <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=scheduling"
                                          hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=scheduling"
                                          hx-target="#scheduling-notes-section" hx-swap="outerHTML">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="add_scheduling_note">
                                        <div class="mb-2">
                                            <textarea name="note" class="form-control form-control-sm" rows="3" placeholder="Historical note about scheduling..." aria-label="Scheduling note" data-easymde data-easymde-min-height="100px"></textarea>
                                        </div>
                                        <button type="submit" class="btn btn-sm btn-success">Add Note</button>
                                    </form>
                                </div>
                            </details>

                            <?php foreach ($schedulingConfigNotes as $snote) :
                                $sAuthor = '';
                                if (!empty($snote['author_preferred_name']) && !empty($snote['author_last_name'])) {
                                    $sAuthor = $snote['author_preferred_name'] . ' ' . $snote['author_last_name'];
                                } elseif (!empty($snote['author_name'])) {
                                    $sAuthor = $snote['author_name'];
                                } else {
                                    $sAuthor = $snote['created_by'] ?: 'Unknown';
                                }
                                $sIsOwner = ($snote['created_by'] === getAuthenticatedUser());
                                $sEditId = 'edit-scheduling-note-' . $snote['id'];
                                ?>
                                <div class="mb-2 p-2 bg-body-secondary rounded small">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <strong><?= htmlspecialchars($sAuthor) ?></strong>
                                        <div class="d-flex gap-1">
                                            <span class="text-body-secondary" style="font-size: 0.75rem;">
                                                <?= date('M j, Y g:ia', strtotime($snote['created_at'])) ?>
                                                <?= $snote['updated_at'] ? ' (edited)' : '' ?>
                                            </span>
                                            <?php if ($sIsOwner || isAdmin()) : ?>
                                                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1 border-0"
                                                        onclick="document.getElementById('<?= $sEditId ?>').classList.toggle('d-none')"
                                                        aria-label="Edit note"><i class="bi bi-pencil"></i></button>
                                                <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=scheduling" class="d-inline"
                                                      hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=scheduling"
                                                      hx-target="#scheduling-notes-section" hx-swap="outerHTML">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete_scheduling_note">
                                                    <input type="hidden" name="note_id" value="<?= $snote['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0"
                                                            aria-label="Delete note"><i class="bi bi-trash"></i></button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="text-body-secondary"><?= $parsedown->text($snote['note']) ?></div>

                                    <?php if ($sIsOwner || isAdmin()) : ?>
                                        <div id="<?= $sEditId ?>" class="d-none mt-2">
                                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=scheduling"
                                                  hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=scheduling"
                                                  hx-target="#scheduling-notes-section" hx-swap="outerHTML">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="edit_scheduling_note">
                                                <input type="hidden" name="note_id" value="<?= $snote['id'] ?>">
                                                <textarea name="note" class="form-control form-control-sm mb-1" rows="2" aria-label="Edit scheduling note" data-easymde data-easymde-min-height="100px"><?= htmlspecialchars($snote['note']) ?></textarea>
                                                <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>

                            <?php if (empty($schedulingConfigNotes)) : ?>
                                <p class="text-body-secondary small mb-0">No scheduling notes yet.</p>
                            <?php endif; ?>
                        </div>
                    </div><!-- /#scheduling-notes-section -->
                    <?php if ($isHtmxPost && $htmxSwapTarget === 'scheduling-notes') {
                        exit;
                    } ?>
                </div>

                <!-- Scheduling terms containing this course -->
                <div class="col-lg-5">
                    <?php if ($isHtmxPost && $htmxSwapTarget === 'scheduling-terms') {
                        ob_end_clean();
                    } ?>
                    <div id="scheduling-terms-section">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h2 class="h5 mb-0">Scheduled Terms</h2>
                        <?php if (isAdmin()) : ?>
                        <a href="<?= $base ?>/scheduling/" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-calendar3 me-1" aria-hidden="true"></i>Scheduling Dashboard
                        </a>
                        <?php endif; ?>
                    </div>
                    <?php if ($noteMessage && $htmxSwapTarget === 'scheduling-terms') : ?>
                        <div class="alert alert-<?= htmlspecialchars($noteMessageType) ?> py-2 small" role="alert">
                            <?= htmlspecialchars($noteMessage) ?>
                        </div>
                    <?php endif; ?>
                    <?php
                    // Does the course have a frequency set? Drives tier-2 vs tier-1 button.
                    $hasFrequency = !empty($schedulingConfig['frequency_id']);
                    $frequencyLabel = $schedulingConfig['frequency_label'] ?? '';
                    ?>
                    <?php if ($schedulingTerms) : ?>
                        <?php
                        $termBadge = [
                            'draft' => 'secondary', 'open' => 'info',
                            'finalized' => 'warning', 'submitted' => 'success',
                        ];
                        foreach ($schedulingTerms as $st) :
                            $tb = $termBadge[$st['status']] ?? 'secondary';
                            $stClassCount = (int)$st['class_count'];
                            $stIsEditable = in_array($st['status'], ['draft', 'open'], true);
                            ?>
                        <div class="card bg-body-tertiary-subtle mb-2">
                            <div class="card-body py-2">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <?php if (isAdmin()) : ?>
                                        <a href="<?= $base ?>/scheduling/term.php?id=<?= (int)$st['id'] ?>"
                                           class="text-decoration-none text-body-emphasis fw-semibold">
                                            <?= htmlspecialchars($st['name']) ?>
                                        </a>
                                        <?php else : ?>
                                        <span class="fw-semibold"><?= htmlspecialchars($st['name']) ?></span>
                                        <?php endif; ?>
                                        <span class="small text-body-secondary ms-2">
                                            <?= $stClassCount ?> class<?= $stClassCount !== 1 ? 'es' : '' ?>
                                        </span>
                                    </div>
                                    <span class="badge bg-<?= $tb ?>-subtle text-<?= $tb ?>-emphasis">
                                        <?= htmlspecialchars(ucfirst($st['status'])) ?>
                                    </span>
                                </div>
                                <?php if (isAdmin() && $stIsEditable && $stClassCount === 0) : ?>
                                    <div class="mt-2">
                                        <?php if ($hasFrequency) : ?>
                                            <form method="post" action="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=scheduling"
                                                  hx-post="<?= $base ?>/course.php?id=<?= urlencode($courseId) ?>&tab=scheduling"
                                                  hx-target="#scheduling-terms-section" hx-swap="outerHTML">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="create_scheduling_series">
                                                <input type="hidden" name="term_id" value="<?= (int)$st['id'] ?>">
                                                <div class="mb-2">
                                                    <label for="preferred_weekday_<?= (int)$st['id'] ?>" class="form-label small mb-1">Start on</label>
                                                    <select id="preferred_weekday_<?= (int)$st['id'] ?>" name="preferred_weekday" class="form-select form-select-sm">
                                                        <option value="">Auto (first weekday of term)</option>
                                                        <option value="1">1st Monday of term</option>
                                                        <option value="2">1st Tuesday of term</option>
                                                        <option value="3">1st Wednesday of term</option>
                                                        <option value="4">1st Thursday of term</option>
                                                        <option value="5">1st Friday of term</option>
                                                    </select>
                                                </div>
                                                <div class="d-flex gap-2 flex-wrap">
                                                    <button type="submit" class="btn btn-sm btn-primary">
                                                        <i class="bi bi-magic me-1" aria-hidden="true"></i>
                                                        Create <?= htmlspecialchars(strtolower($frequencyLabel)) ?> series
                                                    </button>
                                                    <a href="<?= $base ?>/scheduling/add-class.php?term_id=<?= (int)$st['id'] ?>&course=<?= urlencode($courseId) ?>"
                                                       class="btn btn-sm btn-outline-secondary">Customize&hellip;</a>
                                                </div>
                                            </form>
                                        <?php else : ?>
                                            <a href="<?= $base ?>/scheduling/add-class.php?term_id=<?= (int)$st['id'] ?>&course=<?= urlencode($courseId) ?>"
                                               class="btn btn-sm btn-outline-primary">
                                                <i class="bi bi-plus-circle me-1" aria-hidden="true"></i>Add tentative class series
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else : ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center py-4">
                            <p class="text-body-secondary mb-0">This course hasn't been added to any scheduling terms yet.</p>
                        </div>
                    </div>
                    <?php endif; ?>
                    </div><!-- /#scheduling-terms-section -->
                    <?php if ($isHtmxPost && $htmxSwapTarget === 'scheduling-terms') {
                        exit;
                    } ?>
                </div>
            </div>
            <?php endif; ?>
            <?php // end of scheduling tab ?>

            </div><!-- /#course-main-tabs -->
            <?php if ($isMainTabHtmx) {
                exit;
            } ?>

        </div>
    </div>
</div>

<?php include 'includes/easymde.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var sidebar = document.getElementById('filterSidebar');
    var mainContent = document.getElementById('mainContent');
    var toggleButton = document.querySelector('[data-bs-target="#filterSidebar"]');
    var SIDEBAR_KEY = 'courseDetail_sidebarVisible';

    function saveSidebarState(v) { localStorage.setItem(SIDEBAR_KEY, v ? 'true' : 'false'); }
    function getSavedState() { var s = localStorage.getItem(SIDEBAR_KEY); return s !== null ? s === 'true' : true; }
    function updateLayout(v) {
        if (window.innerWidth >= 768) {
            mainContent.classList.toggle('col-12', !v);
            mainContent.classList.toggle('col', v);
        }
    }

    var saved = getSavedState();
    if (!saved) { sidebar.classList.remove('show'); toggleButton.setAttribute('aria-expanded', 'false'); }
    updateLayout(saved);

    sidebar.addEventListener('shown.bs.collapse', function() { updateLayout(true); toggleButton.setAttribute('aria-expanded', 'true'); saveSidebarState(true); });
    sidebar.addEventListener('hidden.bs.collapse', function() { updateLayout(false); toggleButton.setAttribute('aria-expanded', 'false'); saveSidebarState(false); });
    window.addEventListener('resize', function() {
        if (window.innerWidth < 768) { if (sidebar.classList.contains('show')) document.body.style.overflow = 'hidden'; }
        else { document.body.style.overflow = ''; updateLayout(sidebar.classList.contains('show')); }
    });
    if (window.innerWidth < 768) {
        sidebar.addEventListener('shown.bs.collapse', function() { document.body.style.overflow = 'hidden'; });
        sidebar.addEventListener('hidden.bs.collapse', function() { document.body.style.overflow = ''; });
    }
});
</script>
<script>
document.querySelectorAll('.copy-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var text = this.getAttribute('data-copy');
        navigator.clipboard.writeText(text).then(function () {
            var icon = btn.querySelector('i');
            icon.className = 'bi bi-check2';
            setTimeout(function () { icon.className = 'bi bi-clipboard'; }, 1500);
        });
    });
});
</script>
<script type="module">
    import { applyShowHide } from './assets/js/text-utils.js';
    applyShowHide();
</script>


<?php include 'includes/footer.php'; ?>
