<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/partner_service.php';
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
require_once __DIR__ . '/includes/course/_response.php';
require_once __DIR__ . '/includes/course/_notes.php';
require_once __DIR__ . '/includes/course/_links.php';
require_once __DIR__ . '/includes/course/_outcomes.php';
require_once __DIR__ . '/includes/course/_team.php';
require_once __DIR__ . '/includes/course/_related.php';
require_once __DIR__ . '/includes/course/_key_details.php';
require_once __DIR__ . '/includes/course/_overview.php';
require_once __DIR__ . '/includes/course/_actions.php';
require_once __DIR__ . '/includes/course/_facts.php';
require_once __DIR__ . '/includes/course/_scheduling.php';
require_once __DIR__ . '/includes/course/_publishing.php';
require_once __DIR__ . '/includes/course/_feedback.php';
require_once __DIR__ . '/includes/course/_partner_contacts.php';
require_once __DIR__ . '/includes/course/_nav.php';
require_once __DIR__ . '/includes/course/_classes.php';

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
$linkDraft = null; // a rejected link add/edit, re-shown on the htmx path
$schedulingBlocked = false; // a scheduling action this viewer/course cannot reach

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $result = ['message' => '', 'type' => ''];
    $sectionResult = null;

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

    // Scheduling actions are reachable only where the Scheduling tab is: the
    // feature visible to this viewer and a course with live sessions. The page
    // hid the tab but never guarded the POSTs (#509) — the sub-app equivalent
    // is requireSchedulingEnabled().
    $schedulingBlocked = in_array($targetMap[$action] ?? '', ['scheduling-config', 'scheduling-notes', 'scheduling-terms'], true)
        && !courseSchedulingAvailable($db, (string)$courseId, schedulingVisibleToCurrentUser());
    if ($schedulingBlocked) {
        $sectionResult = ['status' => 'forbidden', 'message' => 'Scheduling is not available for this course.'];
    }

    switch ($schedulingBlocked ? '' : $action) {
        case 'add_note':
            $sectionResult = addCourseNote(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['note'] ?? '')
            );
            break;
        case 'edit_note':
            $sectionResult = editCourseNote(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (int)($_POST['note_id'] ?? 0),
                (string)($_POST['note'] ?? '')
            );
            break;
        case 'delete_note':
            $sectionResult = deleteCourseNote(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (int)($_POST['note_id'] ?? 0)
            );
            break;
        case 'add_link':
        case 'edit_link':
            $linkDraft = [
                'link_id' => $action === 'edit_link' ? (int)($_POST['link_id'] ?? 0) : 0,
                'link_type_id' => (int)($_POST['link_type_id'] ?? 0),
                'url' => (string)($_POST['url'] ?? ''),
                'description' => (string)($_POST['description'] ?? ''),
            ];
            $sectionResult = $action === 'add_link'
                ? addCourseLink(
                    $db,
                    Actor::fromUserRow($_SESSION['user_data']),
                    (string)$courseId,
                    $linkDraft['url'],
                    $linkDraft['link_type_id'],
                    $linkDraft['description']
                )
                : editCourseLink(
                    $db,
                    Actor::fromUserRow($_SESSION['user_data']),
                    (string)$courseId,
                    $linkDraft['link_id'],
                    $linkDraft['url'],
                    $linkDraft['link_type_id'],
                    $linkDraft['description']
                );
            // Only a rejected add/edit reopens its form with what was typed.
            if ($sectionResult['status'] !== 'validation_failed') {
                $linkDraft = null;
            }
            break;
        case 'delete_link':
            $sectionResult = deleteCourseLink(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (int)($_POST['link_id'] ?? 0)
            );
            break;
        case 'add_related':
            $sectionResult = addCourseRelationship(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['related_course_id'] ?? ''),
                (int)($_POST['relationship_type_id'] ?? 0)
            );
            break;
        case 'remove_related':
            $sectionResult = removeCourseRelationship(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['related_course_id'] ?? ''),
                (int)($_POST['relationship_type_id'] ?? 0)
            );
            break;
        case 'add_outcome':
            // The outcome picker submits outcome_id (an existing learning_outcomes.id)
            // or outcome_new (free text) — a typed name is create-or-attach, making
            // the new outcome available to every other course.
            $sectionResult = addCourseOutcome(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['outcome_id'] ?? ''),
                (string)($_POST['outcome_new'] ?? '')
            );
            break;
        case 'remove_outcome':
            $sectionResult = removeCourseOutcome(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['outcome_id'] ?? '')
            );
            break;
        case 'add_team_member':
            // The people picker submits member_person = a people.id (or a legacy
            // idir); addCourseTeamMember() resolves either via resolvePersonId(). (#108)
            $sectionResult = addCourseTeamMember(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['member_person'] ?? ''),
                (string)($_POST['member_role'] ?? '')
            );
            break;
        case 'retire_team_member':
            $sectionResult = retireCourseTeamMember(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['member_idir'] ?? ''),
                (string)($_POST['member_role'] ?? ''),
                (string)($_POST['member_date'] ?? '')
            );
            break;
        case 'reinstate_team_member':
            $sectionResult = reinstateCourseTeamMember(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['member_idir'] ?? ''),
                (string)($_POST['member_role'] ?? ''),
                (string)($_POST['member_date'] ?? '')
            );
            break;
        case 'delete_team_history':
            $sectionResult = deleteCourseTeamHistory(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['member_idir'] ?? ''),
                (string)($_POST['member_role'] ?? ''),
                (string)($_POST['member_date'] ?? '')
            );
            break;
        case 'save_scheduling_config':
            $sectionResult = updateCourseSchedulingConfig(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                [
                    'frequency_id' => (string)($_POST['frequency_id'] ?? ''),
                    'webinar_platform' => (string)($_POST['webinar_platform'] ?? ''),
                    'tech_support' => (string)($_POST['tech_support'] ?? ''),
                    'facilitator_signup' => (string)($_POST['facilitator_signup'] ?? ''),
                ]
            );
            break;
        case 'add_scheduling_note':
            $sectionResult = addCourseSchedulingNote(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['note'] ?? '')
            );
            break;
        case 'edit_scheduling_note':
            $sectionResult = editCourseSchedulingNote(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (int)($_POST['note_id'] ?? 0),
                (string)($_POST['note'] ?? '')
            );
            break;
        case 'delete_scheduling_note':
            $sectionResult = deleteCourseSchedulingNote(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (int)($_POST['note_id'] ?? 0)
            );
            break;
        case 'create_scheduling_series':
            $sectionResult = scheduleCourseSeries(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['term_id'] ?? ''),
                (string)($_POST['preferred_weekday'] ?? '')
            );
            break;
        case 'sync_repo':
            $sectionResult = syncCourseRepoAction($db, Actor::fromUserRow($_SESSION['user_data']), (string)$courseId, (string)($_POST['publish_target'] ?? ''));
            break;
        case 'unpublish_repo':
            $sectionResult = unpublishCourseRepoAction($db, Actor::fromUserRow($_SESSION['user_data']), (string)$courseId);
            break;
        case 'set_publish_target':
            $sectionResult = setCoursePublishTargetAction($db, Actor::fromUserRow($_SESSION['user_data']), (string)$courseId, (string)($_POST['publish_target'] ?? ''));
            break;
        case 'convert_to_repo':
            $sectionResult = convertCourseFolderAction(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['repo_name'] ?? ''),
                (string)($_POST['repo_description'] ?? '')
            );
            break;
    }

    // Section actions return an outcome status; the alert class is chosen here.
    if ($sectionResult !== null) {
        $result = [
            'message' => $sectionResult['message'],
            'type' => courseActionAlertType($action, $sectionResult['status']),
        ];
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

// htmx related-courses action: respond with the Related Courses panel alone (#509).
if ($isHtmxPost && $htmxSwapTarget === 'related') {
    htmxAnnounce($noteMessage ?: 'Related courses updated.');
    courseRelatedRender(
        courseRelatedLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data'])),
        [
            'base' => $base,
            'courseId' => (string)$courseId,
            'csrfToken' => generateCSRFToken(),
            'message' => $noteMessage,
            'messageType' => $noteMessageType,
        ]
    );
    exit;
}

// htmx team action: respond with the Course Team panel alone (#509).
if ($isHtmxPost && $htmxSwapTarget === 'team') {
    // Announce the change to assistive tech (the swap doesn't move focus).
    htmxAnnounce($noteMessage ?: 'Course team updated.');
    courseTeamRender(
        courseTeamLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data'])),
        [
            'base' => $base,
            'courseId' => (string)$courseId,
            'csrfToken' => generateCSRFToken(),
            'message' => $noteMessage,
            'messageType' => $noteMessageType,
        ]
    );
    exit;
}

// htmx scheduling actions: respond with the one Scheduling-tab section that
// changed (#509). Fixed mapping from swap target to renderer.
$schedulingFragments = [
    'scheduling-config' => 'courseSchedulingConfigRender',
    'scheduling-notes' => 'courseSchedulingNotesRender',
    'scheduling-terms' => 'courseSchedulingTermsRender',
];
if ($isHtmxPost && isset($schedulingFragments[$htmxSwapTarget])) {
    if ($schedulingBlocked) {
        // Refuse without revealing the section's (possibly hidden) data.
        echo '<div class="alert alert-danger py-2 small" role="alert">' . htmlspecialchars($noteMessage) . '</div>';
        exit;
    }
    $schedulingFragments[$htmxSwapTarget](
        courseSchedulingLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data'])),
        [
            'base' => $base,
            'courseId' => (string)$courseId,
            'csrfToken' => generateCSRFToken(),
            'message' => $noteMessage,
            'messageType' => $noteMessageType,
        ]
    );
    exit;
}

// htmx outcomes action: respond with the outcomes panel alone (#509).
if ($isHtmxPost && $htmxSwapTarget === 'outcomes') {
    htmxAnnounce($noteMessage ?: 'Learning outcomes updated.');
    courseOutcomesRender(
        courseOutcomesLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data'])),
        [
            'base' => $base,
            'courseId' => (string)$courseId,
            'csrfToken' => generateCSRFToken(),
            'message' => $noteMessage,
            'messageType' => $noteMessageType,
        ]
    );
    exit;
}

// htmx links action: respond with the links section alone, chosen before any
// page output (#509).
if ($isHtmxPost && $htmxSwapTarget === 'links') {
    courseLinksRender(
        courseLinksLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data'])),
        [
            'base' => $base,
            'courseId' => (string)$courseId,
            'csrfToken' => generateCSRFToken(),
            'message' => $noteMessage,
            'messageType' => $noteMessageType,
            'draft' => $linkDraft,
        ]
    );
    exit;
}

// htmx notes action: respond with the notes section alone, chosen before any
// page output so nothing else can leak into the swap (#509).
if ($isHtmxPost && $htmxSwapTarget === 'notes') {
    courseNotesRender(
        courseNotesLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data'])),
        [
            'base' => $base,
            'courseId' => (string)$courseId,
            'csrfToken' => generateCSRFToken(),
            'message' => $noteMessage,
            'messageType' => $noteMessageType,
        ]
    );
    exit;
}

// Sidebar facts: scheduling, partners, and History's requester/modifier (#509).
$courseFacts = courseFactsLoad($db, $course);

// Sidebar team slot: an external learning partner's contacts replace the CLB course team.
$isExternalPartner = $course['partner_name'] && $course['partner_name'] !== 'PSA Corporate Learning Branch';

// Classes section: only delivery methods with scheduled sessions (#509)
$courseMethod = strtolower($course['delivery_method_name'] ?? '');
$hasCalendarDelivery = str_contains($courseMethod, 'webinar')
    || str_contains($courseMethod, 'blended')
    || str_contains($courseMethod, 'classroom');
$classesView = courseClassesView($_GET, date('Y-m-d'));
$classesData = $hasCalendarDelivery
    ? courseClassesLoad($db, (string)$courseId, $classesView, date('Y-m-d'))
    : null;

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

$courseLinksData = courseLinksLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data']));

$courseRelatedData = courseRelatedLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data']));

$courseNotesData = courseNotesLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data']));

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

// Sidebar Publishing group: hosting, repository + published course site,
// content folder, LearningHUB, Open Access (#509). Its published-site URL
// also feeds the "View Hosted Content" action below.
$coursePublishing = coursePublishingLoad($db, $course, Actor::fromUserRow($_SESSION['user_data']), $base);

// Sidebar actions and registration status: where a learner enrols, hosted
// content, and the registration/PSALS/activation warnings (#509).
$courseActions = courseActionsLoad($db, $course, Actor::fromUserRow($_SESSION['user_data']), $hasCalendarDelivery, $coursePublishing['publish']['publishedSiteUrl']);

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

// Resource reviews (the Feedback → Reviews view and the nav badge).
$courseReviews = courseReviewsLoad($db, (string)$courseId);

// "Key Details" grid and text panels on Course Info (#509).
$courseKeyDetails = courseKeyDetailsLoad($db, $course);
$courseOverview = courseOverview($course);


// Learning outcomes panel on Course Info (#509).
$courseOutcomesData = courseOutcomesLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data']));


$page_title = $course['course_name'];

// Scheduling tab is relevant for live-session delivery methods regardless of
// which learning partner owns the course. It stays hidden until the scheduling
// feature is switched on; super users can preview it beforehand.
$showSchedulingTab = courseSchedulingAvailable($db, (string)$courseId, schedulingVisibleToCurrentUser());

// Main sections (#509): info (default), classes, survey/reviews (Feedback),
// scheduling, changes — whichever this course offers.
$mainTab = courseResolveTab($_GET, [
    'classes' => $hasCalendarDelivery,
    'survey' => !empty($surveyLink),
    'scheduling' => $showSchedulingTab,
]);
$isMainTabHtmx = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['tab']);
// Scheduling tab data (#509).
$courseSchedulingData = $mainTab === 'scheduling'
    ? courseSchedulingLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data']))
    : null;

