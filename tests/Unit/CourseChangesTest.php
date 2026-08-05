<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class CourseChangesTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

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
            SELECT cc.changeid, cc.courseid, cc.category, cc.description, cc.scope, cc.assign_to_id,
                   cc.crm_ticket_reference, cc.created_by_id,
                   creator.idir AS created_by_idir, creator.name AS created_by_name,
                   assignee.idir AS assigned_idir, assignee.name AS assigned_name
            FROM courses_changes cc
            LEFT JOIN people creator ON creator.id = cc.created_by_id
            LEFT JOIN people assignee ON assignee.id = cc.assign_to_id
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
        // assign_to (POSTed as the idir TEST002) resolves to that person's people.id (2),
        // and joins back to their name — not a stored free-text value. (#108)
        $this->assertSame(2, (int) ($created['assign_to_id'] ?? 0));
        $this->assertSame('TEST002', $created['assigned_idir'] ?? null);
        $this->assertSame('Test User 2', $created['assigned_name'] ?? null);
        // created_by_id resolves to the logged-in user (TEST001, people.id 1) —
        // NOT a stored display name. This is the bug fix.
        $this->assertSame(1, (int) ($created['created_by_id'] ?? 0));
        $this->assertSame('TEST001', $created['created_by_idir'] ?? null);
        $this->assertSame('Test User 1', $created['created_by_name'] ?? null);
        $this->assertSame('https://example.com/guide', $links->fetch()['url'] ?? null);
        $this->assertSame('creation', $timelineRows[0]['field'] ?? null);
        $this->assertSame('link_added', $timelineRows[1]['field'] ?? null);
        // The initial comment is a first-class row in courses_changes_comments,
        // NOT a timeline event. (#106)
        $this->assertNotContains('comment', array_column($timelineRows, 'field'));

        $commentStmt = $this->db->prepare(
            "SELECT comment, created_by_id FROM courses_changes_comments WHERE changeid = ?"
        );
        $commentStmt->execute([$created['changeid']]);
        $commentRow = $commentStmt->fetch();
        $this->assertSame('Starting work now', $commentRow['comment'] ?? null);
        $this->assertSame(1, (int) ($commentRow['created_by_id'] ?? 0));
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

    public function testUpdateControllerPersistsFieldChangesAndComment(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes (
                changeid, courseid, category, description, scope, approval_status,
                urgent, progress, created_by_id, assign_to_id, crm_ticket_reference
            ) VALUES (
                'CHG-UNIT-001', 'COURSE001', 'Content Update', 'Original description', 'Minor', '',
                0, 'Not Started', 1, NULL, ''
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
            SELECT cc.assign_to_id, cc.crm_ticket_reference, cc.category, cc.description, cc.scope,
                   cc.approval_status, cc.urgent, cc.progress, cc.modified_by_id,
                   assignee.name AS assigned_name
            FROM courses_changes cc
            LEFT JOIN people assignee ON assignee.id = cc.assign_to_id
            WHERE cc.changeid = 'CHG-UNIT-001'
        ")->fetch();

        $timeline = $this->db->query("
            SELECT field, previous_value, new_value
            FROM courses_changes_timeline
            WHERE changeid = 'CHG-UNIT-001'
            ORDER BY rowid
        ")->fetchAll();
        $assignEntry = null;
        foreach ($timeline as $t) {
            if ($t['field'] === 'assign_to') {
                $assignEntry = $t;
                break;
            }
        }

        $link = $this->db->query("
            SELECT url, description
            FROM courses_changes_links
            WHERE changeid = 'CHG-UNIT-001'
        ")->fetch();

        $fields = array_column($timeline, 'field');

        $this->assertSame(302, $response['status']);
        // The picker token (idir TEST002) resolves to people.id 2; the timeline logs
        // the change as before/after NAMES (unassigned -> Test User 2). (#108)
        $this->assertSame(2, (int) ($change['assign_to_id'] ?? 0));
        $this->assertSame('Test User 2', $change['assigned_name'] ?? null);
        $this->assertNotNull($assignEntry, 'an assign_to timeline entry should be logged');
        $this->assertNull($assignEntry['previous_value']); // was unassigned
        $this->assertSame('Test User 2', $assignEntry['new_value']);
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
        // The comment is a first-class row in courses_changes_comments, not a
        // timeline event. (#106)
        $this->assertNotContains('comment', $fields);
        $comment = $this->db->query(
            "SELECT comment FROM courses_changes_comments WHERE changeid = 'CHG-UNIT-001'"
        )->fetch();
        $this->assertSame('Reviewed and updated', $comment['comment'] ?? null);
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
            INSERT INTO courses_changes_comments (changeid, comment, created_by_id, created_at)
            VALUES ('CHG-AMP-001', 'Chapter link: $url', 1, 1700000000)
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
            INSERT INTO courses_changes_comments (changeid, comment, created_by_id, created_at)
            VALUES ('CHG-NAME-001', 'A comment', 1, 1700000000)
        ");

        $html = $this->renderPage('course-changes/view.php', ['id' => 'CHG-NAME-001']);

        $this->assertStringContainsString('Test User 1', $html);
    }

    /**
     * The people-picker submits a people.id (not an idir); resolvePersonId()
     * accepts it directly and the controller stores it as assign_to_id. (#108)
     */
    public function testCreateResolvesAssigneeFromPeopleIdToken(): void
    {
        $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'csrf_token' => 'change-pid-csrf',
                'action' => 'create',
                'courseid' => 'COURSE001',
                'category' => 'Content Update',
                'description' => 'Picker submits a people.id',
                'scope' => 'Minor',
                'assign_to' => '2',
                'skip_notifications' => '1',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'change-pid-csrf']
        );

        $assignId = $this->db->query(
            "SELECT assign_to_id FROM courses_changes ORDER BY rowid DESC LIMIT 1"
        )->fetchColumn();

        $this->assertSame(2, (int) $assignId);
    }

    /**
     * A blank assignee (the common "let the team decide" case) stores NULL —
     * the request is unassigned, never a stray empty string. (#108)
     */
    public function testCreateLeavesAssigneeNullWhenBlank(): void
    {
        $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'csrf_token' => 'change-blank-csrf',
                'action' => 'create',
                'courseid' => 'COURSE001',
                'category' => 'Content Update',
                'description' => 'No assignee suggested',
                'scope' => 'Minor',
                'assign_to' => '',
                'skip_notifications' => '1',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'change-blank-csrf']
        );

        $assignId = $this->db->query(
            "SELECT assign_to_id FROM courses_changes ORDER BY rowid DESC LIMIT 1"
        )->fetchColumn();

        $this->assertNull($assignId);
    }
}
