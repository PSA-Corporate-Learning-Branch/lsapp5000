<?php

/**
 * Course sidebar actions and registration status (#509).
 *
 * courseRegistrationStatus() is the registration rulebook as a pure function
 * of the course row: where a learner enrols, whether a missing or "No
 * registration" platform is a problem for this completion model, whether an
 * active PSA Learning System course lacks its ELM identifiers, and the
 * activation errors that make an active course misconfigured. It used to be a
 * run of flags computed across course.php. courseActionsLoad() adds the
 * hosted-content link and the class/calendar actions; the renderers draw the
 * sidebar action stack and the main-column activation banner.
 */

require_once __DIR__ . '/../actor.php';
require_once __DIR__ . '/../helpers.php'; // isSafeExternalUrl()
require_once __DIR__ . '/../course_edit_service.php'; // courseActivationConfigErrors()

/**
 * @param array<string, mixed> $course
 * @return array{url: ?string, alertLevel: ?string, alertKind: ?string, psalsItemCodeMissing: bool, psalsCourseIdMissing: bool, activationErrors: list<string>}
 */
function courseRegistrationStatus(array $course): array
{
    $platform = (string)($course['platform'] ?? '');
    $isPsals = $platform === 'PSA Learning System';
    $isActive = ($course['status'] ?? '') === 'Active';

    // Registration = where a learner enrols. PSALS courses register in ELM via
    // elm_course_id; otherwise an explicit registration_link — and only a safe
    // http(s) one, since the stored value may be an attacker-planted
    // javascript: URL (course-request path) and it becomes an href.
    $url = null;
    if ($isPsals && !empty($course['elm_course_id'])) {
        $url = 'https://learning.gov.bc.ca/psc/CHIPSPLM/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_CRS_DTL_FL.GBL?Page=LM_CRS_DTL_FL&Action=U&ForceSearch=Y&LM_CI_ID='
            . $course['elm_course_id'];
    } elseif (!empty($course['registration_link']) && isSafeExternalUrl((string)$course['registration_link'])) {
        $url = (string)$course['registration_link'];
    }

    // Registration-platform completeness, judged against the completion model.
    //  - No platform set: allowed but flagged — a subtle warning for Resource/
    //    Public content (which legitimately needs no enrolment), escalating to
    //    danger for any other model (where enrolment is expected).
    //  - Explicit "No registration": fine for Resource/Public, but a
    //    danger-level contradiction for any other model.
    $isResource = ($course['completion_model'] ?? '') === 'resource';
    $alertLevel = null;
    $alertKind = null;
    if ($platform === '') {
        [$alertLevel, $alertKind] = [$isResource ? 'warning' : 'danger', 'missing'];
    } elseif ($platform === 'No registration' && !$isResource) {
        [$alertLevel, $alertKind] = ['danger', 'contradiction'];
    }

    // An active PSALS course needs both its ELM Item Code (drives the sync/HUB
    // feed) and its ELM Course ID (builds the registration link). This is the
    // dedicated PSALS warning, so the generic activation banner is scoped to
    // non-PSALS courses to avoid doubling up.
    $psalsActive = $isPsals && $isActive;

    return [
        'url' => $url,
        'alertLevel' => $alertLevel,
        'alertKind' => $alertKind,
        'psalsItemCodeMissing' => $psalsActive && empty($course['item_code']),
        'psalsCourseIdMissing' => $psalsActive && empty($course['elm_course_id']),
        // Hard registration-config errors that make an *Active* (non-PSALS)
        // course invalid — the same rule the editor enforces before a course
        // can be set Active.
        'activationErrors' => ($isActive && !$isPsals) ? array_values(courseActivationConfigErrors($course)) : [],
    ];
}

/**
 * @param array<string, mixed> $course
 * @param ?string $publishedSiteUrl The deployed course site, when there is one (see the Repository panel).
 * @return array{
 *     registration: array{url: ?string, alertLevel: ?string, alertKind: ?string, psalsItemCodeMissing: bool, psalsCourseIdMissing: bool, activationErrors: list<string>},
 *     hostedUrl: ?string, elmEditUrl: ?string, canDelete: bool, canRequestClass: bool, hasScheduledClasses: bool
 * }
 */
