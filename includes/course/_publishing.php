<?php

/**
 * Course sidebar Publishing group (#509): hosting platforms, the GitHub
 * repository and its published course site, the legacy content folder (with
 * conversion to a repo), LearningHUB status, and Open Access.
 *
 * coursePublishing() is a pure function of the course row plus what the
 * loader fetched — GitHub stats (cached, may call the API), the latest
 * conversion job, hosting platforms — so it is testable without the network.
 * The published-site URL computed here also feeds the "View Hosted Content"
 * sidebar action. The page actions below are admin-only wrappers over the
 * publish/convert engines in course_publish_service.php and
 * course_repo_convert_service.php, which keep their own result contract.
 */

require_once __DIR__ . '/../actor.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../course_publish_service.php';
require_once __DIR__ . '/../course_repo_convert_service.php';
require_once __DIR__ . '/../hosting_platform_service.php';
require_once __DIR__ . '/../github_client.php';

/**
 * @param array<string, mixed> $course
 * @return array<string, mixed> coursePublishing() output
 */
function coursePublishingLoad(PDO $db, array $course, Actor $actor, string $base): array
{
    $repoStats = null;
    if (!empty($course['repository_url'])) {
        $parts = parseGitHubRepoUrl((string)$course['repository_url']);
        if ($parts) {
            $repoStats = getCachedRepoStats($parts['owner'], $parts['repo']);
        }
    }
    $wantsConversion = $actor->isAdmin() && !empty($course['legacy_content_folder']) && empty($course['repository_url']);

    return coursePublishing($course, $actor, $base, [
        'hosting' => array_column(getHostingPlatformsForCourse($db, (string)$course['course_id']), 'name'),
        'repoStats' => $repoStats,
        'conversion' => $wantsConversion ? latestCourseRepoConversion($db, (string)$course['course_id']) : null,
        'githubOrg' => $wantsConversion ? (string)(getGitHubConfig()['org'] ?? 'the org') : 'the org',
    ]);
}

/**
 * @param array<string, mixed> $course
 * @param array{hosting: list<string>, repoStats: ?array<string, mixed>, conversion: ?array<string, mixed>, githubOrg: string} $fetched
 * @return array<string, mixed>
 */
function coursePublishing(array $course, Actor $actor, string $base, array $fetched): array
{
    $canManage = $actor->isAdmin();
    $repoUrl = (string)($course['repository_url'] ?? '');
    $folder = (string)($course['legacy_content_folder'] ?? '');

    // The published course site: this course's repo deployed to the private
    // or public course host, linkable only once it has actually been synced.
    $target = (string)($course['repo_publish_target'] ?? '');
    $slug = coursePublishSlug($repoUrl);
    $isPublished = in_array($target, ['private', 'public'], true) && $slug !== null;
    $siteUrl = '';
    if ($isPublished) {
        $siteBase = $target === 'private'
            ? (COURSES_PRIVATE_URL !== '' ? COURSES_PRIVATE_URL : ($base . '/courses'))
            : COURSES_PUBLIC_URL;
        $siteUrl = $siteBase !== '' ? rtrim($siteBase, '/') . '/' . rawurlencode((string)$slug) . '/' : '';
    }

    $contentFolder = null;
    if ($folder !== '') {
        $source = (string)($course['legacy_content_source'] ?? 'learning');
        $sourceCfg = getContentInventorySource($source);
        $job = $fetched['conversion'];
        // Suggest a repo name from the course short code, falling back to the folder.
        $suggestFrom = (string)($course['course_short'] ?? '') !== '' ? (string)$course['course_short'] : $folder;
        $contentFolder = [
            'folder' => $folder,
            'source' => $source,
            'sourceLabel' => (string)($sourceCfg['label'] ?? 'Learning (Intranet)'),
            'serverUrl' => ($sourceCfg['base_url'] ?? LEARNING_INVENTORY_BASE_URL) . $folder . '/',
            'canConvert' => $canManage && $repoUrl === '',
            'conversion' => $job === null ? null : [
                'active' => in_array($job['status'], ['pending', 'running'], true),
                'failed' => $job['status'] === 'error' ? (string)$job['message'] : null,
                'repoName' => (string)$job['repo_name'],
                'createdAt' => (string)$job['created_at'],
            ],
            'suggestedRepo' => strtolower(trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $suggestFrom), '-')),
            'description' => (string)($course['course_name'] ?? ''),
            'org' => $fetched['githubOrg'],
        ];
    }

    $persistent = (int)($course['hub_persistent'] ?? 0) === 1;

    return [
        'show' => $fetched['hosting'] !== [] || $repoUrl !== '' || $folder !== '' || $canManage,
        'canManage' => $canManage,
        'hosting' => $fetched['hosting'],
        'repository' => $repoUrl === '' ? null : [
            'url' => $repoUrl,
            'safeUrl' => isSafeExternalUrl($repoUrl),
            'stats' => $fetched['repoStats'],
        ],
        'publish' => [
            'target' => $target,
            'slug' => $slug,
            'isPublished' => $isPublished,
            'publishedAt' => (string)($course['repo_published_at'] ?? ''),
            'publishedSiteUrl' => ($isPublished && !empty($course['repo_published_at']) && $siteUrl !== '') ? $siteUrl : null,
        ],
        'contentFolder' => $contentFolder,
        'hub' => [
            'include' => (int)($course['hub_published'] ?? 0) === 1,
            'persistent' => $persistent,
            // The flag only means something on a PSALS course (#575).
            'sync' => ($course['platform'] ?? '') === 'PSA Learning System' && !empty($course['hub_include_sync']),
            'excluded' => ($course['platform'] ?? '') === 'PSA Learning System' && empty($course['hub_include_sync']),
            'retired' => $persistent && ($course['hub_persist_state'] ?? '') === 'inactive',
            'message' => $persistent ? (string)($course['hub_persist_message'] ?? '') : '',
            'expiresAt' => (string)($course['hub_expires_at'] ?? ''),
            'slug' => (string)($course['course_name_slug'] ?? ''),
        ],
        'openAccess' => !empty($course['open_access_optin']),
    ];
}

