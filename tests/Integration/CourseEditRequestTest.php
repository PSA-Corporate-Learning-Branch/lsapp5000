<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class CourseEditRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 2, Super = '1' WHERE IDIR = 'TEST002'");
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (1, 'Learning Partner', 'learning-partner', 'active')");
    }

    public function testCourseEditPersistsExpandedCourseInputs(): void
    {
        // Hosting is MULTI-select via the courses_hosting_platforms junction now;
        // POST the 'moodle' hosting platform's id (looked up from the test DB)
        // rather than a scalar slug.
        $moodleHostingId = (int)$this->db->query(
            "SELECT id FROM hosting_platforms WHERE slug = 'moodle'"
        )->fetchColumn();

        $response = $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            [
                'csrf_token' => 'valid-csrf',
                'course_name' => 'Updated Test Course 1',
                'course_short' => 'UTC1',
                'item_code' => 'ITEM-101',
                'status' => 'Active',
                'course_description' => 'Updated description',
                'course_abstract' => 'Updated abstract',
                'topic_id' => '13',
                'audience_id' => '1',
                'delivery_method_id' => '1',
                'keywords' => 'leadership,testing',
                'platform' => 'PSA Learning System',
                'min_enroll' => '5',
                'max_enroll' => '25',
                'class_days' => 'Mon Tue',
                'start_time' => '09:00',
                'end_time' => '16:00',
                // PSALS + excluded from the sync, so the admin's Include in HUB
                // is honoured (a sync-managed PSALS course's hub presence is the
                // sync's call — #575). The unticked checkbox posts nothing; the
                // _set sentinel is what tells the page it was on the form.
                'hub_include_sync_set' => '1',
                'hub_include' => 'Yes',
                'registration_link' => 'https://example.com/register',
                'repository_url' => 'https://github.com/bcgov/lsapp5000',
                'legacy_content_folder' => 'BRIW/Module1',
                'legacy_content_source' => 'not-a-real-source',
                'hub_expiration_date' => '2026-12-31',
                'open_access_optin' => '1',
                'course_name_slug' => 'updated-test-course-1',
                'chefs_form_id' => 'CHEFS-22',
                'learning_hub_partner' => '1',
                'elm_course_id' => 'ELM-123',
                'hub_include_persist' => 'Yes',
                'hub_persist_message' => 'Keep visible after archive',
                'completion_model' => 'invalid-model',
                'hosting_platforms' => [$moodleHostingId],
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $course = $this->db->query("
            SELECT course_name, course_short, item_code, status, course_description, course_abstract,
                   topic_id, audience_id, delivery_method_id, keywords,
                   platform, min_enroll, max_enroll, class_days, start_time, end_time, hub_published,
                   registration_link, repository_url, legacy_content_folder, legacy_content_source,
                   hub_expires_at, open_access_optin, course_name_slug, chefs_form_id,
                   learninghub_partner_id, elm_course_id, hub_persistent, hub_persist_message,
                   completion_model, hub_include_sync
            FROM courses
            WHERE course_id = 'COURSE001'
        ")->fetch();

        $developer = $this->db->query("
            SELECT p.IDIR
            FROM courses_people cp
            JOIN people p ON p.id = cp.person_id
            WHERE cp.course_id = 'COURSE001' AND cp.role = 'Developer'
        ")->fetchColumn();

        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('Error updating course:', $response['body']);
        $this->assertSame('Updated Test Course 1', $course['course_name']);
        $this->assertSame('UTC1', $course['course_short']);
        $this->assertSame('ITEM-101', $course['item_code']);
        $this->assertSame('Updated description', $course['course_description']);
        $this->assertSame('Updated abstract', $course['course_abstract']);
        // Native-type assertions (no cast): pdo_sqlite returns INTEGER columns
        // as PHP int on 8.1+, so these guard the native DB boundary contract —
        // they go red if ATTR_STRINGIFY_FETCHES is ever forced true. See
        // tests/Unit/DbNativeTypesTest.php and docs/type-safety-audit-2026-06-07.md.
        $this->assertSame(13, $course['topic_id']);
        $this->assertSame(1, $course['audience_id']);
        $this->assertSame(1, $course['delivery_method_id']);
        $this->assertSame('leadership,testing', $course['keywords']);
        $this->assertSame('PSA Learning System', $course['platform']);
        $this->assertSame(5, $course['min_enroll']);
        $this->assertSame(25, $course['max_enroll']);
        $this->assertSame('Mon Tue', $course['class_days']);
        $this->assertSame('09:00', $course['start_time']);
        $this->assertSame('16:00', $course['end_time']);
        $this->assertSame(1, $course['hub_published']);
        $this->assertSame(0, $course['hub_include_sync'], 'unticked sync checkbox (sentinel present) excludes the course');
        $this->assertSame('https://example.com/register', $course['registration_link']);
        $this->assertSame('https://github.com/bcgov/lsapp5000', $course['repository_url']);
        $this->assertSame('BRIW/Module1', $course['legacy_content_folder']);
        $this->assertSame('learning', $course['legacy_content_source']);
        $this->assertSame('2026-12-31', $course['hub_expires_at']);
        $this->assertSame(1, $course['open_access_optin']);
        $this->assertSame('updated-test-course-1', $course['course_name_slug']);
        $this->assertSame('CHEFS-22', $course['chefs_form_id']);
        $this->assertSame(1, $course['learninghub_partner_id']);
        $this->assertSame('ELM-123', $course['elm_course_id']);
        $this->assertSame(1, $course['hub_persistent']);
        $this->assertSame('Keep visible after archive', $course['hub_persist_message']);
        // An invalid completion_model slug falls back to the 'undefined' default.
        $this->assertSame('undefined', $course['completion_model']);
        // Hosting is the courses_hosting_platforms junction now: the course should
        // be linked to the platform whose slug is 'moodle'.
        $hostingSlug = $this->db->query("
            SELECT hp.slug
            FROM courses_hosting_platforms j
            JOIN hosting_platforms hp ON hp.id = j.hosting_platform_id
            WHERE j.course_id = 'COURSE001'
        ")->fetchColumn();
        $this->assertSame('moodle', $hostingSlug);
        $this->assertSame('TEST002', $developer, 'Course edit should not alter course team assignments.');
    }

    /**
     * #575: a PSALS course carries a "managed by the ELM sync" checkbox — the only
     * way hub_include_sync is ever changed. While it is ticked the sync owns
     * Include in HUB (disabled); unticked, the admin owns it. Other platforms
     * never show it.
     */
    public function testCourseEditShowsSyncCheckboxOnlyForPsalsCourses(): void
    {
        $this->db->exec("UPDATE courses SET platform = 'PSA Learning System', hub_include_sync = 1 WHERE course_id = 'COURSE001'");
        $body = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002'])['body'];
        $this->assertMatchesRegularExpression('/<input[^>]*id="hub_include_sync"[^>]*\bchecked\b/', $body, 'ticked while in the sync');
        $this->assertStringContainsString('name="hub_include_sync_set"', $body);
        $this->assertMatchesRegularExpression('/<input[^>]*id="hub_include"[^>]*\bdisabled\b/', $body, 'sync owns Include in HUB');

        $this->db->exec("UPDATE courses SET hub_include_sync = 0 WHERE course_id = 'COURSE001'");
        $body = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002'])['body'];
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="hub_include_sync"[^>]*\bchecked\b/', $body, 'unticked when excluded');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="hub_include"[^>]*\bdisabled\b/', $body, 'admin owns Include in HUB');

        $this->db->exec("UPDATE courses SET platform = 'Moodle', hub_include_sync = 1 WHERE course_id = 'COURSE001'");
        $body = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002'])['body'];
        $this->assertStringNotContainsString('id="hub_include_sync"', $body, 'not shown off PSALS');
        $this->assertStringNotContainsString('name="hub_include_sync_set"', $body);
    }

    /**
     * Registration Link must be a first-class, editable form field — previously the
     * page read $_POST['registration_link'] with no input, silently wiping it.
     */
    public function testCourseEditRendersRegistrationLinkInput(): void
    {
        $this->db->exec("UPDATE courses SET registration_link = 'https://reg.example/course1' WHERE course_id = 'COURSE001'");
        $response = $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );
        $this->assertPageRenders($response);
        $this->assertStringContainsString('id="registration_link"', $response['body']);
        $this->assertStringContainsString('https://reg.example/course1', $response['body']);
        // The Survey ID field guides admins to the survey-creation doc.
        $this->assertStringContainsString('creating-surveys.md', $response['body']);
    }

    /**
     * Registration Link is required (danger if blank) for a real external platform
     * that registers through the link; PSALS (ELM) and "No registration" are exempt.
     */
    public function testCourseEditRequiresRegistrationLinkForExternalPlatform(): void
    {
        $this->db->exec("UPDATE courses SET platform = 'Eventbrite', registration_link = '' WHERE course_id = 'COURSE001'");
        $r = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($r);
        $this->assertStringContainsString('border-danger', $r['body']);
        $this->assertStringContainsString('register through this link', $r['body']);

        // Filling it clears the danger.
        $this->db->exec("UPDATE courses SET registration_link = 'https://example.com/reg' WHERE course_id = 'COURSE001'");
        $r = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertStringNotContainsString('register through this link', $r['body']);

        // PSALS registers via ELM — exempt even when blank.
        $this->db->exec("UPDATE courses SET platform = 'PSA Learning System', registration_link = '' WHERE course_id = 'COURSE001'");
        $r = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertStringNotContainsString('register through this link', $r['body']);

        // "No registration" — exempt.
        $this->db->exec("UPDATE courses SET platform = 'No registration', completion_model = 'resource' WHERE course_id = 'COURSE001'");
        $r = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertStringNotContainsString('register through this link', $r['body']);
    }

    /** Editing warns when "No registration" is paired with an enrolment model. */
    public function testCourseEditWarnsOnNoRegistrationContradiction(): void
    {
        $this->db->exec("UPDATE courses SET platform = 'No registration', completion_model = 'simple' WHERE course_id = 'COURSE001'");
        $response = $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );
        $this->assertPageRenders($response);
        $this->assertStringContainsString('Only the Resource / Public model can have no registration', $response['body']);

        // Valid for Resource/Public — no warning.
        $this->db->exec("UPDATE courses SET completion_model = 'resource' WHERE course_id = 'COURSE001'");
        $response = $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );
        $this->assertStringNotContainsString('Only the Resource / Public model can have no registration', $response['body']);
    }

    /**
     * An active PSA Learning System course missing BOTH identifiers is a danger: the
     * Item Code (the sync's match key) is the blocker, so neither field is "pending".
     */
    public function testCourseEditFlagsMissingElmIdentifiersForActivePsals(): void
    {
        $this->db->exec("
            UPDATE courses
            SET platform = 'PSA Learning System', status = 'Active', item_code = '', elm_course_id = ''
            WHERE course_id = 'COURSE001'
        ");
        $response = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($response);
        // Both missing -> both fields danger (Item Code is the unrecoverable blocker).
        $this->assertStringContainsString('border-danger', $response['body']);
        $this->assertStringNotContainsString('Not synced yet', $response['body']); // not the pending state
        $this->assertStringContainsString('sync without an Item Code', $response['body']);
        $this->assertStringContainsString('registration link can', $response['body']);
        $this->assertStringContainsString('Required for an active PSA Learning System course', $response['body']);
        // The Item Code guidance links to the data sync guide; both fields are visible.
        $this->assertStringContainsString('data-sync.md', $response['body']);
        $this->assertStringContainsString('id="item_code"', $response['body']);
        $this->assertStringContainsString('id="elm_course_id"', $response['body']);
        $this->assertStringContainsString('Course Code', $response['body']);
        $this->assertStringContainsString('LM_CI_ID', $response['body']);
    }

    /**
     * Item Code present, Course ID missing, and no course sync has run since the course
     * went Active -> the Course ID is merely *pending* (warning): a sync should fill it.
     */
    public function testCourseEditCourseIdPendingShowsWarning(): void
    {
        $this->db->exec("
            UPDATE courses
            SET platform = 'PSA Learning System', status = 'Active', item_code = 'ITEM-PEND', elm_course_id = ''
            WHERE course_id = 'COURSE001'
        ");
        // Anchor activation to the far future so no existing sync counts -> pending.
        $this->db->exec(
            "INSERT INTO audit_log (event_type, entity_type, entity_id, action, changes_json, created_at)
             VALUES ('courses.updated', 'courses', 'COURSE001', 'update',
                     '{\"status\":{\"old\":\"Requested\",\"new\":\"Active\"}}', '2099-01-01 00:00:00')"
        );
        $response = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('border-warning', $response['body']);
        $this->assertStringContainsString('Not synced yet', $response['body']);
        $this->assertStringNotContainsString('matches the course in ELM', $response['body']); // not the broken note
    }

    /**
     * Item Code present, Course ID missing, but a course sync HAS completed since the
     * course went Active -> the Course ID is *broken* (danger): the Item Code isn't
     * matching the ELM feed.
     */
    public function testCourseEditCourseIdBrokenShowsDanger(): void
    {
        $this->db->exec("
            UPDATE courses
            SET platform = 'PSA Learning System', status = 'Active', item_code = 'ITEM-BRK', elm_course_id = ''
            WHERE course_id = 'COURSE001'
        ");
        // A completed course sync dated far in the future beats any activation timestamp.
        $this->db->exec(
            "INSERT INTO sync_runs (started_at, completed_at, status, sync_type)
             VALUES ('2099-01-01 00:00:00', '2099-01-01 00:00:00', 'completed', 'course')"
        );
        $response = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('border-danger', $response['body']);
        $this->assertStringContainsString('Didn', $response['body']); // "Didn't sync"
        $this->assertStringContainsString('matches the course in ELM', $response['body']);
    }

    /** The ELM identifier fields are hidden for a non-PSALS course, but their values are preserved. */
    public function testCourseEditHidesElmIdentifiersForNonPsals(): void
    {
        $this->db->exec("
            UPDATE courses
            SET platform = 'Eventbrite', item_code = 'KEEP-ITEM', elm_course_id = 'KEEP-CID'
            WHERE course_id = 'COURSE001'
        ");
        $response = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($response);
        // No visible inputs / required markers / guidance.
        $this->assertStringNotContainsString('id="item_code"', $response['body']);
        $this->assertStringNotContainsString('id="elm_course_id"', $response['body']);
        $this->assertStringNotContainsString('Required for an active PSA Learning System course', $response['body']);
        $this->assertStringNotContainsString('data-sync.md', $response['body']);
        // ...but the values survive a save via hidden inputs.
        $this->assertMatchesRegularExpression('/<input type="hidden" name="item_code" value="KEEP-ITEM"/', $response['body']);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="elm_course_id" value="KEEP-CID"/', $response['body']);
    }

    // ── #383: super-only "save without emailing the team" ─────────────────

    /** Minimal valid update POST body (Draft avoids activation-config checks). */
    private function updatePost(array $overrides = []): array
    {
        return array_merge([
            'csrf_token' => 'valid-csrf',
            'course_name' => 'Quiet Edit Course',
            'course_short' => 'QEC',
            'status' => 'Draft',
        ], $overrides);
    }

    private function courseUpdatedEmailCount(): int
    {
        return (int)$this->db->query(
            "SELECT COUNT(*) FROM email_log WHERE event_trigger = 'course.updated'"
        )->fetchColumn();
    }

    private function suppressionAuditCount(): int
    {
        return (int)$this->db->query(
            "SELECT COUNT(*) FROM audit_log
             WHERE entity_type = 'course' AND entity_id = 'COURSE001' AND action = 'notifications_suppressed'"
        )->fetchColumn();
    }

    /** The checkbox renders for a super editing an existing course. */
    public function testSuppressCheckboxRendersForSuperOnUpdate(): void
    {
        $response = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('name="suppress_notifications"', $response['body']);
    }

    /** A super ticking the box saves without any course.updated email, and it's audited. */
    public function testSuperSuppressesCourseUpdateEmails(): void
    {
        $before = $this->courseUpdatedEmailCount();
        $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            $this->updatePost(['suppress_notifications' => '1']),
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertSame($before, $this->courseUpdatedEmailCount(), 'no course.updated emails when a super suppresses');
        $this->assertGreaterThan(0, $this->suppressionAuditCount(), 'the quiet save leaves an audit trail');
    }

    /** Without the box, the normal course.updated notification still goes out. */
    public function testCourseUpdateEmailsSentByDefault(): void
    {
        $before = $this->courseUpdatedEmailCount();
        $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            $this->updatePost(),
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertGreaterThan($before, $this->courseUpdatedEmailCount(), 'default edit still notifies the team');
        $this->assertSame(0, $this->suppressionAuditCount(), 'no suppression audit when not suppressed');
    }

    /** A non-super (admin) cannot suppress by POSTing the flag — email still sent, not audited. */
    public function testNonSuperCannotSuppress(): void
    {
        // TEST001 is role_level 0 by default; make them an admin (can edit) but not super.
        $this->db->exec("UPDATE people SET role_level = 1, Super = '0' WHERE IDIR = 'TEST001'");
        $before = $this->courseUpdatedEmailCount();
        $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            $this->updatePost(['suppress_notifications' => '1']),
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertGreaterThan($before, $this->courseUpdatedEmailCount(), 'flag ignored for non-super — email still sent');
        $this->assertSame(0, $this->suppressionAuditCount(), 'no suppression audit for a non-super');
    }
}
