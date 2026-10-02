<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

/**
 * #525: settings/survey-course-sync.php — preview what the course survey sync
 * would add, and run it on demand.
 */
class SurveyCourseSyncPageTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    private const FORM_ID = 'cccccccc-1111-2222-3333-444444444444';

    private string $surveyDatabaseFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 2, Super = '1' WHERE IDIR = 'TEST002'");
        $this->db->prepare("INSERT INTO courses (course_id, status, course_name, chefs_form_id) VALUES (?, 'Active', ?, ?)")
            ->execute(['SVSYNC1', 'Survey Sync Course', self::FORM_ID]);

        $this->surveyDatabaseFile = sys_get_temp_dir() . '/lsapp-survey-' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->surveysDb()->exec("CREATE TABLE surveys (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            form_id TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'pending',
            course_id TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
        )");
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ([$this->surveyDatabaseFile, $this->surveyDatabaseFile . '-wal', $this->surveyDatabaseFile . '-shm'] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    private function surveysDb(): PDO
    {
        $pdo = new PDO('sqlite:' . $this->surveyDatabaseFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /** @param array<string, string> $post */
    private function request(string $user, array $post = []): array
    {
        return $this->requestPage(
            'settings/survey-course-sync.php',
            [],
            $post,
            ['REMOTE_USER' => 'IDIR\\' . $user],
            ['csrf_token' => 'valid-csrf'],
            ['LSAPP_TEST_SURVEYS_DB_PATH' => $this->surveyDatabaseFile]
        );
    }

    public function testSuperSeesWhatWouldBeAdded(): void
    {
        $response = $this->request('TEST002');

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Survey Sync Course', $response['body']);
        $this->assertStringContainsString(self::FORM_ID, $response['body']);
        $this->assertSame(0, (int) $this->surveysDb()->query('SELECT COUNT(*) FROM surveys')->fetchColumn(), 'Viewing the page must not write');
    }

    /**
     * Pending surveys never synced with CHEFS, so the survey name is blank or a
     * copy of the course name. The table identifies them by course name, which
     * lives in the main DB, not surveys.db.
     */
    public function testPendingSurveysShowCourseNameNotJustId(): void
    {
        $this->surveysDb()->exec("INSERT INTO surveys (form_id, name, status, course_id)
            VALUES ('dddddddd-1111-2222-3333-444444444444', '', 'pending', 'SVSYNC1')");

        $response = $this->request('TEST002');

        $this->assertPageRenders($response);
        $this->assertStringContainsString('course.php?id=SVSYNC1">Survey Sync Course</a>', $response['body']);
        $this->assertStringContainsString('<code>dddddddd-1111-2222-3333-444444444444</code>', $response['body']);
    }

    public function testNonSuperIsRefused(): void
    {
        $this->db->exec("UPDATE people SET role_level = 1 WHERE IDIR = 'TEST001'");

        $this->assertPageRenders($this->request('TEST001'), 403);
    }

    public function testRunNowAddsThePendingSurvey(): void
    {
        $response = $this->request('TEST002', ['action' => 'run_now', 'csrf_token' => 'valid-csrf']);

        $this->assertRedirectsTo($response, '/settings/survey-course-sync.php');
        $this->assertFlashMessage($response, 'added 1', 'success');
        $row = $this->surveysDb()->query('SELECT form_id, status, course_id FROM surveys')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['form_id' => self::FORM_ID, 'status' => 'pending', 'course_id' => 'SVSYNC1'], $row);
    }

    public function testRunNowRequiresCsrf(): void
    {
        $this->request('TEST002', ['action' => 'run_now', 'csrf_token' => 'wrong']);

        $this->assertSame(0, (int) $this->surveysDb()->query('SELECT COUNT(*) FROM surveys')->fetchColumn());
    }
}
