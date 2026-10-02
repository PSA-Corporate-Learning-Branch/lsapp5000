<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * #525: active courses carrying a CHEFS form ID get a pending survey row, the
 * way the legacy survey/course-form-sync.php did. Without it nothing ever adds
 * a new course's evaluation to surveys.db, so its results never reach LSApp.
 */
class SurveyCourseSyncTest extends TestCase
{
    private PDO $surveysDb;

    private const FORM_A = 'aaaaaaaa-1111-2222-3333-444444444444';
    private const FORM_B = 'bbbbbbbb-1111-2222-3333-444444444444';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/survey_course_sync_service.php';
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Same shape as tools/migrate_surveys.php, trimmed to what the sync touches.
        $this->surveysDb = new PDO('sqlite::memory:');
        $this->surveysDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->surveysDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->surveysDb->exec("CREATE TABLE surveys (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            form_id TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'active', 'inactive')),
            course_id TEXT,
            form_secret_encrypted TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
        )");
    }

    private function addCourse(string $id, string $status, string $name, ?string $formId): void
    {
        $this->db->prepare("INSERT INTO courses (course_id, status, course_name, chefs_form_id) VALUES (?, ?, ?, ?)")
            ->execute([$id, $status, $name, $formId]);
    }

    /** @return list<array<string, mixed>> */
    private function surveys(): array
    {
        return $this->surveysDb->query("SELECT form_id, name, status, course_id FROM surveys ORDER BY form_id")->fetchAll();
    }

    public function testActiveCourseWithUnknownFormIdGetsPendingSurvey(): void
    {
        $this->addCourse('C1', 'Active', 'Course One', self::FORM_A);

        $result = runSurveyCourseSync($this->db, $this->surveysDb);

        $this->assertSame(1, $result['added']);
        $this->assertSame(
            [['form_id' => self::FORM_A, 'name' => 'Course One', 'status' => 'pending', 'course_id' => 'C1']],
            $this->surveys()
        );
    }

    public function testInactiveDraftAndBlankCoursesAreIgnored(): void
    {
        $this->addCourse('C1', 'Inactive', 'Old', self::FORM_A);
        $this->addCourse('C2', 'Draft', 'Draft', self::FORM_B);
        $this->addCourse('C3', 'Active', 'No form', null);
        $this->addCourse('C4', 'Active', 'Empty form', '');

        $result = runSurveyCourseSync($this->db, $this->surveysDb);

        $this->assertSame(0, $result['added']);
        $this->assertSame([], $this->surveys());
    }

    /**
     * An existing survey is configuration someone has worked on (secret, status,
     * name from CHEFS). The sync only ever adds — it must not touch it.
     */
    public function testExistingSurveyIsLeftAlone(): void
    {
        $this->surveysDb->exec("INSERT INTO surveys (form_id, name, status, course_id, form_secret_encrypted)
            VALUES ('" . self::FORM_A . "', 'From CHEFS', 'active', 'C1', 'secret')");
        $this->addCourse('C1', 'Active', 'Renamed Course', self::FORM_A);

        $result = runSurveyCourseSync($this->db, $this->surveysDb);

        $this->assertSame(0, $result['added']);
        $this->assertSame(1, $result['existing']);
        $row = $this->surveysDb->query("SELECT name, status, form_secret_encrypted FROM surveys")->fetch();
        $this->assertSame(['name' => 'From CHEFS', 'status' => 'active', 'form_secret_encrypted' => 'secret'], $row);
    }

    public function testSecondRunIsANoOp(): void
    {
        $this->addCourse('C1', 'Active', 'Course One', self::FORM_A);

        runSurveyCourseSync($this->db, $this->surveysDb);
        $second = runSurveyCourseSync($this->db, $this->surveysDb);

        $this->assertSame(0, $second['added']);
        $this->assertCount(1, $this->surveys());
    }

    /**
     * Two active courses on one form: the legacy script raised a warning and
     * attached the survey to the first course only. Same here, deterministically.
     */
    public function testSharedFormIdAddsOnceAndWarns(): void
    {
        $this->addCourse('C2', 'Active', 'Second', self::FORM_A);
        $this->addCourse('C1', 'Active', 'First', self::FORM_A);

        $result = runSurveyCourseSync($this->db, $this->surveysDb);

        $this->assertSame(1, $result['added']);
        $this->assertSame('C1', $this->surveys()[0]['course_id']);
        $this->assertCount(1, $result['duplicates']);
        $this->assertSame('C2', $result['duplicates'][0]['course_id']);
        $this->assertSame('C1', $result['duplicates'][0]['other_course_id']);
    }

    /**
     * course.php looks the survey up by the exact chefs_form_id string, so a
     * malformed ID can't be "cleaned" into a row — the course page would never
     * find it. Report it so someone fixes the course instead.
     */
    public function testMalformedFormIdIsReportedNotAdded(): void
    {
        $this->addCourse('C1', 'Active', 'Padded', ' ' . self::FORM_A);
        $this->addCourse('C2', 'Active', 'Upper', strtoupper(self::FORM_B));
        $this->addCourse('C3', 'Active', 'Junk', 'see Jane');

        $result = runSurveyCourseSync($this->db, $this->surveysDb);

        $this->assertSame(0, $result['added']);
        $this->assertSame([], $this->surveys());
        $this->assertSame(['C1', 'C2', 'C3'], array_column($result['invalid'], 'course_id'));
    }

    public function testDryRunWritesNothingButReportsWhatItWouldAdd(): void
    {
        $this->addCourse('C1', 'Active', 'Course One', self::FORM_A);

        $result = runSurveyCourseSync($this->db, $this->surveysDb, true);

        $this->assertSame(0, $result['added']);
        $this->assertSame([self::FORM_A], array_column($result['to_add'], 'form_id'));
        $this->assertSame([], $this->surveys());
    }

    public function testCourseWithNullNameStillGetsARow(): void
    {
        $this->addCourse('C1', 'Active', '', self::FORM_A);
        $this->db->exec("UPDATE courses SET course_name = NULL WHERE course_id = 'C1'");

        $result = runSurveyCourseSync($this->db, $this->surveysDb);

        $this->assertSame(1, $result['added']);
        $this->assertSame('', $this->surveys()[0]['name']);
    }
}
