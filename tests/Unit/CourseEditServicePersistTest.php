<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

class CourseEditServicePersistTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/validation.php';
        require_once __DIR__ . '/../../includes/course_edit_service.php';
    }

    private function baseData(array $overrides = []): array
    {
        return array_merge([
            'course_name' => 'Test Course',
            'course_short' => 'TC',
            'status' => 'Active',
            'effective_date' => '',
            'item_code' => '',
            'course_description' => '',
            'course_abstract' => '',
            'topic_id' => '',
            'audience_id' => '',
            'delivery_method_id' => '',
            'keywords' => '',
            'platform' => '',
            'min_enroll' => '',
            'max_enroll' => '',
            'class_days' => '',
            'start_time' => '',
            'end_time' => '',
            'hub_include' => '',
            'registration_link' => '',
            'repository_url' => '',
            'legacy_content_folder' => '',
            'legacy_content_source' => 'learning',
            'hub_expiration_date' => '',
            'open_access_optin' => 0,
            'course_name_slug' => '',
            'chefs_form_id' => '',
            'learning_hub_partner' => '',
            'elm_course_id' => '',
            'completion_model' => 'undefined',
            'hosting_platforms' => [],
            'course_technologies' => [],
            'hub_persist_message' => '',
        ], $overrides);
    }

    private function fetchPersist(string $courseId): array
    {
        $stmt = $this->db->prepare("SELECT hub_persistent, hub_persist_state, hub_persist_message FROM courses WHERE course_id = ?");
        $stmt->execute([$courseId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function fetchHub(string $courseId): array
    {
        $stmt = $this->db->prepare("SELECT hub_published, hub_include_sync FROM courses WHERE course_id = ?");
        $stmt->execute([$courseId]);
        return array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC));
    }

    // ── hub_include_sync (#575): only a person sets it, via the edit form ────

    public function testNewCourseIsInTheSyncByDefault(): void
    {
        $id = saveCourse($this->db, $this->baseData(), null, 'cli');
        $this->assertSame(1, $this->fetchHub($id)['hub_include_sync']);
    }

    public function testExcludingFromTheSyncIsSavedAndNotResetByOtherForms(): void
    {
        $id = saveCourse($this->db, $this->baseData(), null, 'cli');

        saveCourse($this->db, $this->baseData(['hub_include_sync' => 0]), $id, 'cli');
        $this->assertSame(0, $this->fetchHub($id)['hub_include_sync'], 'unticking excludes the course');

        // A save that doesn't carry the field (e.g. a non-PSALS form render)
        // must leave the decision alone rather than default it back.
        saveCourse($this->db, $this->baseData(), $id, 'cli');
        $this->assertSame(0, $this->fetchHub($id)['hub_include_sync'], 'absent field leaves it unchanged');

        saveCourse($this->db, $this->baseData(['hub_include_sync' => 1]), $id, 'cli');
        $this->assertSame(1, $this->fetchHub($id)['hub_include_sync'], 'ticking puts it back in the sync');
    }

    public function testSyncOwnsHubPresenceOfAPsalsCourseInTheSync(): void
    {
        // Ticking "Include in HUB" on a new PSALS course must not publish it:
        // the sync publishes it once ELM carries it. (Publishing early is what
        // used to silently opt courses out of the sync.)
        $id = saveCourse($this->db, $this->baseData([
            'platform' => 'PSA Learning System', 'hub_include' => '1',
        ]), null, 'cli');
        $this->assertSame(['hub_published' => 0, 'hub_include_sync' => 1], $this->fetchHub($id));

        // The sync publishes it; a later save — even with a stale or blank
        // hub_include — must not undo that.
        $this->db->exec("UPDATE courses SET hub_published = 1 WHERE course_id = " . $this->db->quote($id));
        saveCourse($this->db, $this->baseData(['platform' => 'PSA Learning System', 'hub_include' => '']), $id, 'cli');
        $this->assertSame(1, $this->fetchHub($id)['hub_published'], 'the form cannot unpublish a sync-managed course');
    }

    public function testAdminControlsHubPresenceOfAnExcludedPsalsCourse(): void
    {
        $id = saveCourse($this->db, $this->baseData([
            'platform' => 'PSA Learning System', 'hub_include_sync' => 0, 'hub_include' => '1',
        ]), null, 'cli');
        $this->assertSame(['hub_published' => 1, 'hub_include_sync' => 0], $this->fetchHub($id));

        saveCourse($this->db, $this->baseData([
            'platform' => 'PSA Learning System', 'hub_include_sync' => 0, 'hub_include' => '',
        ]), $id, 'cli');
        $this->assertSame(0, $this->fetchHub($id)['hub_published']);
    }

    public function testAdminControlsHubPresenceOfNonPsalsCourses(): void
    {
        // The flag is meaningless off PSALS: the default 1 must not lock the hub.
        $id = saveCourse($this->db, $this->baseData(['platform' => 'Moodle', 'hub_include' => '1']), null, 'cli');
        $this->assertSame(['hub_published' => 1, 'hub_include_sync' => 1], $this->fetchHub($id));
    }

    public function testPersistActiveByDefaultWhenChecked(): void
    {
        $id = saveCourse($this->db, $this->baseData(['hub_include_persist' => '1']), null, 'cli');
        $row = $this->fetchPersist($id);
        $this->assertSame(1, (int)$row['hub_persistent']);
        $this->assertSame('active', $row['hub_persist_state']);
    }

    public function testCreateRecordsRequestProvenanceFromActingIdir(): void
    {
        // #317: a newly created course is never provenance-less — the acting
        // admin is recorded as requester and modifier.
        $this->db->exec("INSERT INTO people (idir, first_name, last_name, role_level) VALUES ('creator1', 'Cree', 'Ator', 1)");
        $personId = (int)$this->db->lastInsertId();

        $id = saveCourse($this->db, $this->baseData(), null, 'creator1');

        $stmt = $this->db->prepare("SELECT requested, requested_by_person_id, modified_by_person_id FROM courses WHERE course_id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertNotEmpty($row['requested']);
        $this->assertSame($personId, (int)$row['requested_by_person_id']);
        $this->assertSame($personId, (int)$row['modified_by_person_id']);
    }

    public function testPersistRetiredIsSaved(): void
    {
        $id = saveCourse($this->db, $this->baseData([
            'hub_include_persist' => '1',
            'hub_persist_state' => 'inactive',
            'hub_persist_message' => 'This course has retired.',
        ]), null, 'cli');
        $row = $this->fetchPersist($id);
        $this->assertSame('inactive', $row['hub_persist_state']);
        $this->assertSame('This course has retired.', $row['hub_persist_message']);
    }

    public function testActiveWithMessageIsSaved(): void
    {
        $id = saveCourse($this->db, $this->baseData([
            'hub_include_persist' => '1',
            'hub_persist_state' => 'active',
            'hub_persist_message' => 'Refreshed annually; next intake in January.',
        ]), null, 'cli');
        $row = $this->fetchPersist($id);
        $this->assertSame('active', $row['hub_persist_state']);
        $this->assertSame('Refreshed annually; next intake in January.', $row['hub_persist_message']);
    }

    public function testStateIsNullWhenNotPersistent(): void
    {
        $id = saveCourse($this->db, $this->baseData([
            'hub_persist_state' => 'inactive',
        ]), null, 'cli');
        $row = $this->fetchPersist($id);
        $this->assertSame(0, (int)$row['hub_persistent']);
        $this->assertNull($row['hub_persist_state']);
    }

    public function testInvalidStateFallsBackToActive(): void
    {
        $id = saveCourse($this->db, $this->baseData([
            'hub_include_persist' => '1',
            'hub_persist_state' => 'moallen',
        ]), null, 'cli');
        $row = $this->fetchPersist($id);
        $this->assertSame('active', $row['hub_persist_state']);
    }

    private function fetchCoursework(string $courseId): array
    {
        $stmt = $this->db->prepare("SELECT pre_work, post_work FROM courses WHERE course_id = ?");
        $stmt->execute([$courseId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function testPreWorkAndPostWorkRoundTrip(): void
    {
        // #381: pre_work/post_work survived the migration but weren't editable.
        $id = saveCourse($this->db, $this->baseData([
            'pre_work' => 'https://example.gov.bc.ca/prep',
            'post_work' => 'https://example.gov.bc.ca/followup',
        ]), null, 'cli');
        $row = $this->fetchCoursework($id);
        $this->assertSame('https://example.gov.bc.ca/prep', $row['pre_work']);
        $this->assertSame('https://example.gov.bc.ca/followup', $row['post_work']);
    }

    public function testEmptyCourseworkStoresNull(): void
    {
        $id = saveCourse($this->db, $this->baseData(), null, 'cli');
        $row = $this->fetchCoursework($id);
        $this->assertNull($row['pre_work']);
        $this->assertNull($row['post_work']);
    }

    public function testUpdateClearsCoursework(): void
    {
        $id = saveCourse($this->db, $this->baseData(['pre_work' => 'https://example.gov.bc.ca/prep']), null, 'cli');
        saveCourse($this->db, $this->baseData(['pre_work' => '']), $id, 'cli');
        $row = $this->fetchCoursework($id);
        $this->assertNull($row['pre_work']);
    }

    public function testValidateRejectsNonUrlCoursework(): void
    {
        $errors = validateCourseForm($this->baseData([
            'status' => 'Draft',
            'pre_work' => 'not a url',
        ]));
        $matching = array_filter($errors, fn($e) => str_contains($e, 'Pre-work URL'));
        $this->assertNotEmpty($matching, 'a non-URL pre_work should be rejected');
    }

    public function testValidateAcceptsValidCourseworkUrls(): void
    {
        $errors = validateCourseForm($this->baseData([
            'status' => 'Draft',
            'pre_work' => 'https://example.gov.bc.ca/prep',
            'post_work' => 'https://example.gov.bc.ca/followup',
        ]));
        $matching = array_filter($errors, fn($e) => str_contains($e, 'work URL'));
        $this->assertSame([], $matching, 'valid coursework URLs should not raise errors');
    }
}