/**
 * @param array<string, mixed> $data coursePublishing() output
 * @param array{base: string, courseId: string, csrfToken: string} $ctx
 */
function coursePublishingRender(array $data, array $ctx): void
{
    if (!$data['show']) {
        return;
    }
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $base = $ctx['base'];
    $postUrl = $base . '/course.php?id=' . urlencode($ctx['courseId']);
    $csrf = '<input type="hidden" name="csrf_token" value="' . $e($ctx['csrfToken']) . '">';
    $repo = $data['repository'];
    $publish = $data['publish'];
    $folder = $data['contentFolder'];
    $hub = $data['hub'];
    ?>
<h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Publishing<?= docInfoIcon('docs/guides/course-repo-publishing.md', 'About course repo publishing') ?></h2>
<div class="card mb-3" data-pf-anchor="course-publishing">
    <div class="list-group list-group-flush">

    <?php if ($data['hosting']) : ?>
<div class="list-group-item py-2 d-flex flex-wrap align-items-baseline gap-2" data-pf-anchor="course-hosting-platform">
    <span class="text-body-secondary small"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>Hosting</span>
    <span class="fw-semibold small"><?= $e(implode(', ', $data['hosting'])) ?></span>
</div>
    <?php endif; ?>

    <?php if ($repo !== null) : ?>
<div class="list-group-item py-2" id="course-repository" data-pf-anchor="course-repository">
    <div class="text-body-secondary fw-semibold mb-1"><i class="bi bi-github me-1" aria-hidden="true"></i>Repository</div>
        <?php if ($repo['stats']) : ?>
        <div class="small">
            <a href="<?= $e((string)$repo['stats']['html_url']) ?>" target="_blank" rel="noopener" class="text-decoration-none"><?= $e((string)$repo['stats']['full_name']) ?></a>
        </div>
        <div class="d-flex flex-wrap gap-2 mt-1 small text-body-secondary">
            <?php if ($repo['stats']['language']) : ?>
                <span><?= $e((string)$repo['stats']['language']) ?></span>
            <?php endif; ?>
            <?php if ($repo['stats']['open_issues_count']) : ?>
                <span><?= number_format((int)$repo['stats']['open_issues_count']) ?> issues</span>
            <?php endif; ?>
        </div>
        <?php else : ?>
        <div class="small">
            <?php if ($repo['safeUrl']) : ?>
                <a href="<?= $e($repo['url']) ?>" target="_blank" rel="noopener" class="text-decoration-none"><?= $e($repo['url']) ?></a>
            <?php else : ?>
                <span class="text-break"><?= $e($repo['url']) ?></span>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php /* The public "view site" link is the sidebar "View Hosted Content"
             action; admins flip the publish target inline here. The target is
             set (and folders reconciled) without a download — deploy/refresh is
             the separate Sync repo button. */ ?>
        <?php if ($data['canManage'] && $publish['slug'] !== null) : ?>
        <div class="border-top mt-2 pt-2 small">
            <form method="post" action="<?= $postUrl ?>" class="mb-2">
                <?= $csrf ?>
                <input type="hidden" name="action" value="set_publish_target">
                <label for="publish_target_select" class="form-label mb-1 text-body-secondary">Course site</label>
                <div class="d-flex gap-1">
                    <select class="form-select form-select-sm" id="publish_target_select" name="publish_target">
                        <option value="" <?= $publish['isPublished'] ? '' : 'selected' ?>>Not published</option>
                        <option value="private" <?= $publish['target'] === 'private' ? 'selected' : '' ?>>Private (IDIR-protected)</option>
                        <option value="public" <?= $publish['target'] === 'public' ? 'selected' : '' ?>>Public</option>
                    </select>
                    <button type="submit" class="btn btn-sm btn-outline-primary flex-shrink-0">Apply</button>
                </div>
            </form>
            <?php if ($publish['isPublished']) : ?>
                <div class="text-body-secondary mb-2">
                    <?php if ($publish['publishedAt'] !== '') : ?>
                        Last synced <?= $e($publish['publishedAt']) ?>
                    <?php else : ?>
                        Not yet synced.
                    <?php endif; ?>
                </div>
                <form method="post" action="<?= $postUrl ?>">
                    <?= $csrf ?>
                    <input type="hidden" name="action" value="sync_repo">
                    <input type="hidden" name="publish_target" value="<?= $e($publish['target']) ?>">
                    <button type="submit" class="btn btn-sm btn-primary w-100">
                        <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Sync repo
                    </button>
                </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>
</div>
    <?php endif; ?>

    <?php if ($folder !== null) : ?>
<div class="list-group-item py-2" id="course-content-folder" data-pf-anchor="course-content-folder">
    <div class="text-body-secondary fw-semibold mb-1"><i class="bi bi-folder me-1" aria-hidden="true"></i>Content Folder</div>
    <div class="small mb-1"><code><?= $e($folder['folder']) ?></code></div>
    <div class="small text-body-secondary mb-2"><?= $e($folder['sourceLabel']) ?></div>
    <div class="d-flex flex-column gap-1">
        <a href="<?= $base ?>/content-inventory/folder-detail.php?path=<?= urlencode($folder['folder']) ?>&amp;source=<?= urlencode($folder['source']) ?>" class="btn btn-sm btn-outline-primary btn-sm">
            <i class="bi bi-folder2-open me-1" aria-hidden="true"></i>Browse
        </a>
        <a href="<?= $e($folder['serverUrl']) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary btn-sm">
            <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Open on Server
        </a>
    </div>
        <?php if ($folder['canConvert']) :
            $job = $folder['conversion']; ?>
            <?php if ($job !== null && $job['active']) : ?>
            <div class="border-top mt-2 pt-2 small">
                <div class="d-flex align-items-center gap-2 text-body-emphasis">
                    <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                    Converting <code><?= $e($job['repoName']) ?></code> to a GitHub repo…
                </div>
                <div class="text-body-secondary mt-1">
                    Queued <?= $e($job['createdAt']) ?>. This runs in the background —
                    <a href="<?= $postUrl ?>#course-content-folder">reload</a> to check.
                </div>
            </div>
            <?php else : ?>
                <?php if ($job !== null && $job['failed'] !== null) : ?>
                <div class="alert alert-warning py-2 small mt-2 mb-0" role="alert">
                    Last conversion failed: <?= $e($job['failed']) ?>
                </div>
                <?php endif; ?>
            <details class="border-top mt-2 pt-2 small">
                <summary class="text-body-secondary" style="cursor: pointer;">
                    <i class="bi bi-github me-1" aria-hidden="true"></i>Convert to GitHub repo
                </summary>
                <p class="text-body-secondary mt-2 mb-2">
                    Packages this folder's contents into a new private repository in
                    <code><?= $e($folder['org']) ?></code>, then links it to this course so you can publish it as a course site. Runs in the background — you'll see the link here when it finishes.
                </p>
                <form method="post" action="<?= $postUrl ?>">
                    <?= $csrf ?>
                    <input type="hidden" name="action" value="convert_to_repo">
                    <div class="mb-2">
                        <label for="repo_name" class="form-label mb-1">Repository name</label><?= docInfoIcon('docs/guides/course-repo-scaffolding.md', 'About course repo scaffolding') ?>
                        <input type="text" class="form-control form-control-sm" id="repo_name" name="repo_name"
                               value="<?= $e($folder['suggestedRepo']) ?>"
                               pattern="[A-Za-z0-9._-]+" required
                               aria-describedby="repo_name_help">
                        <div id="repo_name_help" class="form-text">Letters, numbers, dots, dashes, underscores.</div>
                    </div>
                    <div class="mb-2">
                        <label for="repo_description" class="form-label mb-1">Description <span class="text-body-secondary">(optional)</span></label>
                        <input type="text" class="form-control form-control-sm" id="repo_description" name="repo_description"
                               value="<?= $e($folder['description']) ?>" maxlength="350">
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

    <?php if ($data['canManage']) : ?>
<div class="list-group-item py-2" data-pf-anchor="course-learninghub">
    <div class="d-flex justify-content-between align-items-center mb-1">
        <span class="fw-semibold small">LearningHUB</span>
        <?php if ($hub['include']) : ?>
            <span class="badge bg-success-subtle text-success-emphasis">Published</span>
        <?php else : ?>
            <span class="badge bg-secondary-subtle text-secondary-emphasis">Not Published</span>
        <?php endif; ?>
    </div>
    <div class="small text-body-secondary">
        <?php if ($hub['sync']) : ?>
            <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Managed by sync
        <?php elseif ($hub['excluded']) : ?>
            <i class="bi bi-slash-circle me-1" aria-hidden="true"></i>Excluded from the ELM sync
        <?php else : ?>
            <i class="bi bi-hand-index me-1" aria-hidden="true"></i>Manually managed
        <?php endif; ?>
        <?php if ($hub['persistent']) : ?>
            <span class="ms-2"><i class="bi bi-pin-angle me-1" aria-hidden="true"></i>Persistent</span>
        <?php endif; ?>
    </div>
        <?php if ($hub['retired']) : ?>
        <div class="small text-body-secondary mt-1">
            <span class="badge bg-warning-subtle text-warning-emphasis">Retired</span>
            <span class="ms-1">Launch button replaced by the message below</span>
        </div>
        <?php endif; ?>
        <?php if ($hub['message'] !== '') : ?>
        <div class="small text-body-secondary mt-1 fst-italic"><?= $e($hub['message']) ?></div>
        <?php endif; ?>
        <?php if ($hub['expiresAt'] !== '') : ?>
        <div class="small text-body-secondary mt-1">Expires: <?= $e($hub['expiresAt']) ?></div>
        <?php endif; ?>
        <?php if ($hub['include'] && $hub['slug'] !== '') : ?>
        <div class="small mt-1">
            <a href="https://corporatelearning.gww.gov.bc.ca/learninghub/course/<?= $e($hub['slug']) ?>/" target="_blank" rel="noopener" class="text-decoration-none">
                <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>View on LearningHUB
            </a>
        </div>
        <?php endif; ?>
</div>

<div class="list-group-item py-2" data-pf-anchor="course-open-access">
    <div class="d-flex justify-content-between align-items-center">
        <span class="fw-semibold small">Open Access<?= docInfoIcon('docs/guides/open-access.md', 'About Open Access') ?></span>
        <?php if ($data['openAccess']) : ?>
            <span class="badge bg-primary-subtle text-primary-emphasis">Opted In</span>
        <?php else : ?>
            <span class="badge bg-secondary-subtle text-secondary-emphasis">Not Opted In</span>
        <?php endif; ?>
    </div>
</div>
    <?php endif; ?>
    </div>
</div>
    <?php
}