function courseActionsLoad(PDO $db, array $course, Actor $actor, bool $hasCalendarDelivery, ?string $publishedSiteUrl): array
{
    $courseId = (string)$course['course_id'];

    // Hosted content = where the course content lives/runs. In priority: the
    // published course site, else a dedicated elearning/webinar link, else the
    // live path.
    $hostedUrl = $publishedSiteUrl;
    if ($hostedUrl === null) {
        $stmt = $db->prepare(
            "SELECT cl.url FROM courses_links cl JOIN link_types lt ON lt.id = cl.link_type_id
             WHERE cl.course_id = ? AND lt.slug = 'elearning-webinar-link' ORDER BY cl.sort_order, cl.id LIMIT 1"
        );
        $stmt->execute([$courseId]);
        $link = $stmt->fetchColumn();
        if ($link) {
            $hostedUrl = (string)$link;
        } elseif (!empty($course['path_live'])) {
            $hostedUrl = (string)$course['path_live'];
        }
    }

    $hasScheduledClasses = false;
    if ($hasCalendarDelivery) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM classes WHERE course_id = ? AND start_date IS NOT NULL");
        $stmt->execute([$courseId]);
        $hasScheduledClasses = (int)$stmt->fetchColumn() > 0;
    }

    $elmEditUrl = null;
    if (($course['platform'] ?? '') === 'PSA Learning System' && !empty($course['elm_course_id'])) {
        $elmEditUrl = 'https://learning.gov.bc.ca/psp/CHIPSPLM/EMPLOYEE/ELM/c/LM_COURSESTRUCTURE.LM_CI_LA_CMP.GBL?LM_CI_ID='
            . $course['elm_course_id'];
    }

    return [
        'registration' => courseRegistrationStatus($course),
        'hostedUrl' => $hostedUrl,
        'elmEditUrl' => $elmEditUrl,
        'canDelete' => $actor->roleLevel >= 2,
        'canRequestClass' => $hasCalendarDelivery,
        'hasScheduledClasses' => $hasScheduledClasses,
    ];
}

/**
 * The sidebar action stack.
 *
 * @param array{
 *     registration: array{url: ?string, alertLevel: ?string, alertKind: ?string, psalsItemCodeMissing: bool, psalsCourseIdMissing: bool, activationErrors: list<string>},
 *     hostedUrl: ?string, elmEditUrl: ?string, canDelete: bool, canRequestClass: bool, hasScheduledClasses: bool
 * } $data
 * @param array{base: string, courseId: string} $ctx
 */
function courseActionsRender(array $data, array $ctx): void
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $base = $ctx['base'];
    $id = urlencode($ctx['courseId']);
    $reg = $data['registration'];
    $level = $reg['alertLevel'];
    ?>
