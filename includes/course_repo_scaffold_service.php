<?php

/**
 * Course Repo Scaffold Service (Phase B)
 *
 * Creates a new private GitHub repo for a course and seeds it with the starter
 * template for the course's model (README composed from course data, a minimal
 * index.php, and the shared Lighthouse accessibility workflow).
 *
 * Reuses the async harness from course_repo_convert_service.php: scaffold work
 * is queued as a `course_repo_conversion_jobs` row with `job_type = 'scaffold'`
 * and run by the same scheduler worker (see processCourseRepoConversions()).
 * Requester-initiated jobs start `awaiting_approval` and are promoted to
 * `pending` by an admin; admin-initiated jobs start `pending`.
 *
 * GitHub credentials are super-only; the web tier only ever enqueues/promotes a
 * row — the CLI worker holds the token and does the create + commits.
 */

require_once __DIR__ . '/github_client.php';
require_once __DIR__ . '/course_repo_convert_service.php';

// Every scaffolded README ends with this marker (see course_templates/*/README.md).
// Used to recognise one of our own repos before adopting it on a resume, so we
// never overwrite an unrelated pre-existing repo that merely shares the slug.
const COURSE_SCAFFOLD_README_MARKER = 'Scaffolded by LSApp';

/**
 * Derive a valid repo name from a course: slug of the name, else course-<id>.
 *
 * @param array<string,mixed> $course
 */
function courseScaffoldRepoName(array $course): string
{
    $name = strtolower(trim((string)($course['course_name'] ?? '')));
    $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $name), '-');
    if ($slug === '') {
        $slug = 'course-' . preg_replace('/[^A-Za-z0-9]+/', '', (string)($course['course_id'] ?? ''));
    }
    return $slug;
}

/**
 * Substitute {{KEY}} placeholders. HTML-escapes values for HTML/PHP templates;
 * leaves them raw for Markdown.
 *
 * @param array<string,string> $repl
 */
function scaffoldSubstitute(string $template, array $repl, bool $htmlEscape): string
{
    foreach ($repl as $key => $val) {
        $value = $htmlEscape ? htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8') : (string)$val;
        $template = str_replace('{{' . $key . '}}', $value, $template);
    }
    return $template;
}

/**
 * Render the course team as a Markdown list — all courses_people roles, name and
 * role label, no emails (these end up in public-ish Git history).
 */