// ── Page actions (admin only) ──────────────────────────────────────────────

/** Outcome status for a publish/convert engine result type. */
function coursePublishStatus(string $type): string
{
    return match ($type) {
        'success' => 'success',
        'info' => 'unchanged',
        'warning' => 'incomplete',
        default => 'validation_failed',
    };
}

/**
 * @param array{message: string, type: string} $result
 * @return array{status: string, message: string}
 */
function coursePublishOutcome(array $result): array
{
    return ['status' => coursePublishStatus((string)$result['type']), 'message' => (string)$result['message']];
}

/** @return array{status: string, message: string} */
function coursePublishForbidden(): array
{
    return ['status' => 'forbidden', 'message' => 'Only admins can change course publishing.'];
}

/** @return array{status: string, message: string} */
function syncCourseRepoAction(PDO $db, Actor $actor, string $courseId, string $target): array
{
    return $actor->isAdmin() ? coursePublishOutcome(publishCourseRepo($db, $courseId, $target)) : coursePublishForbidden();
}

/** @return array{status: string, message: string} */
function setCoursePublishTargetAction(PDO $db, Actor $actor, string $courseId, string $target): array
{
    return $actor->isAdmin() ? coursePublishOutcome(setCoursePublishTarget($db, $courseId, $target)) : coursePublishForbidden();
}

/** @return array{status: string, message: string} */
function unpublishCourseRepoAction(PDO $db, Actor $actor, string $courseId): array
{
    return $actor->isAdmin() ? coursePublishOutcome(unpublishCourseRepo($db, $courseId)) : coursePublishForbidden();
}

/**
 * Enqueue only — packaging a real folder (hundreds–thousands of files) runs
 * in the background worker, not the web request.
 *
 * @return array{status: string, message: string}
 */
function convertCourseFolderAction(PDO $db, Actor $actor, string $courseId, string $repoName, string $description): array
{
    if (!$actor->isAdmin()) {
        return coursePublishForbidden();
    }
    return coursePublishOutcome(enqueueCourseRepoConversion(
        $db,
        $courseId,
        trim($repoName),
        sanitizeText(trim($description)),
        $actor->idir
    ));
}