// Changes sub-tabs: active, completed, timeline
$changesTab = $_GET['ch_tab'] ?? 'active';
if (!in_array($changesTab, ['active', 'completed', 'timeline'])) {
    $changesTab = 'active';
}
$isChangesTabHtmx = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['ch_tab']);

// htmx class sub-row (Upcoming / Past / Calendar, month paging): respond with
// the classes section alone, chosen before any page output (#509).
$isHtmxRequest = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['cl_tab']) && $mainTab === 'classes';
if ($isHtmxRequest && $classesData !== null) {
    htmxAnnounce(courseClassesAnnouncement($classesView['tab']));
    courseClassesRender($classesData, ['base' => $base, 'courseId' => (string)$courseId, 'view' => $classesView]);
    exit;
}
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

            <?php courseActionsRender($courseActions, ['base' => $base, 'courseId' => (string)$courseId]); ?>

            <!-- Scheduling -->
            <?php courseSchedulingFactsRender($courseFacts); ?>

            <!-- People: corporate partner + development partners + course team -->
            <?php coursePartnersRender($courseFacts, ['base' => $base]); ?>

            <!-- Course Team, or Partner Contacts when an external partner manages the course -->
            <?php if ($isExternalPartner) {
                coursePartnerContactsRender(
                    coursePartnerContactsLoad($db, (int)$course['learninghub_partner_id'], (string)$course['partner_name']),
                    ['base' => $base]
                );
            } else {
                courseTeamRender(courseTeamLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data'])), [
                    'base' => $base,
                    'courseId' => (string)$courseId,
                    'csrfToken' => generateCSRFToken(),
                    // A non-htmx result arrives as a flash, shown at the top of the page.
                    'message' => '',
                    'messageType' => '',
                ]);
            } ?>


            <!-- Publishing: hosting / repo / content folder / LearningHUB / Open Access -->
            <?php coursePublishingRender($coursePublishing, ['base' => $base, 'courseId' => (string)$courseId, 'csrfToken' => generateCSRFToken()]); ?>

            <!-- Links -->
            <?php courseLinksRender($courseLinksData, [
                'base' => $base,
                'courseId' => (string)$courseId,
                'csrfToken' => generateCSRFToken(),
                // A non-htmx result arrives as a flash, shown at the top of the page.
                'message' => '',
                'messageType' => '',
                'draft' => null,
            ]); ?>

            <!-- Related Courses -->
            <?php courseRelatedRender($courseRelatedData, [
                'base' => $base,
                'courseId' => (string)$courseId,
                'csrfToken' => generateCSRFToken(),
                // A non-htmx result arrives as a flash, shown at the top of the page.
                'message' => '',
                'messageType' => '',
            ]); ?>

            <!-- History -->
            <?php courseHistoryRender($courseFacts, ['base' => $base]); ?>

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
            <?php courseActivationBannerRender($courseActions['registration'], ['base' => $base, 'courseId' => (string)$courseId]); ?>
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
                    'classes' => courseClassesAnnouncement($classesView['tab']),
                    'survey' => 'Showing the survey tab.',
                    'reviews' => 'Showing the reviews tab.',
                    'scheduling' => 'Showing the scheduling tab.',
                    'changes' => 'Showing the course changes tab.',
                ];
                htmxAnnounce($mainTabAnnounce[$mainTab] ?? 'Tab updated.');
            } ?>
            <div id="course-main-tabs">
            <?php courseNavRender(courseNavItems($mainTab, [
                'classes' => $hasCalendarDelivery,
                'survey' => $hasSurvey,
                'scheduling' => $showSchedulingTab,
            ], [
                'classes' => $classesData['total'] ?? 0,
                'reviews' => count($courseReviews),
                'activeChanges' => count($activeChanges),
            ]), (string)$courseId); ?>
            <?php if ($hasSurvey && in_array($mainTab, ['survey', 'reviews'], true)) {
                $feedbackHref = '?id=' . urlencode($courseId) . '&tab=';
                courseSubNavRender('Feedback views', [
                    ['id' => 'course-tab-survey', 'label' => 'Survey', 'href' => $feedbackHref . 'survey', 'active' => $mainTab === 'survey'],
                    ['id' => 'course-tab-reviews', 'label' => 'Reviews', 'badge' => count($courseReviews), 'href' => $feedbackHref . 'reviews', 'active' => $mainTab === 'reviews'],
                ], 'course-main-tabs');
            } ?>

            <?php if ($mainTab === 'info') : ?>
                <?php courseKeyDetailsRender($courseKeyDetails, ['base' => $base]); ?>

            <div class="row">
            <div class="col-md-8">


                    <!-- Description, Abstract -->
                    <?php courseOverviewIntroRender($courseOverview); ?>

                    <!-- Learning Outcomes -->
                    <?php courseOutcomesRender($courseOutcomesData, [
                        'base' => $base,
                        'courseId' => (string)$courseId,
                        'csrfToken' => generateCSRFToken(),
                        // A non-htmx result arrives as a flash, shown at the top of the page.
                        'message' => '',
                        'messageType' => '',
                    ]); ?>

                    <!-- Prerequisites, Pre-work, Keywords -->
                    <?php courseOverviewDetailsRender($courseOverview, ['base' => $base]); ?>
                </div>

                <div class="col-md-4">
                    
                    <!-- Request Notes -->
                    <?php courseRequestNotesRender($courseOverview); ?>

                    <!-- Notes -->
                    <?php courseNotesRender($courseNotesData, [
                        'base' => $base,
                        'courseId' => (string)$courseId,
                        'csrfToken' => generateCSRFToken(),
                        // A non-htmx result arrives as a flash, shown at the top of the page.
                        'message' => '',
                        'messageType' => '',
                    ]); ?>
                </div>
            </div>

            <?php endif; ?>
            <?php // end of info tab ?>

            <?php if ($mainTab === 'classes' && $classesData !== null) {
                courseClassesRender($classesData, ['base' => $base, 'courseId' => (string)$courseId, 'view' => $classesView]);
            } ?>

            <?php if ($mainTab === 'survey' && $hasSurvey) {
                // Any sync flash renders in the page-top alert.
                $courseSurvey = courseSurveyLoad(getSurveysDb(), (int)$surveyLink['id'], courseSurveyView($_GET));
                if ($courseSurvey !== null) {
                    courseSurveyRender($courseSurvey, [
                        'base' => $base,
                        'courseId' => (string)$courseId,
                        'csrfToken' => generateCSRFToken(),
                        'canManage' => isAdmin(),
                    ]);
                }
            } ?>

            <?php if ($mainTab === 'reviews') {
                courseReviewsRender($courseReviews, ['base' => $base, 'courseId' => (string)$courseId, 'reviewBase' => RESOURCE_REVIEW_BASE_PATH]);
            } ?>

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
                <?php $changesHref = '?id=' . urlencode($courseId) . '&tab=changes&ch_tab=';
                courseSubNavRender('Change request views', [
                ['id' => 'chg-tab-active', 'label' => 'Active', 'badge' => count($activeChanges), 'badgeClass' => 'bg-warning-subtle text-warning-emphasis', 'href' => $changesHref . 'active', 'active' => $changesTab === 'active'],
                ['id' => 'chg-tab-completed', 'label' => 'Completed', 'badge' => count($completedChanges), 'href' => $changesHref . 'completed', 'active' => $changesTab === 'completed'],
                ['id' => 'chg-tab-timeline', 'label' => 'Timeline', 'badge' => count($activityTimeline), 'href' => $changesHref . 'timeline', 'active' => $changesTab === 'timeline'],
                ], 'course-changes-tabs'); ?>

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

            <?php if ($courseSchedulingData !== null) :
                $schedulingCtx = [
                    'base' => $base,
                    'courseId' => (string)$courseId,
                    'csrfToken' => generateCSRFToken(),
                    // A non-htmx result arrives as a flash, shown at the top of the page.
                    'message' => '',
                    'messageType' => '',
                ]; ?>
            <div class="row">
                <!-- Scheduling config + notes -->
                <div class="col-lg-7">
                    <?php courseSchedulingConfigRender($courseSchedulingData, $schedulingCtx); ?>
                    <?php courseSchedulingNotesRender($courseSchedulingData, $schedulingCtx); ?>
                </div>
                <!-- Scheduling terms containing this course -->
                <div class="col-lg-5">
                    <?php courseSchedulingTermsRender($courseSchedulingData, $schedulingCtx); ?>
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
<script type="module">
    import { applyShowHide } from './assets/js/text-utils.js';
    applyShowHide();
</script>
<script type="module" src="./assets/js/copy-text.js"></script>

<?php include 'includes/footer.php'; ?>
