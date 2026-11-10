<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PartnerMigrationRequestTest extends TestCase
{
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 1 WHERE idir = 'TEST001';
            INSERT INTO partners (id, name, slug, status) VALUES
                (9001, 'Previous Learning Partner', 'previous-learning-partner', 'active'),
                (9002, 'Destination Learning Partner', 'destination-learning-partner', 'active');
            INSERT INTO courses (course_id, course_name, status, hub_published, learninghub_partner_id, course_name_slug, registration_link)
                VALUES ('MIGRATE1', 'Migration Course', 'Active', 1, 9001, 'migration-course', 'https://example.com/register');");
    }

    private function post(array $fields, array $session = ['csrf_token' => 'tok']): array
    {
        return $this->requestPage('partners/migrate.php', [], $fields, ['REMOTE_USER' => 'IDIR\\TEST001'], $session);
    }

    private function selection(string $action = 'preview'): array
    {
        return ['action' => $action, 'source_ids' => ['9001'], 'target_id' => '9002', 'development_ids' => ['9001'], 'csrf_token' => 'tok'];
    }

    private function reviewedSelection(): array
    {
        $response = $this->post($this->selection());
        $this->assertPageRenders($response);
        $this->assertStringContainsString('Move 1 courses', $response['body']);
        $this->assertSame(9001, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MIGRATE1'")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
        preg_match('/name="review_token" value="([a-f0-9]+)"/', $response['body'], $matches);
        $this->assertNotEmpty($matches[1] ?? '');
        return $this->selection('migrate') + ['review_token' => $matches[1]];
    }

    public function testSelectionDefaultsToActivePartnersAndPreservesAllStatusesWhenEditing(): void
    {
        $this->db->exec("INSERT INTO partners (id, name, status) VALUES (9003, 'Already Decommissioned', 'inactive')");
        $response = $this->requestPage('partners/migrate.php');
        $this->assertStringNotContainsString('id="source-9003"', $response['body']);
        $all = $this->requestPage('partners/migrate.php', ['show_all' => '1']);
        $this->assertStringContainsString('id="source-9003"', $all['body']);
        $edited = $this->post($this->selection('edit') + ['show_all' => '1']);
        $this->assertStringContainsString('id="source-9003"', $edited['body']);
        $this->assertStringContainsString('name="show_all" value="1"', $edited['body']);
    }

    public function testPsalsReviewDownloadAndSavedChecklistWorkBeforeAndAfterMigration(): void
    {
        $this->db->exec("UPDATE courses SET platform = 'PSA Learning System', item_code = 'ITEM-PSALS', elm_course_id = '123', hub_include_sync = 1 WHERE course_id = 'MIGRATE1';
            INSERT INTO partner_aliases (alias, partner_id) VALUES ('PREVIOUS-KEYWORD', 9001)");
        $review = $this->post($this->selection());
        $this->assertPageRenders($review);
        $this->assertStringContainsString('1 PSALS courses need their Learning Partner keyword reviewed in ELM', $review['body']);
        $this->assertStringContainsString('ITEM-PSALS', $review['body']);
        $this->assertStringContainsString('LM_CI_ID=123', $review['body']);
        $this->assertStringContainsString('1039', $review['body']);
        $this->assertStringContainsString('PREVIOUS-KEYWORD', $review['body']);
        $this->assertStringContainsString('GBC_ATWORK_CATALOG_KEYWORDS', $review['body']);
        $fields = $this->reviewedSelection();
        $download = $this->post(array_replace($fields, ['action' => 'download_psals']));
        $this->assertNull($download['error']);
        $this->assertStringContainsString('ITEM-PSALS', $download['body']);
        $this->assertStringContainsString('Required action', $download['body']);
        $this->assertSame(9001, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MIGRATE1'")->fetchColumn());
        $this->assertSame(403, $this->post(array_replace($fields, ['action' => 'download_psals', 'csrf_token' => 'wrong']))['status']);

        $this->post($fields);
        $reportId = (int)$this->db->query("SELECT id FROM audit_log WHERE event_type = 'partners.courses_migrated'")->fetchColumn();
        $saved = $this->requestPage('partners/migrate.php', ['report' => (string)$reportId]);
        $this->assertPageRenders($saved);
        $this->assertStringContainsString('Migration completed', $saved['body']);
        $this->assertStringContainsString('ITEM-PSALS', $saved['body']);
        $this->assertStringContainsString('Previous Learning Partner', $saved['body']);
        $this->assertStringContainsString('report=' . $reportId, $this->requestPage('partners/migrate.php')['body']);
        $csv = $this->requestPage('partners/migrate.php', ['report' => (string)$reportId, 'download' => 'psals']);
        $this->assertSame($download['body'], $csv['body']);
        $this->assertSame(404, $this->requestPage('partners/migrate.php', ['report' => '999999'])['status']);

        $this->db->exec("UPDATE people SET role_level = 0 WHERE idir = 'TEST001'");
        $this->assertSame(403, $this->requestPage('partners/migrate.php', ['report' => (string)$reportId])['status']);
        $this->assertSame(403, $this->requestPage('partners/migrate.php', ['report' => (string)$reportId, 'download' => 'psals'])['status']);
    }

    private function addNotificationRecipient(): void
    {
        $this->db->exec("INSERT INTO people (id, idir, name, email, account_type, role_level)
            VALUES (99011, 'MAILTEST', 'Alex Recipient', 'alex@example.test', 'partner', 0);
            INSERT INTO partner_contacts (partner_id, person_id, role) VALUES (9001, 99011, 'CLP Admin')");
    }

    public function testNotificationOptionDefaultsOffAndOrdinaryMigrationQueuesNoEmail(): void
    {
        $this->addNotificationRecipient();
        $response = $this->requestPage('partners/migrate.php');
        preg_match('/<input[^>]+id="notify_admins"[^>]*>/', $response['body'], $matches);
        $this->assertNotEmpty($matches[0] ?? '');
        $this->assertStringNotContainsString('checked', $matches[0]);
        $fields = $this->reviewedSelection();
        $this->post($fields);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $this->assertNotEmpty($this->db->query('SELECT retired_at FROM partner_contacts WHERE person_id = 99011')->fetchColumn());
    }

    public function testNotificationReviewEditDownloadAndMigrationUseTheReviewedChoice(): void
    {
        $this->addNotificationRecipient();
        $this->db->exec("UPDATE courses SET platform = 'PSA Learning System', item_code = 'ITEM-PSALS', elm_course_id = '123' WHERE course_id = 'MIGRATE1'");
        $fields = $this->selection() + ['notify_admins' => '1'];
        $preview = $this->post($fields);
        $this->assertPageRenders($preview);
        $this->assertStringContainsString('Hello, Alex Recipient,', $preview['body']);
        $this->assertStringContainsString('Your admin access has been turned off.', $preview['body']);
        $this->assertStringContainsString('will be queued when you move the courses.', $preview['body']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $edited = $this->post(array_replace($fields, ['action' => 'edit']));
        $this->assertMatchesRegularExpression('/<input[^>]+id="notify_admins"[^>]+checked/', $edited['body']);
        preg_match('/name="review_token" value="([a-f0-9]+)"/', $preview['body'], $matches);
        $fields['review_token'] = $matches[1];
        $download = $this->post(array_replace($fields, ['action' => 'download_psals']));
        $this->assertNull($download['error']);
        $this->assertStringContainsString('ITEM-PSALS', $download['body']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());

        $tampered = $this->post(array_replace($fields, ['action' => 'migrate', 'notify_admins' => '0']));
        $this->assertStringContainsString('changed since review', $tampered['body']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $this->assertSame(9001, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MIGRATE1'")->fetchColumn());

        $result = $this->post(array_replace($fields, ['action' => 'migrate']));
        $this->assertNull($result['error']);
        $queued = $this->db->query('SELECT * FROM email_queue')->fetchAll();
        $this->assertCount(1, $queued);
        $this->assertSame('alex@example.test', $queued[0]['recipient_email']);
        $this->assertSame('Alex Recipient', $queued[0]['recipient_name']);
        $this->assertSame('pending', $queued[0]['status']);
        $this->assertStringContainsString($queued[0]['body_html'], $preview['body']);
        $this->assertStringContainsString('/learninghub/partners/dashboard.php?partnerid=9002', $queued[0]['body_text']);

        $reportId = (int)$this->db->query("SELECT id FROM audit_log WHERE event_type = 'partners.courses_migrated'")->fetchColumn();
        $receipt = $this->requestPage('partners/migrate.php', ['report' => (string)$reportId]);
        $this->assertPageRenders($receipt);
        $this->assertStringContainsString('queued for delivery.', $receipt['body']);
        $this->assertStringContainsString('alex@example.test', $receipt['body']);
        $this->assertStringContainsString('Recipients queued by this migration', $receipt['body']);

        $dashboard = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => '9002'], [], ['REMOTE_USER' => 'IDIR\\MAILTEST']);
        $this->assertPageRenders($dashboard);
        $this->assertStringContainsString('Request Access', $dashboard['body']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE person_id = 99011 AND retired_at IS NULL')->fetchColumn());
    }

    public function testOldMigrationReceiptWithoutNotificationSnapshotStillRenders(): void
    {
        $this->post($this->reviewedSelection());
        $report = $this->db->query("SELECT id, context_json FROM audit_log WHERE event_type = 'partners.courses_migrated'")->fetch();
        $context = json_decode($report['context_json'], true);
        unset($context['admin_notifications']);
        $this->db->prepare('UPDATE audit_log SET context_json = ? WHERE id = ?')->execute([json_encode($context), $report['id']]);
        $response = $this->requestPage('partners/migrate.php', ['report' => (string)$report['id']]);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('Migration completed', $response['body']);
    }

    public function testLevelOneAdminReviewsAppliesAndSeesCourseHistory(): void
    {
        $fields = $this->reviewedSelection();
        $response = $this->post($fields);
        $this->assertRedirectsTo($response, '/partners/migrate.php');
        $this->assertFlashMessage($response, '1 courses moved to Destination Learning Partner');
        $this->assertSame(9002, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MIGRATE1'")->fetchColumn());
        $course = $this->requestPage('course.php', ['id' => 'MIGRATE1']);
        $this->assertPageRenders($course);
        $this->assertStringContainsString('Partner assignment history (1)', $course['body']);
        $this->assertStringContainsString('Previous Learning Partner', $course['body']);
        $this->assertStringContainsString('Destination Learning Partner', $course['body']);
        $partner = $this->requestPage('partner_view.php', ['id' => '9001']);
        $this->assertPageRenders($partner);
        $this->assertStringContainsString('This learning partner has been decommissioned', $partner['body']);
        $this->assertStringContainsString('Successor partner', $partner['body']);
        $this->assertStringContainsString('Destination Learning Partner', $partner['body']);
        $this->assertStringContainsString('partner_view.php?id=9002', $partner['body']);
        $this->assertStringContainsString('Courses transferred', $partner['body']);

        $replay = $this->post($fields);
        $this->assertPageRenders($replay);
        $this->assertStringContainsString('changed since review', $replay['body']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
    }

    public function testOrdinaryUserCannotReadOrSubmitMigration(): void
    {
        $fields = $this->reviewedSelection();
        $this->db->exec("UPDATE people SET role_level = 0 WHERE idir = 'TEST001'");
        $this->assertSame(403, $this->requestPage('partners/migrate.php')['status']);
        $this->assertSame(403, $this->post($fields)['status']);
        $this->assertSame(9001, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MIGRATE1'")->fetchColumn());
    }

    public function testPartnerAccountCannotUseMigrationEvenWithAdminRoleLevel(): void
    {
        $this->db->exec("UPDATE people SET account_type = 'partner', role_level = 2 WHERE idir = 'TEST001'");
        $response = $this->post($this->selection('migrate'));
        $this->assertNull($response['error']);
        $this->assertSame('', trim($response['body']));
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
    }

    public function testMissingCsrfAndMissingOrTamperedReviewCannotMigrate(): void
    {
        $fields = $this->reviewedSelection();
        $this->assertSame(403, $this->post(array_replace($fields, ['csrf_token' => 'wrong']))['status']);
        unset($fields['review_token']);
        $this->assertStringContainsString('changed since review', $this->post($fields)['body']);
        $fields['review_token'] = str_repeat('0', 64);
        $this->assertStringContainsString('changed since review', $this->post($fields)['body']);
        $this->assertSame(9001, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MIGRATE1'")->fetchColumn());
    }

    public function testPublisherExportsNewPartnerAndDevelopmentCreditWithoutChangingCourseIdentity(): void
    {
        $this->post($this->reviewedSelection());
        $dir = sys_get_temp_dir() . '/partner-feed-' . bin2hex(random_bytes(8)) . '/';
        mkdir($dir);
        $code = 'define("DATABASE_PATH", ' . var_export($this->dbPath(), true) . '); '
            . 'define("PUBLISH_DIR", ' . var_export($dir, true) . '); '
            . 'require ' . var_export(dirname(__DIR__, 2) . '/sync/feed-publish.php', true) . ';';
        try {
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $exitCode);
            $this->assertSame(0, $exitCode, implode("\n", $output));
            $feed = json_decode(file_get_contents($dir . 'bcps-corporate-learning-courses.json'), true, 512, JSON_THROW_ON_ERROR);
            $matches = array_values(array_filter($feed['items'], fn ($course) => $course['_course_id'] === 'MIGRATE1'));
            $this->assertCount(1, $matches);
            $this->assertSame('Destination Learning Partner', $matches[0]['_learning_partner']);
            $this->assertSame('Destination Learning Partner', $matches[0]['author']);
            $this->assertSame('migration-course', $matches[0]['_slug']);
            $this->assertSame('https://example.com/register', $matches[0]['url']);
            $this->assertSame('Previous Learning Partner', $matches[0]['_development_partners'][0]['name']);
            $partners = json_decode(file_get_contents($dir . 'bcps-corporate-learning-partners.json'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertContains(9002, array_column($partners, 'id'));
            $this->assertNotContains(9001, array_column($partners, 'id'));
            $developers = json_decode(file_get_contents($dir . 'bcps-development-partners.json'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertContains('Previous Learning Partner', array_column($developers, 'name'));
        } finally {
            foreach (glob($dir . '*.json') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testHistoryMigrationCanRunTwiceWithoutChangingAssignments(): void
    {
        $this->db->exec('DROP TRIGGER course_partner_assignment_history; DROP TABLE course_partner_history');
        $response = $this->requestPage('partners/migrate.php');
        $this->assertPageRenders($response);
        $this->assertStringContainsString('needs to be installed', $response['body']);
        $code = 'define("DATABASE_PATH", ' . var_export($this->dbPath(), true) . '); '
            . 'require ' . var_export(dirname(__DIR__, 2) . '/tools/migrate_course_partner_history.php', true) . ';';
        for ($i = 0; $i < 2; $i++) {
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $exitCode);
            $this->assertSame(0, $exitCode, implode("\n", $output));
        }
        $this->assertSame(9001, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MIGRATE1'")->fetchColumn());
        $this->post($this->reviewedSelection());
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
    }

    public function testOldPortalCannotAcceptCoursesOrNewAccessAfterMigration(): void
    {
        $this->post($this->reviewedSelection());
        $response = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => '9001']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('This learning partner is inactive', $response['body']);
        $response = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => '9001'], ['action' => 'create_course']);
        $this->assertPageRenders($response, 403);
        require_once __DIR__ . '/../../includes/partner_service.php';
        $result = createPartnerContactRequest($this->db, 9001, ['idir' => 'TEST001', 'name' => 'Test User', 'email' => 'test@example.com']);
        $this->assertSame('danger', $result['type']);
        $this->assertFalse($result['queued']);
    }

    public function testInactivePartnerWithNoAuditHistoryShowsUnknownDetails(): void
    {
        $this->db->exec("UPDATE partners SET status = 'inactive' WHERE id = 9001;
            DELETE FROM audit_log WHERE entity_type = 'partners' AND entity_id = '9001'");
        $response = $this->requestPage('partner_view.php', ['id' => '9001']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('This learning partner has been decommissioned', $response['body']);
        $this->assertStringContainsString('Not recorded', $response['body']);
        $this->assertStringContainsString('No successor partner recorded.', $response['body']);
    }

    public function testFormerAdministratorMustRequestAndReceiveSuccessorAccess(): void
    {
        $this->db->exec("UPDATE people SET account_type = 'partner', role_level = 0 WHERE id = 3;
            INSERT INTO partner_contacts (partner_id, person_id, role) VALUES (9001, 3, 'CLP Admin')");
        $formerAdmin = ['REMOTE_USER' => 'IDIR\\TEST003'];
        $before = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => '9001'], [], $formerAdmin);
        $this->assertPageRenders($before);
        $this->assertStringNotContainsString('Access Restricted', $before['body']);

        $this->post($this->reviewedSelection());
        $this->assertNotEmpty($this->db->query('SELECT retired_at FROM partner_contacts WHERE partner_id = 9001')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 9002')->fetchColumn());
        $oldContacts = $this->requestPage('partners/index.php', ['edit' => '9001']);
        $this->assertPageRenders($oldContacts);
        $this->assertStringContainsString('Retired contacts (1)', $oldContacts['body']);
        $this->assertStringContainsString('Its contact memberships are retired', $oldContacts['body']);
        $this->assertStringNotContainsString('value="restore_contact"', $oldContacts['body']);
        $this->assertStringNotContainsString('value="add_contact"', $oldContacts['body']);
        $destination = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => '9002'], [], $formerAdmin);
        $this->assertPageRenders($destination);
        $this->assertStringContainsString('Access Restricted', $destination['body']);
        $this->assertStringContainsString('Request Access', $destination['body']);

        $attempt = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => '9002'], [
            'action' => 'update',
            'CourseID' => 'MIGRATE1',
            'CourseName' => 'Unauthorized change',
            'csrf_token' => 'tok',
        ], $formerAdmin, ['csrf_token' => 'tok']);
        $this->assertStringContainsString('Access Restricted', $attempt['body']);
        $this->assertSame('Migration Course', $this->db->query("SELECT course_name FROM courses WHERE course_id = 'MIGRATE1'")->fetchColumn());

        $request = $this->requestPage('learninghub/partners/contact-request.php', [], [
            'partner_id' => '9002',
            'partner_name' => 'Destination Learning Partner',
            'name' => 'Test User 3',
            'email' => 'test3@example.com',
            'idir' => 'TEST003',
            'csrf_token' => 'tok',
        ], $formerAdmin, ['csrf_token' => 'tok']);
        $this->assertNull($request['error']);
        $this->assertSame(302, $request['status']);
        $pending = $this->db->query("SELECT id, status FROM access_requests WHERE partner_id = 9002")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('Pending', $pending['status']);
        $waiting = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => '9002'], [], $formerAdmin);
        $this->assertStringContainsString('Access Restricted', $waiting['body']);

        $approval = $this->requestPage('partners/index.php', ['tab' => 'requests'], [
            'action' => 'approve_contact_request',
            'request_id' => (string)$pending['id'],
            'csrf_token' => 'tok',
        ], ['REMOTE_USER' => 'IDIR\\TEST001'], ['csrf_token' => 'tok']);
        $this->assertNull($approval['error']);
        $this->assertSame('Approved', $this->db->query('SELECT status FROM access_requests WHERE partner_id = 9002')->fetchColumn());
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 9002 AND person_id = 3 AND retired_at IS NULL')->fetchColumn());
        $approved = $this->requestPage('learninghub/partners/dashboard.php', ['partnerid' => '9002'], [], $formerAdmin);
        $this->assertPageRenders($approved);
        $this->assertStringNotContainsString('Access Restricted', $approved['body']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 9001 AND retired_at IS NULL')->fetchColumn());
    }

    public function testPendingOldPartnerRequestCannotRecreateRetiredAccess(): void
    {
        $this->db->exec("INSERT INTO access_requests (idir, kind, partner_id, name, email, status)
            VALUES ('TEST003', 'partner_contact', 9001, 'Test User 3', 'test3@example.com', 'Pending')");
        $requestId = (int)$this->db->lastInsertId();
        $this->post($this->reviewedSelection());
        $approval = $this->requestPage('partners/index.php', ['tab' => 'requests'], [
            'action' => 'approve_contact_request',
            'request_id' => (string)$requestId,
            'csrf_token' => 'tok',
        ], ['REMOTE_USER' => 'IDIR\\TEST001'], ['csrf_token' => 'tok']);
        $this->assertNull($approval['error']);
        $this->assertStringContainsString('This partner is decommissioned', $approval['body']);
        $this->assertSame('Pending', $this->db->query('SELECT status FROM access_requests WHERE partner_id = 9001')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts')->fetchColumn());
    }

    public function testAccessMigrationRetiresLegacyMembershipsOnceAndPreservesOtherAccess(): void
    {
        $this->db->exec("DROP TRIGGER partner_decommission_retire_contacts;
            DROP TRIGGER partner_contacts_reject_inactive_insert;
            DROP TRIGGER partner_contacts_reject_inactive_restore;
            UPDATE partners SET status = 'inactive' WHERE id = 9001;
            INSERT INTO partner_contacts (partner_id, person_id) VALUES (9001, 1), (9002, 1);
            INSERT INTO partner_contacts (partner_id, person_id, retired_at) VALUES (9001, 3, '2025-01-01 10:00:00')");
        $response = $this->requestPage('partners/migrate.php');
        $this->assertStringContainsString('migrate_partner_decommission_access.php', $response['body']);
        $people = $this->db->query('SELECT * FROM people ORDER BY id')->fetchAll();
        $auditStart = (int)$this->db->query('SELECT MAX(id) FROM audit_log')->fetchColumn();
        $code = 'define("DATABASE_PATH", ' . var_export($this->dbPath(), true) . '); '
            . 'require ' . var_export(dirname(__DIR__, 2) . '/tools/migrate_partner_decommission_access.php', true) . ';';
        for ($i = 0; $i < 2; $i++) {
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $exitCode);
            $this->assertSame(0, $exitCode, implode("\n", $output));
            $this->assertStringContainsString('Retired ' . (1 - $i) . ' active contact memberships', implode("\n", $output));
        }
        require_once __DIR__ . '/../../includes/partner_migration_service.php';
        $this->assertTrue(partnerDecommissionAccessReady($this->db));
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 9001 AND retired_at IS NULL')->fetchColumn());
        $this->assertNull($this->db->query('SELECT retired_at FROM partner_contacts WHERE partner_id = 9002')->fetchColumn());
        $this->assertSame('2025-01-01 10:00:00', $this->db->query('SELECT retired_at FROM partner_contacts WHERE person_id = 3')->fetchColumn());
        $this->assertSame($people, $this->db->query('SELECT * FROM people ORDER BY id')->fetchAll());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE entity_type = 'partner_contacts' AND action = 'update' AND id > $auditStart")->fetchColumn());
        $this->assertSame(9001, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MIGRATE1'")->fetchColumn());
    }
}
