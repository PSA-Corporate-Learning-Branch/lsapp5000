<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Phase B — course repo scaffolding. Covers the orchestrator
 * (createCourseRepoWithScaffold), README composition, the enqueue/promote
 * helpers, and — the focus of this slice — the shared worker dispatching a
 * job_type='scaffold' job to the orchestrator and notifying via the scaffold
 * email templates rather than the convert ones.
 *
 * GitHub is mocked via the $GLOBALS['__github_http_hook'] HTTP seam; the starter
 * template files on disk (includes/course_templates/) are read for real.
 */
class CourseRepoScaffoldServiceTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/app_settings.php';
        require_once __DIR__ . '/../../includes/github_client.php';
        require_once __DIR__ . '/../../includes/course_repo_convert_service.php';
        require_once __DIR__ . '/../../includes/course_repo_scaffold_service.php';

        $GLOBALS['db'] = $this->db;
        $GLOBALS['__github_http_hook'] = null;

        // getGitHubConfig() is called directly by the orchestrator (for the org),
        // so it must return a usable config even with the HTTP layer mocked.
        setAppSetting('github_api_token_encrypted', 'fake');
        setAppSetting('github_org', 'PSA-Corporate-Learning-Branch');
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        parent::tearDown();
    }

    // --- composeCourseReadme -------------------------------------------------

    public function testComposeReadmeSubstitutesAllPlaceholders(): void
    {
        $this->db->exec("INSERT INTO delivery_methods (name) VALUES ('Online — Self-paced')");
        $dmId = (int)$this->db->lastInsertId();
        $this->insertCourse('C1', 'Privacy 101', 'simple', 'Learn the basics.', $dmId);
        $this->addTeamMember('C1', 'Jane Smith', 'Facilitator');

        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'C1'")->fetch();
        $model = $this->model('simple');
        $readme = composeCourseReadme($this->db, $course, $model);

        $this->assertStringContainsString('# Privacy 101', $readme);
        $this->assertStringContainsString('Simple / Self-paced', $readme);     // {{COURSE_MODEL}} = model name
        $this->assertStringContainsString('Online — Self-paced', $readme);     // {{DELIVERY_METHOD}}
        $this->assertStringContainsString('`C1`', $readme);                    // {{COURSE_ID}}
        $this->assertStringContainsString('Learn the basics.', $readme);       // {{COURSE_DESCRIPTION}}
        $this->assertStringContainsString('**Jane Smith** — Facilitator', $readme); // {{COURSE_TEAM}}
        $this->assertStringNotContainsString('{{', $readme, 'no placeholder may survive');
    }

    public function testComposeReadmeHandlesEmptyTeamAndDescription(): void
    {
        $this->insertCourse('C1', 'Bare Course', 'simple', null, null);

        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'C1'")->fetch();
        $readme = composeCourseReadme($this->db, $course, $this->model('simple'));

        $this->assertStringContainsString('No description provided.', $readme);
        $this->assertStringContainsString('_No team members assigned._', $readme);
        $this->assertStringNotContainsString('{{', $readme);
    }

    // --- template growth: shared stylesheet + Advanced template --------------

    public function testScaffoldFileSetInjectsSharedStylesheet(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);
        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'C1'")->fetch();

        $files = scaffoldFileSet($this->db, $course, $this->model('simple'));

        // The shared stylesheet ships with every scaffold, injected verbatim ...
        $this->assertArrayHasKey('styles.css', $files);
        $this->assertStringContainsString(':root', $files['styles.css']);
        $this->assertStringContainsString('focus-visible', $files['styles.css']);
        // ... and the landing page links it, with every placeholder substituted
        // (the HTML-escaped path is distinct from the README's raw path).
        $this->assertStringContainsString('styles.css', $files['index.php']);
        $this->assertStringContainsString('Test Course', $files['index.php']);
        $this->assertStringNotContainsString('{{', $files['index.php']);
    }

    public function testAdvancedModelScaffoldsFromItsOwnTemplate(): void
    {
        $model = $this->model('advanced');
        // The Advanced model now has a distinct template, not a reuse of 'simple'.
        $this->assertSame('advanced', $model['repo_template']);

        $this->insertCourse('C1', 'Advanced Course', 'advanced', 'Desc', null);
        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'C1'")->fetch();

        $readme = composeCourseReadme($this->db, $course, $model);
        $this->assertStringContainsString('Advanced / Requirements', $readme);
        // Advanced-specific guidance the 'simple' template does not carry.
        $this->assertStringContainsString('SCORM', $readme);
        $this->assertStringNotContainsString('{{', $readme);

        // The advanced landing page is its own too — not the 'simple' one — and
        // substitutes cleanly.
        $files = scaffoldFileSet($this->db, $course, $model);
        $this->assertStringContainsString('completion requirements', $files['index.php']);
        $this->assertStringContainsString('styles.css', $files['index.php']);
        $this->assertStringNotContainsString('{{', $files['index.php']);
    }

    public function testBlankCourseNameFallsBackSoTitleAndHeadingAreNotEmpty(): void
    {
        // course_name is nullable; a blank name must not yield an empty <title> or
        // <h1> (both are hard Lighthouse accessibility failures the template promises
        // to pass).
        $this->insertCourse('C7', '', 'simple', 'Desc', null);
        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'C7'")->fetch();

        $files = scaffoldFileSet($this->db, $course, $this->model('simple'));

        $this->assertStringNotContainsString('<title></title>', $files['index.php']);
        $this->assertStringNotContainsString('<h1></h1>', $files['index.php']);
        $this->assertStringContainsString('Course C7', $files['index.php']);
    }

    // --- createCourseRepoWithScaffold ----------------------------------------

    public function testScaffoldCreatesRepoCommitsTemplateAndLinksCourse(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);
        $puts = [];
        $GLOBALS['__github_http_hook'] = $this->happyHook(
            'https://github.com/PSA-Corporate-Learning-Branch/test-course',
            $puts
        );

        $result = createCourseRepoWithScaffold($this->db, 'C1');

        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/test-course', $result['repo_url']);

        // All four starter files are committed (README, landing page, shared
        // stylesheet, and the Lighthouse workflow).
        $this->assertCount(4, $puts);
        $joined = implode("\n", $puts);
        $this->assertStringContainsString('README.md', $joined);
        $this->assertStringContainsString('index.php', $joined);
        $this->assertStringContainsString('styles.css', $joined);
        $this->assertStringContainsString('lighthouse.yml', $joined);

        // Course is linked and the publish target is pre-filled from the model.
        $row = $this->db->query("SELECT repository_url, repo_publish_target FROM courses WHERE course_id = 'C1'")->fetch();
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/test-course', $row['repository_url']);
        $this->assertSame('private', $row['repo_publish_target']); // simple model default
    }

    public function testScaffoldPassesAuthorToFileCommits(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);
        $putBodies = [];
        $GLOBALS['__github_http_hook'] = function ($m, $u, $h, $b) use (&$putBodies): array {
            if ($m === 'GET' && strpos($u, '/contents/') === false) {
                return ['status' => 404, 'body' => '', 'curl_errno' => 0];
            }
            if ($m === 'POST') {
                return ['status' => 201, 'body' => json_encode(['html_url' => 'https://github.com/org/test-course']), 'curl_errno' => 0];
            }
            if ($m === 'PUT') {
                $putBodies[] = json_decode((string)$b, true);
                return ['status' => 201, 'body' => json_encode([
                    'content' => ['sha' => 's'], 'commit' => ['sha' => 'c'],
                ]), 'curl_errno' => 0];
            }
            return ['status' => 500, 'body' => '', 'curl_errno' => 0];
        };

        $author = ['name' => 'Jane Doe', 'email' => '9+jdoe-direct@users.noreply.github.com'];
        $result = createCourseRepoWithScaffold($this->db, 'C1', null, $author);

        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertNotEmpty($putBodies);
        foreach ($putBodies as $body) {
            $this->assertSame($author, $body['author']);
        }
    }

    public function testScaffoldPartialFailureLeavesCourseUnlinked(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);
        // Repo creates, but the first file commit fails.
        $GLOBALS['__github_http_hook'] = function ($m, $u, $h, $b): array {
            if ($m === 'GET' && strpos($u, '/contents/') === false) {
                return ['status' => 404, 'body' => '', 'curl_errno' => 0];
            }
            if ($m === 'POST' && strpos($u, '/repos') !== false) {
                return ['status' => 201, 'body' => json_encode(['html_url' => 'https://github.com/org/test-course']), 'curl_errno' => 0];
            }
            return ['status' => 500, 'body' => json_encode(['message' => 'boom']), 'curl_errno' => 0]; // PUT fails
        };

        $result = createCourseRepoWithScaffold($this->db, 'C1');

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('was created but', $result['message']);
        $this->assertSame('https://github.com/org/test-course', $result['repo_url']);
        $this->assertNull(
            $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn(),
            'course must not be linked on a partial failure'
        );
    }

    public function testScaffoldResumesWhenRepoExistsButCourseUnlinked(): void
    {
        // The exact partial-failure shape from the prod incident: the repo (and its
        // files) already exist from a prior run whose course-link write lost a lock
        // race. A retry must RESUME — re-commit (upsert) the files and link — not
        // reject, and must not re-create the repo.
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);
        $createCalls = 0;
        $puts = [];
        $putBodies = [];
        $GLOBALS['__github_http_hook'] = function ($m, $u, $h, $b) use (&$createCalls, &$puts, &$putBodies): array {
            if ($m === 'POST' && strpos($u, '/orgs/') !== false) {              // create repo
                $createCalls++;
                return ['status' => 201, 'body' => json_encode(['html_url' => 'x']), 'curl_errno' => 0];
            }
            if ($m === 'GET' && strpos($u, '/contents/') !== false) {           // existing file → marked README (provenance) + sha for upsert
                return ['status' => 200, 'body' => json_encode(['content' => base64_encode("# Test Course\n\nScaffolded by LSApp on 2026-06-09."), 'sha' => 'existingsha', 'size' => 40]), 'curl_errno' => 0];
            }
            if ($m === 'GET') {                                                 // repo existence check → exists
                return ['status' => 200, 'body' => json_encode(['full_name' => 'org/test-course']), 'curl_errno' => 0];
            }
            if ($m === 'PUT' && strpos($u, '/contents/') !== false) {           // commit (update in place)
                $puts[] = $u;
                $putBodies[] = (string)$b;
                return ['status' => 200, 'body' => json_encode(['content' => ['sha' => 'newsha'], 'commit' => ['sha' => 'c']]), 'curl_errno' => 0];
            }
            return ['status' => 500, 'body' => '', 'curl_errno' => 0];
        };

        $result = createCourseRepoWithScaffold($this->db, 'C1');

        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame(0, $createCalls, 'must NOT re-create a repo that already exists');
        $this->assertCount(4, $puts, 'commits the four starter files on resume');
        $this->assertStringContainsString('existingsha', implode("\n", $putBodies), 'upserts with the existing file sha');
        $this->assertSame(
            'https://github.com/PSA-Corporate-Learning-Branch/test-course',
            $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn()
        );
    }

    public function testScaffoldRejectsExistingRepoThatIsNotOurs(): void
    {
        // A repo of the derived name exists and no course tracks it, but its README
        // carries no LSApp marker — an unrelated repo we must not adopt or clobber.
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);
        $puts = [];
        $GLOBALS['__github_http_hook'] = function ($m, $u, $h, $b) use (&$puts): array {
            if ($m === 'GET' && strpos($u, '/contents/') !== false) {           // README has no marker
                return ['status' => 200, 'body' => json_encode(['content' => base64_encode('# Some other project'), 'sha' => 's', 'size' => 20]), 'curl_errno' => 0];
            }
            if ($m === 'GET') {                                                 // repo exists
                return ['status' => 200, 'body' => json_encode(['full_name' => 'org/test-course']), 'curl_errno' => 0];
            }
            if ($m === 'PUT') {
                $puts[] = $u;
                return ['status' => 200, 'body' => '{}', 'curl_errno' => 0];
            }
            return ['status' => 500, 'body' => '', 'curl_errno' => 0];
        };

        $result = createCourseRepoWithScaffold($this->db, 'C1');

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString("doesn’t look like", $result['message']);
        $this->assertCount(0, $puts, 'must not write into an unrelated repo');
        $this->assertNull($this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn());
    }

    public function testScaffoldRejectsWhenRepoOwnedByAnotherCourse(): void
    {
        // A repo of the same derived name exists AND a different course is linked to
        // it — a genuine name collision, not our orphan. Don't touch it.
        $this->insertCourse('C2', 'Test Course', 'simple', null, null, 'https://github.com/PSA-Corporate-Learning-Branch/test-course');
        $this->insertCourse('C1', 'Test Course', 'simple', null, null);
        $GLOBALS['__github_http_hook'] = fn ($m, $u, $h, $b): array =>
            ['status' => 200, 'body' => json_encode(['full_name' => 'org/test-course']), 'curl_errno' => 0];

        $result = createCourseRepoWithScaffold($this->db, 'C1');

        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('another course', $result['message']);
        $this->assertNull($this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn());
    }

    public function testScaffoldRejectsCourseThatAlreadyHasRepo(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', null, null, 'https://github.com/org/existing');
        $result = createCourseRepoWithScaffold($this->db, 'C1');
        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('already has a repository', $result['message']);
    }

    public function testScaffoldRejectsModelWithoutTemplate(): void
    {
        $this->insertCourse('C1', 'Test Course', 'undefined', null, null); // undefined has repo_template = NULL
        $result = createCourseRepoWithScaffold($this->db, 'C1');
        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('does not define a repository template', $result['message']);
    }

    // --- enqueue / promote ---------------------------------------------------

    public function testEnqueueInsertsPendingScaffoldJob(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', null, null);
        $result = enqueueCourseRepoScaffold($this->db, 'C1', 'pending', 'ahaggett');

        $this->assertSame('success', $result['type'], $result['message']);
        $job = $this->db->query("SELECT * FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('pending', $job['status']);
        $this->assertSame('scaffold', $job['job_type']);
        $this->assertSame('test-course', $job['repo_name']);
        $this->assertSame('ahaggett', $job['requested_by']);
    }

    public function testEnqueueDeferredRecordsAwaitingApproval(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', null, null);
        $result = enqueueCourseRepoScaffold($this->db, 'C1', 'awaiting_approval', 'requester');
        $this->assertSame('success', $result['type']);
        $this->assertSame('awaiting_approval', $this->db->query("SELECT status FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetchColumn());
    }

    public function testEnqueueDupGuardBlocksSecond(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', null, null);
        $this->assertSame('success', enqueueCourseRepoScaffold($this->db, 'C1')['type']);
        $this->assertSame('warning', enqueueCourseRepoScaffold($this->db, 'C1')['type']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetchColumn());
    }

    public function testEnqueueRejectsModelWithoutTemplate(): void
    {
        $this->insertCourse('C1', 'Test Course', 'undefined', null, null);
        $result = enqueueCourseRepoScaffold($this->db, 'C1');
        $this->assertSame('warning', $result['type']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM course_repo_conversion_jobs")->fetchColumn());
    }

    public function testPromotePromotesAwaitingApprovalToPending(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', null, null);
        enqueueCourseRepoScaffold($this->db, 'C1', 'awaiting_approval', 'requester');
        $jobId = (int)$this->db->query("SELECT id FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetchColumn();

        $result = promoteScaffoldJob($this->db, $jobId);
        $this->assertSame('success', $result['type']);
        $this->assertSame('pending', $this->db->query("SELECT status FROM course_repo_conversion_jobs WHERE id = {$jobId}")->fetchColumn());

        // Second promote is a no-op (already pending).
        $this->assertSame('warning', promoteScaffoldJob($this->db, $jobId)['type']);
    }

    public function testLatestScaffoldAndConversionDoNotCrossContaminate(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', null, null);
        enqueueCourseRepoScaffold($this->db, 'C1', 'pending', null);

        // The scaffold job is visible to the scaffold lookup …
        $this->assertNotNull(latestCourseRepoScaffold($this->db, 'C1'));
        $this->assertSame('scaffold', latestCourseRepoScaffold($this->db, 'C1')['job_type']);
        // … but never to the convert lookup.
        $this->assertNull(latestCourseRepoConversion($this->db, 'C1'));
    }

    // --- worker dispatch (the engine branch) --------------------------------

    public function testWorkerRunsScaffoldJobAndLinksCourse(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);
        enqueueCourseRepoScaffold($this->db, 'C1', 'pending', null);
        $puts = [];
        $GLOBALS['__github_http_hook'] = $this->happyHook('https://github.com/org/test-course', $puts);

        $stats = processCourseRepoConversions($this->db, 5);

        $this->assertSame(1, $stats['done'], implode('; ', $stats['errors']));
        $this->assertSame(0, $stats['error']);

        $job = $this->db->query("SELECT status, repo_url FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch();
        $this->assertSame('done', $job['status']);
        $this->assertSame('https://github.com/org/test-course', $job['repo_url']);
        $this->assertSame('https://github.com/org/test-course', $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn());
    }

    public function testWorkerAttributesScaffoldCommitsToRequestor(): void
    {
        // The requestor is captured on the job row at enqueue time; the worker
        // (which runs later, with no session) must resolve them into a commit
        // author so the scaffold commits are credited to the human, not the PAT.
        $this->db->exec(
            "INSERT INTO people (idir, name, github_handle) VALUES ('JDOE', 'Jane Doe', 'jdoe-scaf')"
        );
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);
        enqueueCourseRepoScaffold($this->db, 'C1', 'pending', 'JDOE');

        $putBodies = [];
        $GLOBALS['__github_http_hook'] = function ($m, $u, $h, $b) use (&$putBodies): array {
            if ($m === 'GET' && strpos($u, '/users/') !== false) {
                return ['status' => 200, 'body' => json_encode(['id' => 42, 'login' => 'jdoe-scaf']), 'curl_errno' => 0];
            }
            if ($m === 'GET' && strpos($u, '/contents/') === false) {
                return ['status' => 404, 'body' => '', 'curl_errno' => 0];
            }
            if ($m === 'POST') {
                return ['status' => 201, 'body' => json_encode(['html_url' => 'https://github.com/org/test-course']), 'curl_errno' => 0];
            }
            if ($m === 'PUT') {
                $putBodies[] = json_decode((string)$b, true);
                return ['status' => 201, 'body' => json_encode([
                    'content' => ['sha' => 's'], 'commit' => ['sha' => 'c'],
                ]), 'curl_errno' => 0];
            }
            return ['status' => 500, 'body' => '', 'curl_errno' => 0];
        };

        $stats = processCourseRepoConversions($this->db, 5);

        $this->assertSame(1, $stats['done'], implode('; ', $stats['errors']));
        $this->assertNotEmpty($putBodies);
        foreach ($putBodies as $body) {
            $this->assertSame(
                ['name' => 'Jane Doe', 'email' => '42+jdoe-scaf@users.noreply.github.com'],
                $body['author']
            );
        }
    }

    public function testWorkerDoesNotClaimAwaitingApprovalJob(): void
    {
        $this->insertCourse('C1', 'Test Course', 'simple', null, null);
        enqueueCourseRepoScaffold($this->db, 'C1', 'awaiting_approval', 'requester');

        $stats = processCourseRepoConversions($this->db, 5);

        $this->assertSame(0, $stats['done']);
        $this->assertSame(0, $stats['error']);
        $this->assertSame('awaiting_approval', $this->db->query("SELECT status FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetchColumn());
    }

    public function testWorkerNotifiesViaScaffoldTemplateOnFailure(): void
    {
        $this->db->prepare("INSERT INTO people (idir, name, email, status) VALUES (?, ?, ?, 'Active')")
            ->execute(['ahaggett', 'Allan', 'allan@gov.bc.ca']);
        $this->insertCourse('C1', 'Test Course', 'simple', null, null);
        enqueueCourseRepoScaffold($this->db, 'C1', 'pending', 'ahaggett');
        // Repo creation fails outright → scaffold job errors.
        $GLOBALS['__github_http_hook'] = function ($m, $u, $h, $b): array {
            if ($m === 'GET' && strpos($u, '/contents/') === false) {
                return ['status' => 404, 'body' => '', 'curl_errno' => 0];
            }
            return ['status' => 422, 'body' => json_encode(['message' => 'name taken']), 'curl_errno' => 0];
        };

        $stats = processCourseRepoConversions($this->db, 5);
        $this->assertSame(1, $stats['error']);

        $subject = $this->db->query("SELECT subject FROM email_queue WHERE recipient_email = 'allan@gov.bc.ca'")->fetchColumn();
        $this->assertNotFalse($subject, 'a notification email should be queued');
        // Scaffold failure subject is "…creation failed", distinct from the
        // convert pair's "…conversion failed" — proves the job_type branch.
        $this->assertStringContainsString('creation failed', (string)$subject);
        $this->assertStringNotContainsString('conversion failed', (string)$subject);
    }

    public function testWorkerFinalizesAndNotifiesViaInjectedConnection(): void
    {
        // Fix #2: finalize + notify must run on the injected connection (not the main
        // $db the orchestrator can degrade in a lock storm). Prove it by recording the
        // SQL the injected connection prepares — routing those writes back through $db
        // would leave these markers absent (mutation-resistant).
        $this->db->exec('PRAGMA journal_mode = WAL'); // match prod; readers don't block the second writer
        $this->db->prepare("INSERT INTO people (idir, name, email, status) VALUES (?, ?, ?, 'Active')")
            ->execute(['ahaggett', 'Allan', 'allan@gov.bc.ca']);
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);
        enqueueCourseRepoScaffold($this->db, 'C1', 'pending', 'ahaggett');
        $puts = [];
        $GLOBALS['__github_http_hook'] = $this->happyHook('https://github.com/org/test-course', $puts);

        $spy = new class ('sqlite:' . $this->dbPath()) extends \PDO {
            /** @var string[] */
            public array $prepared = [];
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->prepared[] = $query;
                return parent::prepare($query, $options);
            }
        };
        $spy->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $spy->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $spy->exec('PRAGMA journal_mode = WAL');
        $spy->exec('PRAGMA busy_timeout = 5000');
        $spy->sqliteCreateFunction('audit_actor', fn (): string => 'cli', 0);
        $spy->sqliteCreateFunction('audit_ip', fn (): string => 'cli', 0);
        $spy->sqliteCreateFunction('audit_diff', fn (?string $o, ?string $n): ?string => null, 2);

        $stats = processCourseRepoConversions($this->db, 5, ['finalize_db_factory' => fn (): \PDO => $spy]);

        $this->assertSame(1, $stats['done'], implode('; ', $stats['errors']));
        // The finalize (job-status) write AND the notification (email-queue) write
        // went through the INJECTED connection — proven by the SQL it prepared.
        $preparedSql = implode("\n", $spy->prepared);
        $this->assertStringContainsString('UPDATE course_repo_conversion_jobs SET status', $preparedSql);
        $this->assertStringContainsString('INSERT INTO email_queue', $preparedSql);
        // … and the outcomes landed.
        $this->assertSame('done', $this->db->query("SELECT status FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetchColumn());
        $this->assertSame('https://github.com/org/test-course', $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn());
        $this->assertNotFalse($this->db->query("SELECT subject FROM email_queue WHERE recipient_email = 'allan@gov.bc.ca'")->fetchColumn());
    }

    /**
     * Regression (prod 2026-06-24, first external course request): the course-link
     * UPDATE is the single most important write — by the time it runs the GitHub
     * repo already exists — yet the worker issued it on the SHARED orchestrator
     * connection ($db): the one the claim path ran on and that was held across the
     * slow GitHub calls. In WAL mode that connection can carry a read snapshot that
     * goes stale when another connection commits mid-flight; the link UPDATE then
     * fails with an un-retryable SQLITE_BUSY_SNAPSHOT ("database is locked") and the
     * course is left unlinked despite the repo existing — exactly the reported
     * "repository was created but the course could not be linked" failure.
     *
     * The fix routes that write through the fresh finalize connection (it has done
     * no prior reads, so it can never carry a stale snapshot — only a plain,
     * retryable SQLITE_BUSY). Prove it where the existing snapshot test can't: the
     * existing one calls the engine directly and so never exercises the claim path
     * on $db. Here we drive the FULL worker, fire a concurrent write during the
     * GitHub calls, and assert the link UPDATE was prepared on the INJECTED
     * connection (revert the fix → it routes back through $db and this marker is
     * absent — mutation-resistant) and that the course is actually linked.
     */
    public function testWorkerLinksCourseViaInjectedConnectionUnderConcurrentWrite(): void
    {
        $this->db->exec('PRAGMA journal_mode = WAL'); // match prod; the second writer doesn't block readers
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);
        enqueueCourseRepoScaffold($this->db, 'C1', 'pending', null);

        // A second connection writes mid-flight (during the create POST) to advance
        // the WAL past any snapshot the orchestrator connection is holding.
        $other = new \PDO('sqlite:' . $this->dbPath());
        $other->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $other->exec('PRAGMA busy_timeout = 3000');

        $bumped = false;
        $GLOBALS['__github_http_hook'] = function (string $m, string $u, array $h, ?string $b) use ($other, &$bumped): array {
            if ($m === 'GET' && strpos($u, '/contents/') === false) {
                return ['status' => 404, 'body' => '', 'curl_errno' => 0]; // repo absent
            }
            if ($m === 'POST' && strpos($u, '/repos') !== false) {
                // Advance the WAL from another connection (trigger-free table → no
                // audit UDFs needed here).
                $other->exec("INSERT INTO course_repo_conversion_jobs (course_id, repo_name, job_type, status) VALUES ('ZZ', 'zz', 'convert', 'done')");
                $bumped = true;
                return ['status' => 201, 'body' => json_encode(['html_url' => 'https://github.com/org/test-course']), 'curl_errno' => 0];
            }
            if ($m === 'PUT' && strpos($u, '/contents/') !== false) {
                return ['status' => 201, 'body' => json_encode(['content' => ['sha' => 's'], 'commit' => ['sha' => 'c']]), 'curl_errno' => 0];
            }
            return ['status' => 500, 'body' => '', 'curl_errno' => 0];
        };

        // Injected finalize connection that records the SQL it prepares.
        $spy = new class ('sqlite:' . $this->dbPath()) extends \PDO {
            /** @var string[] */
            public array $prepared = [];
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->prepared[] = $query;
                return parent::prepare($query, $options);
            }
        };
        $spy->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $spy->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $spy->exec('PRAGMA journal_mode = WAL');
        $spy->exec('PRAGMA busy_timeout = 5000');
        $spy->sqliteCreateFunction('audit_actor', fn (): string => 'cli', 0);
        $spy->sqliteCreateFunction('audit_ip', fn (): string => 'cli', 0);
        $spy->sqliteCreateFunction('audit_diff', fn (?string $o, ?string $n): ?string => null, 2);

        $stats = processCourseRepoConversions($this->db, 5, ['finalize_db_factory' => fn (): \PDO => $spy]);

        $this->assertTrue($bumped, 'the concurrent write should have fired during the GitHub calls');
        $this->assertSame(1, $stats['done'], implode('; ', $stats['errors']));

        // The course-link UPDATE went through the INJECTED connection, not the shared
        // orchestrator $db. "UPDATE courses" is prepared only by the link write — the
        // audit-trigger writes run inside SQLite, not via PDO::prepare.
        $this->assertStringContainsString('UPDATE courses', implode("\n", $spy->prepared));

        // … and the course is actually linked.
        $this->assertSame(
            'https://github.com/org/test-course',
            $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn()
        );
    }

    /**
     * Regression: the orchestrator must not hold a read snapshot open across the
     * (slow) GitHub calls. In WAL mode, if another connection writes during those
     * calls, a pinned read cursor makes the later course-link UPDATE fail with an
     * un-retryable SQLITE_BUSY_SNAPSHOT ("database is locked"), wedging the job.
     */
    public function testScaffoldSurvivesConcurrentWriteDuringGitHubCalls(): void
    {
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA busy_timeout = 3000');
        $this->insertCourse('C1', 'Test Course', 'simple', 'Desc', null);

        // A second connection to the same file that writes mid-flight (during the
        // create call) to advance the WAL and expose any pinned read snapshot.
        $other = new \PDO('sqlite:' . $this->dbPath());
        $other->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $other->exec('PRAGMA busy_timeout = 3000');

        $bumped = false;
        $GLOBALS['__github_http_hook'] = function (string $m, string $u, array $h, ?string $b) use ($other, &$bumped): array {
            if ($m === 'GET' && strpos($u, '/contents/') === false) {
                return ['status' => 404, 'body' => '', 'curl_errno' => 0];
            }
            if ($m === 'POST' && strpos($u, '/repos') !== false) {
                // Advance the WAL from another connection (trigger-free table, so
                // no audit UDFs are needed on this connection).
                $other->exec("INSERT INTO course_repo_conversion_jobs (course_id, repo_name, job_type, status) VALUES ('ZZ', 'zz', 'convert', 'done')");
                $bumped = true;
                return ['status' => 201, 'body' => json_encode(['html_url' => 'https://github.com/org/test-course']), 'curl_errno' => 0];
            }
            if ($m === 'PUT' && strpos($u, '/contents/') !== false) {
                return ['status' => 201, 'body' => json_encode(['content' => ['sha' => 's'], 'commit' => ['sha' => 'c']]), 'curl_errno' => 0];
            }
            return ['status' => 500, 'body' => '', 'curl_errno' => 0];
        };

        $result = createCourseRepoWithScaffold($this->db, 'C1');

        $this->assertTrue($bumped, 'the concurrent write should have fired during the GitHub calls');
        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame(
            'https://github.com/org/test-course',
            $this->db->query("SELECT repository_url FROM courses WHERE course_id = 'C1'")->fetchColumn()
        );
    }

    // --- helpers -------------------------------------------------------------

    private function insertCourse(string $id, string $name, string $model, ?string $desc, ?int $deliveryId, ?string $repoUrl = null): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO courses (course_id, course_name, completion_model, course_description, delivery_method_id, repository_url)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$id, $name, $model, $desc, $deliveryId, $repoUrl]);
    }

    private function addTeamMember(string $courseId, string $name, string $role): void
    {
        $this->db->prepare("INSERT INTO people (idir, name, status) VALUES (?, ?, 'Active')")
            ->execute([strtolower(str_replace(' ', '', $name)), $name]);
        $pid = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO courses_people (course_id, person_id, role, date) VALUES (?, ?, ?, date('now'))")
            ->execute([$courseId, $pid, $role]);
    }

    /** @return array<string,mixed> */
    private function model(string $slug): array
    {
        return $this->db->query("SELECT * FROM completion_models WHERE slug = '{$slug}'")->fetch();
    }

    /**
     * GitHub hook for a clean scaffold: repo absent, create succeeds, every file
     * commit succeeds. Captures the PUT (file commit) URLs into $puts.
     *
     * @param array<int,string> $puts
     */
    private function happyHook(string $htmlUrl, array &$puts): callable
    {
        return function (string $m, string $u, array $h, ?string $b) use ($htmlUrl, &$puts): array {
            if ($m === 'GET' && strpos($u, '/contents/') === false) {
                return ['status' => 404, 'body' => '', 'curl_errno' => 0]; // repo does not exist yet
            }
            if ($m === 'POST' && strpos($u, '/repos') !== false) {
                return ['status' => 201, 'body' => json_encode([
                    'html_url' => $htmlUrl, 'full_name' => 'org/test-course', 'default_branch' => 'main',
                ]), 'curl_errno' => 0];
            }
            if ($m === 'PUT' && strpos($u, '/contents/') !== false) {
                $puts[] = $u;
                return ['status' => 201, 'body' => json_encode([
                    'content' => ['sha' => 'filesha'], 'commit' => ['sha' => 'commitsha'],
                ]), 'curl_errno' => 0];
            }
            return ['status' => 500, 'body' => '', 'curl_errno' => 0];
        };
    }
}
