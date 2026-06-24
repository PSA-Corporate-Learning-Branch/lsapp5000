<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class CourseChangesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCreateControllerPersistsChangeLinksAndTimeline(): void
    {
        $response = $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'csrf_token' => 'change-create-csrf',
                'action' => 'create',
                'courseid' => 'COURSE001',
                'category' => 'Content Update',
                'description' => 'Update facilitator guide',
                'scope' => 'Minor',
                'assign_to' => 'TEST002',
                'crm_ticket_reference' => 'CRM-456',
                'hyperlinks' => ['https://example.com/guide'],
                'descriptions' => ['Updated guide'],
                'initial_comment' => 'Starting work now',
                'skip_notifications' => '1',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'change-create-csrf']
        );

        $created = $this->db->query("
            SELECT cc.changeid, cc.courseid, cc.category, cc.description, cc.scope, cc.assign_to,
                   cc.crm_ticket_reference, cc.created_by_id,
                   creator.idir AS created_by_idir, creator.name AS created_by_name
            FROM courses_changes cc
            LEFT JOIN people creator ON creator.id = cc.created_by_id
            ORDER BY cc.rowid DESC
            LIMIT 1
        ")->fetch();

        $links = $this->db->prepare("
            SELECT url, description
            FROM courses_changes_links
            WHERE changeid = ?
        ");
        $links->execute([$created['changeid']]);

        $timeline = $this->db->prepare("
            SELECT field, new_value
            FROM courses_changes_timeline
            WHERE changeid = ?
            ORDER BY rowid
        ");
        $timeline->execute([$created['changeid']]);
        $timelineRows = $timeline->fetchAll();

        $this->assertSame(302, $response['status']);
        $this->assertSame('COURSE001', $created['courseid'] ?? null);
        $this->assertSame('Content Update', $created['category'] ?? null);
        $this->assertSame('Update facilitator guide', $created['description'] ?? null);
        $this->assertSame('TEST002', $created['assign_to'] ?? null);
        // created_by_id resolves to the logged-in user (TEST001, people.id 1) —
        // NOT a stored display name. This is the bug fix.
        $this->assertSame(1, (int) ($created['created_by_id'] ?? 0));
        $this->assertSame('TEST001', $created['created_by_idir'] ?? null);
        $this->assertSame('Test User 1', $created['created_by_name'] ?? null);
        $this->assertSame('https://example.com/guide', $links->fetch()['url'] ?? null);
        $this->assertSame('creation', $timelineRows[0]['field'] ?? null);
        $this->assertSame('link_added', $timelineRows[1]['field'] ?? null);
        $this->assertSame('comment', $timelineRows[2]['field'] ?? null);
    }

    public function testCreateControllerRejectsMissingRequiredFields(): void
    {
        $before = (int) $this->db->query('SELECT COUNT(*) FROM courses_changes')->fetchColumn();

        $response = $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'csrf_token' => 'change-missing-csrf',
                'action' => 'create',
                'courseid' => 'COURSE001',
                'category' => 'Content Update',
                'description' => '',
                'scope' => '',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'change-missing-csrf']
        );

        $after = (int) $this->db->query('SELECT COUNT(*) FROM courses_changes')->fetchColumn();

        $this->assertSame(302, $response['status']);
        $this->assertSame('All required fields must be filled out.', $response['session']['error'] ?? null);
        $this->assertSame($before, $after);
    }

    public function testCreateControllerRejectsUnsafeLinkAndRollsBack(): void
    {
        $before = (int) $this->db->query('SELECT COUNT(*) FROM courses_changes')->fetchColumn();

        $response = $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'csrf_token' => 'change-link-csrf',
                'action' => 'create',
                'courseid' => 'COURSE001',
                'category' => 'Content Update',
                'description' => 'Unsafe link attempt',
                'scope' => 'Minor',
                'hyperlinks' => ['javascript:alert(1)'],
                'descriptions' => ['Bad link'],
                'skip_notifications' => '1',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'change-link-csrf']
        );

        $after = (int) $this->db->query('SELECT COUNT(*) FROM courses_changes')->fetchColumn();

        $this->assertSame(302, $response['status']);
        $this->assertSame('One or more links use an invalid or unsafe URL.', $response['session']['error'] ?? null);
        $this->assertSame($before, $after);
    }

    public function testUpdateControllerPersistsFieldChangesAndCommentTimeline(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes (
                changeid, courseid, category, description, scope, approval_status,
                urgent, progress, created_by_id, assign_to, crm_ticket_reference
            ) VALUES (
                'CHG-UNIT-001', 'COURSE001', 'Content Update', 'Original description', 'Minor', '',
                0, 'Not Started', 1, '', ''
            )
        ");

        $response = $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'csrf_token' => 'change-update-csrf',
                'action' => 'update',
                'changeid' => 'CHG-UNIT-001',
                'assign_to' => 'TEST002',
                'crm_ticket_reference' => 'CRM-999',
                'category' => 'Schedule Change',
                'description' => 'Updated description',
                'scope' => 'Moderate',
                'approval_status' => 'Approved',
                'urgent' => '1',
                'progress' => 'In Progress',
                'new_comment' => 'Reviewed and updated',
                'hyperlinks' => ['https://example.com/review'],
                'descriptions' => ['Review doc'],
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'change-update-csrf']
        );

        $change = $this->db->query("
            SELECT assign_to, crm_ticket_reference, category, description, scope, approval_status, urgent, progress, modified_by_id
            FROM courses_changes
            WHERE changeid = 'CHG-UNIT-001'
        ")->fetch();

        $timeline = $this->db->query("
            SELECT field, new_value
            FROM courses_changes_timeline
            WHERE changeid = 'CHG-UNIT-001'
            ORDER BY rowid
        ")->fetchAll();

        $link = $this->db->query("
            SELECT url, description
            FROM courses_changes_links
            WHERE changeid = 'CHG-UNIT-001'
        ")->fetch();

        $fields = array_column($timeline, 'field');

        $this->assertSame(302, $response['status']);
        $this->assertSame('TEST002', $change['assign_to'] ?? null);
        $this->assertSame('CRM-999', $change['crm_ticket_reference'] ?? null);
        $this->assertSame('Schedule Change', $change['category'] ?? null);
        $this->assertSame('Updated description', $change['description'] ?? null);
        $this->assertSame('Moderate', $change['scope'] ?? null);
        $this->assertSame('Approved', $change['approval_status'] ?? null);
        $this->assertSame(1, (int) ($change['urgent'] ?? 0));
        $this->assertSame('In Progress', $change['progress'] ?? null);
        // The update stamps who modified it (TEST001, people.id 1).
        $this->assertSame(1, (int) ($change['modified_by_id'] ?? 0));
        $this->assertContains('assign_to', $fields);
        $this->assertContains('crm_ticket_reference', $fields);
        $this->assertContains('category', $fields);
        $this->assertContains('description', $fields);
        $this->assertContains('scope', $fields);
        $this->assertContains('approval_status', $fields);
        $this->assertContains('urgent', $fields);
        $this->assertContains('progress', $fields);
        $this->assertContains('link_added', $fields);
        $this->assertContains('comment', $fields);
        $this->assertSame('https://example.com/review', $link['url'] ?? null);
    }

    /**
     * Regression for issue #86: a pasted URL whose query string contains
     * ampersands (e.g. a Moodle book-chapter link) must render with a single
     * &amp; entity, never a double-encoded &amp;amp;. A browser HTML-decodes an
     * href exactly once, so &amp; reaches the server as a literal & (correct),
     * while &amp;amp; reaches it as a literal &amp; — which fuses the separator
     * into the previous value and silently drops the next query parameter.
     * The bug was pre-escaping the body with htmlspecialchars() *before*
     * handing it to Parsedown, which escapes a second time. Covers both the
     * description (view.php) and comment-timeline render paths.
     */
    public function testViewDoesNotDoubleEncodeAmpersandsInPastedUrls(): void
    {
        $url = 'https://moodle-950003-test.apps.silver.devops.gov.bc.ca/mod/book/view.php?id=1803&chapterid=1343';

        $this->db->exec("
            INSERT INTO courses_changes (
                changeid, courseid, category, description, scope, progress, created_by_id, modified_by_id
            ) VALUES (
                'CHG-AMP-001', 'COURSE001', 'Content Update',
                'Content ready for review: $url', 'Minor', 'In Progress', 1, 1
            )
        ");

        $this->db->exec("
            INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at)
            VALUES ('CHG-AMP-001', 'comment', NULL, 'Chapter link: $url', 1, 1700000000)
        ");

        $html = $this->renderPage('course-changes/view.php', ['id' => 'CHG-AMP-001']);

        // Correct, valid HTML: the browser decodes &amp; -> & before requesting,
        // so the chapterid parameter survives intact.
        $this->assertStringContainsString('id=1803&amp;chapterid=1343', $html);

        // The double-encoded form is the bug — it survives the browser's single
        // decode as a literal &amp; in the query string, breaking the link.
        $this->assertStringNotContainsString('id=1803&amp;amp;chapterid=1343', $html);
    }

    /**
     * The actor columns are people.id FKs; view.php joins people to render the
     * display name. This is the end-to-end proof that a stored id resolves to a
     * name on the page (the original bug stored — and showed — a raw value).
     */
    public function testViewRendersCreatorDisplayNameFromPersonId(): void
    {
        // Created by TEST001 (people.id 1, "Test User 1").
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by_id)
            VALUES ('CHG-NAME-001', 'COURSE001', 'Content Update', 'Some change', 'Minor', 'Not Started', 1)
        ");
        $this->db->exec("
            INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at)
            VALUES ('CHG-NAME-001', 'comment', NULL, 'A comment', 1, 1700000000)
        ");

        $html = $this->renderPage('course-changes/view.php', ['id' => 'CHG-NAME-001']);

        $this->assertStringContainsString('Test User 1', $html);
    }
}
