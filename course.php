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
require_once __DIR__ . '/includes/course/_offerings.php';
require_once __DIR__ . '/includes/course/_overview.php';
require_once __DIR__ . '/includes/course/_actions.php';
require_once __DIR__ . '/includes/course/_facts.php';
require_once __DIR__ . '/includes/course/_scheduling.php';
require_once __DIR__ . '/includes/course/_publishing.php';
require_once __DIR__ . '/includes/course/_feedback.php';
require_once __DIR__ . '/includes/course/_changes.php';
require_once __DIR__ . '/includes/course/_partner_contacts.php';
require_once __DIR__ . '/includes/course/_partner_history.php';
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
        case 'add_offering':
            $sectionResult = createCourseOffering(
                $db,
                Actor::fromUserRow($_SESSION['user_data']),
                (string)$courseId,
                (string)($_POST['offering_code'] ?? ''),
                (string)($_POST['offering_start_date'] ?? ''),
                !empty($_POST['close_current'])
            );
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

// Course Changes tab: change requests, sync history, activity timeline (#509).
// Loaded for every view — the nav shows the active-request count.
$courseChanges = courseChangesLoad($db, (string)$courseId, isAdmin());
$changesView = courseChangesView($_GET);

$courseLinksData = courseLinksLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data']));

$courseRelatedData = courseRelatedLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data']));

$courseNotesData = courseNotesLoad($db, (string)$courseId, Actor::fromUserRow($_SESSION['user_data']));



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

// Self-paced courses have no Classes section; their one running ELM class is
// shown as the "current offering" in the Registration card instead (#441).
$courseOfferings = courseOfferingsLoad($db, $course, Actor::fromUserRow($_SESSION['user_data']));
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

// htmx Course Changes sub-row: respond with that region alone (#509).
if (!empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['ch_tab']) && $mainTab === 'changes') {
    htmxAnnounce(courseChangesAnnouncement($changesView));
    courseChangesTabsRender($courseChanges, ['base' => $base, 'courseId' => (string)$courseId, 'view' => $changesView]);
    exit;
}

// htmx class sub-row (Upcoming / Past / Calendar, month paging): respond with
// the classes section alone, chosen before any page output (#509).
$isHtmxRequest = !empty($_SERVER['HTTP_HX_REQUEST']) && isset($_GET['cl_tab']) && $mainTab === 'classes';
if ($isHtmxRequest && $classesData !== null) {
    htmxAnnounce(courseClassesAnnouncement($classesView['tab']));
    courseClassesRender($classesData, ['base' => $base, 'courseId' => (string)$courseId, 'view' => $classesView]);
    exit;
}
// Has survey?
$hasSurvey = !empty($surveyLink);

// The main tabs region: the two-level nav and the selected section. One
// routine renders it for the full page and for an htmx tab switch, which
// responds with the region alone before any page output (#509) — replacing
// the buffer-and-discard at the nav.
$renderMainTabs = function () use ($hasSurvey, $base, $changesView, $classesData, $classesView, $courseChanges, $courseId, $courseKeyDetails, $courseNotesData, $courseOfferings, $courseOutcomesData, $courseOverview, $courseReviews, $courseSchedulingData, $hasCalendarDelivery, $mainTab, $showSchedulingTab, $surveyLink): void {
    ?>
            <div id="course-main-tabs">
            <?php courseNavRender(courseNavItems($mainTab, [
                'classes' => $hasCalendarDelivery,
                'survey' => $hasSurvey,
                'scheduling' => $showSchedulingTab,
            ], [
                'classes' => $classesData['total'] ?? 0,
                'reviews' => count($courseReviews),
                'activeChanges' => count($courseChanges['active']),
            ]), (string)$courseId); ?>
            <?php if ($hasSurvey && in_array($mainTab, ['survey', 'reviews'], true)) {
                $feedbackHref = '?id=' . urlencode($courseId) . '&tab=';
                courseSubNavRender('Feedback views', [
                    ['id' => 'course-tab-survey', 'label' => 'Survey', 'href' => $feedbackHref . 'survey', 'active' => $mainTab === 'survey'],
                    ['id' => 'course-tab-reviews', 'label' => 'Reviews', 'badge' => count($courseReviews), 'href' => $feedbackHref . 'reviews', 'active' => $mainTab === 'reviews'],
                ], 'course-main-tabs');
            } ?>

            <?php if ($mainTab === 'info') : ?>
                <?php courseKeyDetailsRender($courseKeyDetails, [
                    'base' => $base,
                    'offering' => $courseOfferings === null ? null : [
                        'data' => $courseOfferings,
                        'courseId' => (string)$courseId,
                        'csrfToken' => generateCSRFToken(),
                    ],
                ]); ?>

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

            <?php if ($mainTab === 'changes') {
                courseChangesHeaderRender(['base' => $base, 'courseId' => (string)$courseId]);
                courseChangesTabsRender($courseChanges, ['base' => $base, 'courseId' => (string)$courseId, 'view' => $changesView]);
            } ?>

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
    <?php
};

if ($isMainTabHtmx) {
    htmxAnnounce(match ($mainTab) {
        'classes' => courseClassesAnnouncement($classesView['tab']),
        'survey' => 'Showing the survey tab.',
        'reviews' => 'Showing the reviews tab.',
        'scheduling' => 'Showing the scheduling tab.',
        'changes' => 'Showing the course changes tab.',
        default => 'Showing the course info tab.',
    });
    $renderMainTabs();
    exit;
}

// Every htmx section and tab above has already responded and exited. Any
// other htmx request (none of the page's own controls) gets the page body
// without the site header.
if ($isHtmxRequest || $isHtmxPost) {
    ob_start();
} else {
    $extraHeadScripts = [];
    if (!empty($surveyLink)) {
        $extraHeadScripts[] = APP_BASE_PATH . '/assets/vendor/chartjs/chart.umd.min.js';
    }
    include 'includes/header.php';
}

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
            <?php coursePartnerHistoryRender(coursePartnerHistoryLoad($db, (string)$courseId), $base); ?>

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
            <?php $renderMainTabs(); ?>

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