function scaffoldTeamMarkdown(PDO $db, string $courseId): string
{
    $stmt = $db->prepare(
        "SELECT cp.role AS role, p.Name AS name
           FROM courses_people cp JOIN people p ON p.id = cp.person_id
          WHERE cp.course_id = ?
          ORDER BY cp.role, p.Name"
    );
    $stmt->execute([$courseId]);
    $lines = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = trim((string)($row['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $role = trim((string)($row['role'] ?? ''));
        $lines[] = '- **' . $name . '**' . ($role !== '' ? ' — ' . $role : '');
    }
    return $lines === [] ? '_No team members assigned._' : implode("\n", $lines);
}

/**
 * Placeholder values for the templates, composed from course data.
 *
 * @param array<string,mixed> $course
 * @param array<string,mixed> $model
 * @return array<string,string>
 */
function scaffoldReplacements(PDO $db, array $course, array $model): array
{
    $delivery = '';
    if (!empty($course['delivery_method_id'])) {
        $d = $db->prepare("SELECT name FROM delivery_methods WHERE id = ?");
        $d->execute([$course['delivery_method_id']]);
        $delivery = (string)($d->fetchColumn() ?: '');
        $d->closeCursor();
    }

    $description = trim((string)($course['course_description'] ?? ''));
    $courseId = (string)($course['course_id'] ?? '');
    $name = trim((string)($course['course_name'] ?? ''));

    return [
        // Always non-empty: a blank name would otherwise yield an empty <title>/<h1>
        // (Lighthouse accessibility failures), unlike its self-defaulting siblings.
        'COURSE_NAME' => $name !== '' ? $name : ('Course ' . $courseId),
        'COURSE_ID' => $courseId,
        'COURSE_DESCRIPTION' => $description !== '' ? $description : 'No description provided.',
        'DELIVERY_METHOD' => $delivery !== '' ? $delivery : '—',
        'COMPLETION_MODEL' => (string)($model['name'] ?? $course['completion_model'] ?? ''),
        'COURSE_TEAM' => scaffoldTeamMarkdown($db, (string)($course['course_id'] ?? '')),
        'DATE' => date('Y-m-d'),
    ];
}

/**
 * Compose just the README for a course's model (exposed for testing).
 *
 * @param array<string,mixed> $course
 * @param array<string,mixed> $model
 */
function composeCourseReadme(PDO $db, array $course, array $model): string
{
    $path = __DIR__ . '/course_templates/' . (string)($model['repo_template'] ?? '') . '/README.md';
    if (!is_file($path)) {
        return '';
    }
    return scaffoldSubstitute((string)file_get_contents($path), scaffoldReplacements($db, $course, $model), false);
}

/**
 * Build the full path => content file map to commit, or [] if the template set
 * is missing.
 *
 * @param array<string,mixed> $course
 * @param array<string,mixed> $model
 * @return array<string,string>
 */
function scaffoldFileSet(PDO $db, array $course, array $model): array
{
    $template = (string)($model['repo_template'] ?? '');
    $dir = __DIR__ . '/course_templates/' . $template;
    if ($template === '' || !is_dir($dir)) {
        return [];
    }

    $repl = scaffoldReplacements($db, $course, $model);
    $files = [];
    if (is_file($dir . '/README.md')) {
        $files['README.md'] = scaffoldSubstitute((string)file_get_contents($dir . '/README.md'), $repl, false);
    }
    if (is_file($dir . '/index.php')) {
        $files['index.php'] = scaffoldSubstitute((string)file_get_contents($dir . '/index.php'), $repl, true);
    }
    // Shared, model-agnostic assets injected into every scaffold (no substitution).
    $styles = __DIR__ . '/course_templates/_shared/styles.css';
    if (is_file($styles)) {
        $files['styles.css'] = (string)file_get_contents($styles);
    }
    $workflow = __DIR__ . '/course_templates/_shared/lighthouse.yml';
    if (is_file($workflow)) {
        $files['.github/workflows/lighthouse.yml'] = (string)file_get_contents($workflow);
    }
    return $files;
}

/**
 * Create the private repo and commit the starter files, then link the course.
 * Runs in the worker (holds the GitHub token). Idempotency + partial-failure
 * handling mirror the folder→repo conversion path.
 *
 * Reads use $db. The final course-link UPDATE uses $writeDb when supplied — the
 * worker passes its fresh finalize connection so the most important write (the
 * repo already exists by then) runs on a connection that has done no prior reads
 * and so can't carry a stale WAL read snapshot. Defaults to $db for direct
 * callers/tests. See processCourseRepoConversions() and the 2026-06-24 incident.
 *
 * @param array{name: string, email: string}|null $author Commit author for the
 *        starter-file commits (the requesting human, resolved by the worker
 *        from the job's requested_by); null = token identity.
 * @return array{type:string,message:string,repo_url?:string}
 */
function createCourseRepoWithScaffold(PDO $db, string $courseId, ?PDO $writeDb = null, ?array $author = null): array
{
    $stmt = $db->prepare(
        "SELECT c.*, m.name AS model_name, m.repo_template AS repo_template, m.default_publish_target AS model_publish_target
           FROM courses c LEFT JOIN completion_models m ON m.slug = c.completion_model
          WHERE c.course_id = ?"
    );
    $stmt->execute([$courseId]);
    $course = $stmt->fetch(PDO::FETCH_ASSOC);
    // Release the read cursor immediately. In WAL mode an open cursor pins this
    // connection's read snapshot; holding it across the (slow) GitHub calls below
    // means a concurrent write elsewhere makes our later course-link UPDATE fail
    // with an un-retryable SQLITE_BUSY_SNAPSHOT ("database is locked").
    $stmt->closeCursor();
    if ($course === false) {
        return ['type' => 'danger', 'message' => 'Course not found.'];
    }
    if (trim((string)($course['repository_url'] ?? '')) !== '') {
        return ['type' => 'danger', 'message' => 'This course already has a repository URL.'];
    }

    $template = trim((string)($course['repo_template'] ?? ''));
    if ($template === '') {
        $label = (string)($course['model_name'] ?? $course['completion_model'] ?? 'this model');
        return ['type' => 'danger', 'message' => "The completion model “{$label}” does not define a repository template."];
    }

    $config = getGitHubConfig();
    if (!$config || empty($config['org'])) {
        return ['type' => 'danger', 'message' => 'GitHub is not configured. Set the org and token in Settings → GitHub.'];
    }
    $org = (string)$config['org'];

    $repoName = courseScaffoldRepoName($course);
    if (!courseConvertValidRepoName($repoName)) {
        return ['type' => 'danger', 'message' => 'Could not derive a valid repository name from the course.'];
    }

    // GitHub html_urls are deterministic, so we can name the repo before creating
    // it — and use that to tell apart "resume our orphan" from "real collision".
    $repoUrl = 'https://github.com/' . $org . '/' . $repoName;
    $resume = false;
    if (githubRepoExists($org, $repoName)) {
        // Compare case-insensitively: GitHub treats org/repo names case-insensitively
        // and stores the org's canonical login casing in repository_url.
        $own = $db->prepare("SELECT course_id FROM courses WHERE LOWER(repository_url) = LOWER(?) AND course_id <> ?");
        $own->execute([$repoUrl, $courseId]);
        $otherOwner = $own->fetchColumn();
        $own->closeCursor();
        if ($otherOwner !== false) {
            return ['type' => 'danger', 'message' => "A repository named “{$repoName}” already exists in {$org} and is linked to another course. Rename this course or delete the repo, then retry."];
        }
        // No course tracks it. Only adopt it if it actually looks like one of our
        // scaffolds — its README carries our marker — so we never clobber an
        // unrelated pre-existing repo that merely shares the derived name. A genuine
        // orphan from a prior partial run of THIS course committed the README before
        // its link write failed (the 2026-06-09 incident), so the marker is present.
        $existingReadme = githubGetFileFresh($org, $repoName, 'README.md', 'main');
        $looksOurs = !empty($existingReadme['ok'])
            && strpos((string)($existingReadme['data']['content'] ?? ''), COURSE_SCAFFOLD_README_MARKER) !== false;
        if (!$looksOurs) {
            return ['type' => 'danger', 'message' => "A repository named “{$repoName}” already exists in {$org} but doesn’t look like an LSApp course repository. Delete it or rename the course, then retry."];
        }
        // An orphan from a prior partial scaffold of THIS course — resume below:
        // re-commit the files (upsert) and link, rather than rejecting the retry.
        $resume = true;
    }

    $model = ['name' => (string)($course['model_name'] ?? ''), 'repo_template' => $template];
    $files = scaffoldFileSet($db, $course, $model);
    if ($files === []) {
        return ['type' => 'danger', 'message' => "No starter template found for “{$template}”."];
    }

    if (!$resume) {
        $description = trim((string)($course['course_description'] ?? ''));
        $repoDescription = $description !== '' ? mb_substr($description, 0, 250) : (string)($course['course_name'] ?? $repoName);

        $created = githubCreateOrgRepo($org, $repoName, $repoDescription, true, false);
        if (empty($created['ok'])) {
            return ['type' => 'danger', 'message' => 'Could not create the repository: ' . (string)($created['message'] ?? 'unknown error') . '.'];
        }
        $repoUrl = (string)($created['data']['html_url'] ?? $repoUrl);
    }

    // Commit the starter files. On a fresh repo they do not exist yet (sha = null →
    // create; the first PUT also creates the default branch, main). On a resume they
    // may already be present, so fetch each file's current sha and update in place —
    // a create would 422 on an existing path.
    foreach (['README.md', 'index.php', 'styles.css', '.github/workflows/lighthouse.yml'] as $path) {
        if (!isset($files[$path])) {
            continue;
        }
        $sha = null;
        if ($resume) {
            $existing = githubGetFileFresh($org, $repoName, $path, 'main');
            if (!empty($existing['ok'])) {
                $sha = (string)($existing['data']['sha'] ?? '') ?: null;
            }
        }
        $written = githubWriteFile($org, $repoName, $path, $files[$path], 'Scaffold: add ' . $path, $sha, 'main', $author);
        if (empty($written['ok'])) {
            $fail = courseConvertPartialFailure($repoUrl, 'committing ' . $path . ' failed (' . (string)($written['message'] ?? 'unknown error') . ')');
            $fail['repo_url'] = $repoUrl;
            return $fail;
        }
    }

    // Link the course + pre-fill the publish target from the model default. The
    // audited UPDATE can contend with the scheduler's WAL writer — retry on lock.
    // Issue it on $writeDb (the worker's fresh connection) rather than the shared
    // read connection so a stale read snapshot can't turn a retryable SQLITE_BUSY
    // into an un-retryable SQLITE_BUSY_SNAPSHOT.
    $linkDb = $writeDb ?? $db;
    $publishTarget = in_array($course['model_publish_target'] ?? '', ['private', 'public'], true)
        ? (string)$course['model_publish_target']
        : null;
    try {
        courseConvertWriteWithRetry(function () use ($linkDb, $courseId, $repoUrl, $publishTarget) {
            $upd = $linkDb->prepare(
                "UPDATE courses
                    SET repository_url = :url,
                        repo_publish_target = COALESCE(repo_publish_target, :pt)
                  WHERE course_id = :id"
            );
            $upd->execute([':url' => $repoUrl, ':pt' => $publishTarget, ':id' => $courseId]);
        });
    } catch (\Throwable $e) {
        $fail = courseConvertPartialFailure($repoUrl, 'the course could not be linked to it (' . $e->getMessage() . ')');
        $fail['repo_url'] = $repoUrl;
        return $fail;
    }

    $verb = $resume ? 'Linked the existing repository' : 'Created and scaffolded';
    return ['type' => 'success', 'message' => "{$verb} {$repoUrl}.", 'repo_url' => $repoUrl];
}

/**
 * Queue a scaffold job. Admin-initiated → 'pending'; requester opt-in →
 * 'awaiting_approval' (promoted later by an admin).
 *
 * @return array{type:string,message:string}
 */
function enqueueCourseRepoScaffold(PDO $db, string $courseId, string $status = 'pending', ?string $requestedBy = null): array
{
    $status = in_array($status, ['pending', 'awaiting_approval'], true) ? $status : 'pending';

    $stmt = $db->prepare(
        "SELECT c.course_name, c.repository_url, m.repo_template
           FROM courses c LEFT JOIN completion_models m ON m.slug = c.completion_model
          WHERE c.course_id = ?"
    );
    $stmt->execute([$courseId]);
    $course = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($course === false) {
        return ['type' => 'danger', 'message' => 'Course not found.'];
    }
    if (trim((string)($course['repository_url'] ?? '')) !== '') {
        return ['type' => 'danger', 'message' => 'This course already has a repository URL.'];
    }
    if (trim((string)($course['repo_template'] ?? '')) === '') {
        return ['type' => 'warning', 'message' => 'The selected completion model does not create a repository.'];
    }

    $existing = $db->prepare(
        "SELECT COUNT(*) FROM course_repo_conversion_jobs
          WHERE course_id = ? AND job_type = 'scaffold' AND status IN ('pending', 'running', 'awaiting_approval')"
    );
    $existing->execute([$courseId]);
    if ((int)$existing->fetchColumn() > 0) {
        return ['type' => 'warning', 'message' => 'A repository for this course is already requested or in progress.'];
    }

    $repoName = courseScaffoldRepoName($course);
    if (!courseConvertValidRepoName($repoName)) {
        return ['type' => 'danger', 'message' => 'Could not derive a valid repository name from the course.'];
    }

    $ins = $db->prepare(
        "INSERT INTO course_repo_conversion_jobs (course_id, repo_name, description, requested_by, job_type, status)
         VALUES (?, ?, NULL, ?, 'scaffold', ?)"
    );
    $ins->execute([$courseId, $repoName, $requestedBy, $status]);

    if ($status === 'awaiting_approval') {
        return ['type' => 'success', 'message' => 'A GitHub repository will be created for this course once an admin approves it.'];
    }
    return ['type' => 'success', 'message' => "Queued repository “{$repoName}” — you'll get an email when it's ready."];
}

/**
 * Promote a requester's deferred scaffold job (awaiting_approval → pending).
 *
 * @return array{type:string,message:string}
 */
function promoteScaffoldJob(PDO $db, int $jobId): array
{
    $upd = $db->prepare(
        "UPDATE course_repo_conversion_jobs SET status = 'pending'
          WHERE id = ? AND job_type = 'scaffold' AND status = 'awaiting_approval'"
    );
    $upd->execute([$jobId]);
    if ($upd->rowCount() === 0) {
        return ['type' => 'warning', 'message' => 'No pending repository request to approve.'];
    }
    return ['type' => 'success', 'message' => "Repository creation queued — you'll get an email when it's ready."];
}

/**
 * The most recent scaffold job for a course (for status display), or null.
 *
 * @return array<string,mixed>|null
 */
function latestCourseRepoScaffold(PDO $db, string $courseId): ?array
{
    $stmt = $db->prepare(
        "SELECT * FROM course_repo_conversion_jobs
          WHERE course_id = ? AND job_type = 'scaffold' ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}