<div class="d-grid gap-2 mb-3" data-pf-anchor="course-actions">
    <?php if ($reg['url'] !== null) : ?>
        <a href="<?= $e($reg['url']) ?>" target="_blank" rel="noopener" class="btn btn-primary">
            <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>View Registration
        </a>
    <?php elseif ($level !== null) : ?>
        <div class="alert alert-<?= $level ?> py-2 px-2 small mb-0 d-flex align-items-start gap-2" role="alert">
            <i class="bi bi-exclamation-triangle<?= $level === 'danger' ? '-fill' : '' ?> mt-1 flex-shrink-0" aria-hidden="true"></i>
            <div>
                <?php if ($reg['alertKind'] === 'contradiction') : ?>
                    <strong>Marked &ldquo;No registration&rdquo;.</strong>
                    This course&rsquo;s completion model expects learners to enrol &mdash; set a registration platform or switch it to the Resource/Public model.
                <?php elseif ($level === 'danger') : ?>
                    <strong>No registration platform set.</strong>
                    Learners have no way to enrol in this course.
                <?php else : ?>
                    <strong>No registration platform set.</strong>
                    That&rsquo;s fine for Resource/Public content.
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($reg['psalsItemCodeMissing'] || $reg['psalsCourseIdMissing']) : ?>
        <div class="alert alert-danger py-2 px-2 small mb-0 d-flex align-items-start gap-2" role="alert">
            <i class="bi bi-exclamation-triangle-fill mt-1 flex-shrink-0" aria-hidden="true"></i>
            <div>
                <strong>Incomplete PSA Learning System setup.</strong>
                This active course is missing
                <?php if ($reg['psalsItemCodeMissing'] && $reg['psalsCourseIdMissing']) : ?>
                    its <strong>ELM Item Code</strong> and <strong>ELM Course ID</strong> &mdash; it can&rsquo;t sync to the HUB feed and learners have no registration link.
                <?php elseif ($reg['psalsItemCodeMissing']) : ?>
                    its <strong>ELM Item Code</strong> &mdash; it can&rsquo;t sync to the HUB feed without one.
                <?php else : ?>
                    its <strong>ELM Course ID</strong> &mdash; the registration link can&rsquo;t be built without it.
                <?php endif; ?>
                <a href="<?= $base ?>/course_edit.php?id=<?= $id ?>" class="alert-link">Edit course</a>.
            </div>
        </div>
    <?php endif; ?>
    <?php if ($data['hostedUrl'] !== null) : ?>
        <a href="<?= $e($data['hostedUrl']) ?>" target="_blank" rel="noopener" class="btn <?= $reg['url'] !== null ? 'btn-outline-primary' : 'btn-primary' ?>">
            <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>View Hosted Content
        </a>
    <?php endif; ?>
    <a href="<?= $base ?>/course-changes/create.php?courseid=<?= $id ?>" class="btn btn-outline-success">Request Change</a>
    <?php if ($data['elmEditUrl'] !== null) : ?>
        <a href="<?= $e($data['elmEditUrl']) ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary">
            <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Edit in ELM
        </a>
    <?php endif; ?>

    <a href="<?= $base ?>/course_edit.php?id=<?= $id ?>" class="btn btn-outline-primary">Edit Course</a>
    <?php if ($data['canDelete']) : ?>
        <a href="<?= $base ?>/delete.php?type=course&amp;id=<?= $id ?>"
           class="btn btn-outline-danger" title="Permanently delete this course (super only)">
            <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete Course&hellip;
        </a>
    <?php endif; ?>
    <?php if ($data['canRequestClass']) : ?>
    <a href="<?= $base ?>/class-bulk-insert.php?courseid=<?= $id ?>" class="btn btn-outline-success">
        <i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Request New Class
    </a>
        <?php if ($data['hasScheduledClasses']) : ?>
    <a href="<?= $base ?>/documentation/ical-subscribe.php?scope=course:<?= $id ?>" class="btn btn-outline-secondary">
        <i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Calendar Subscribe
    </a>
        <?php endif; ?>
    <?php endif; ?>
</div>
    <?php
}

/**
 * The main-column banner for an active course whose registration setup is invalid.
 *
 * @param array{activationErrors: list<string>} $registration
 * @param array{base: string, courseId: string} $ctx
 */
function courseActivationBannerRender(array $registration, array $ctx): void
{
    $errors = $registration['activationErrors'];
    if ($errors === []) {
        return;
    }
    ?>
<div class="alert alert-danger d-flex align-items-start mb-3" role="alert">
    <i class="bi bi-exclamation-octagon-fill me-2 fs-4 flex-shrink-0" aria-hidden="true"></i>
    <div>
        <strong>This active course is misconfigured.</strong>
        Learners can&rsquo;t enrol until this is fixed
        &mdash; <a href="<?= $ctx['base'] ?>/course_edit.php?id=<?= urlencode($ctx['courseId']) ?>" class="alert-link">edit the course</a>.
        <?php if (count($errors) === 1) : ?>
            <div class="mt-1"><?= htmlspecialchars($errors[0]) ?></div>
        <?php else : ?>
            <ul class="mb-0 mt-1">
                <?php foreach ($errors as $problem) : ?>
                    <li><?= htmlspecialchars($problem) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>
    <?php
}
