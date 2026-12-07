<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class PartnerMigrationTest extends TestCase
{
    private \Actor $actor;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/partner_migration_service.php';
        require_once __DIR__ . '/../../includes/partner_service.php';
        require_once __DIR__ . '/../../includes/course/_partner_history.php';
        require_once __DIR__ . '/../../sync/includes/partner_resolver.php';
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec("INSERT INTO people (id, idir, name, role_level) VALUES (99001, 'MIGRATOR', 'Migration Admin', 1)");
        $this->actor = new \Actor('MIGRATOR', 99001, 1);
        $this->db->sqliteCreateFunction('audit_actor', fn () => 'MIGRATOR', 0);
        $this->db->exec(
            "INSERT INTO partners (id, name, slug, status) VALUES
                (9001, 'Old A', 'old-a', 'active'), (9002, 'Old B', 'old-b', 'active'),
                (9003, 'New Partner', 'new-partner', 'active'), (9004, 'Unrelated', 'unrelated', 'active');
             INSERT INTO courses (course_id, course_name, learninghub_partner_id, status, hub_published, course_name_slug, registration_link) VALUES
                ('MA', 'Active A', 9001, 'Active', 1, 'active-a', 'https://example.com/a'),
                ('MB', 'Draft B', 9002, 'Draft', 1, 'draft-b', 'https://example.com/b'),
                ('MC', 'Inactive B', 9002, 'Inactive', 0, 'inactive-b', 'https://example.com/c'),
                ('MT', 'Target course', 9003, 'Active', 1, 'target-course', 'https://example.com/t');
             INSERT INTO partner_aliases (alias, partner_id) VALUES ('OA', 9001), ('OB', 9002);
             INSERT INTO partner_contacts (partner_id, person_id, role) VALUES (9001, 99001, 'Admin');
             INSERT INTO development_partners (id, name, status) VALUES (9901, 'Existing credit', 'active');
             INSERT INTO courses_development_partners (course_id, development_partner_id) VALUES ('MB', 9901);"
        );
    }

    private function move(?array $plan = null): array
    {
        $plan ??= previewPartnerMigration($this->db, [9001, 9002], 9003, [9002]);
        return migratePartnerCourses(
            $this->db,
            $this->actor,
            [9001, 9002],
            9003,
            [9002],
            partnerMigrationReviewToken($plan, 'session-key'),
            'session-key',
            $plan['admin_notifications']['enabled']
        );
    }

    public function testMovesEveryStatusPreservingCourseIdentityAndRetiringSourceAccess(): void
    {
        $before = $this->db->query('SELECT * FROM courses ORDER BY course_id')->fetchAll();
        $plan = previewPartnerMigration($this->db, [9002, 9001, 9001], 9003, [9002]);
        $this->assertSame(3, $plan['course_count']);
        $this->assertSame(1, $plan['hub_count']);
        $this->assertSame(1, $plan['contact_count']);
        $this->assertSame('success', $this->move($plan)['type']);
        $after = $this->db->query('SELECT * FROM courses ORDER BY course_id')->fetchAll();
        foreach ($before as $i => $course) {
            if ($course['course_id'] !== 'MT') {
                $this->assertSame(9003, (int)$after[$i]['learninghub_partner_id']);
                $this->assertSame(99001, (int)$after[$i]['modified_by_person_id']);
                $this->assertNotEmpty($after[$i]['modified_at']);
                foreach (['learninghub_partner_id', 'modified_by_person_id', 'modified_at'] as $field) {
                    unset($before[$i][$field], $after[$i][$field]);
                }
            }
        }
        $this->assertSame($before, $after);
        $this->assertSame(['inactive', 'inactive', 'active', 'active'], $this->db->query('SELECT status FROM partners ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame(9001, (int)$this->db->query('SELECT partner_id FROM partner_contacts')->fetchColumn());
        $this->assertNotEmpty($this->db->query('SELECT retired_at FROM partner_contacts')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 9003')->fetchColumn());
        $this->assertSame(3, (int)$this->db->query('SELECT COUNT(*) FROM courses_development_partners')->fetchColumn());
        $this->assertSame(3, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
        $entry = coursePartnerHistoryLoad($this->db, 'MA')[0];
        $this->assertSame('Old A', $entry['from_partner_name']);
        $this->assertSame('New Partner', $entry['to_partner_name']);
        $this->assertSame('MIGRATOR', $entry['changed_by']);
        $this->assertNotEmpty($entry['changed_at']);
        $decommission = partnerDecommissionDetails($this->db, 9001);
        $this->assertSame('MIGRATOR', $decommission['actor']);
        $this->assertSame('Migration Admin', $decommission['actor_name']);
        $this->assertSame(9003, $decommission['successor_id']);
        $this->assertSame('New Partner', $decommission['successor_name']);
        $this->assertSame(1, $decommission['courses_moved']);
        $this->assertNotEmpty($decommission['decommissioned_at']);
        $this->assertFalse($decommission['recovered_from_course_history']);
        foreach (['OA', 'oa', 'OB', 'Old A', 'Old B'] as $alias) {
            $this->assertSame([9003, 'New Partner'], resolvePartnerAlias($this->db, $alias));
        }
        $this->assertSame([], $this->db->query('PRAGMA foreign_key_check')->fetchAll());
    }

    public function testReusesAndReactivatesDevelopmentPartnerWithoutDuplicateCredit(): void
    {
        $this->db->exec("INSERT INTO development_partners (id, name, status) VALUES (9902, 'old b', 'inactive');
            INSERT INTO courses_development_partners (course_id, development_partner_id) VALUES ('MB', 9902)");
        $this->assertSame('success', $this->move()['type']);
        $this->assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM development_partners')->fetchColumn());
        $this->assertSame('active', $this->db->query('SELECT status FROM development_partners WHERE id = 9902')->fetchColumn());
        $this->assertSame(3, (int)$this->db->query('SELECT COUNT(*) FROM courses_development_partners')->fetchColumn());
    }

    public function testChangedCoursesRequireAnotherReviewAndReplayDoesNothing(): void
    {
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002]);
        $this->db->exec("INSERT INTO courses (course_id, learninghub_partner_id) VALUES ('LATE', 9001)");
        $this->assertSame('warning', $this->move($plan)['type']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002]);
        $this->assertSame('success', $this->move($plan)['type']);
        $this->assertSame('warning', $this->move($plan)['type']);
        $this->assertSame(4, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
    }

    public function testFailureRollsBackCoursesPartnersDevelopmentAliasesAndHistory(): void
    {
        $this->db->exec("CREATE TRIGGER fail_alias BEFORE INSERT ON partner_aliases BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        $result = $this->move();
        $this->assertSame('danger', $result['type']);
        $this->assertSame([9001, 9002, 9002, 9003], array_map('intval', $this->db->query('SELECT learninghub_partner_id FROM courses ORDER BY course_id')->fetchAll(\PDO::FETCH_COLUMN)));
        $this->assertSame(4, (int)$this->db->query("SELECT COUNT(*) FROM partners WHERE status = 'active'")->fetchColumn());
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM development_partners')->fetchColumn());
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM courses_development_partners')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE event_type = 'partners.decommissioned'")->fetchColumn());
        $this->assertNull($this->db->query('SELECT retired_at FROM partner_contacts')->fetchColumn());
    }

    public function testSourceContactsRetireAcrossRolesWithoutChangingOtherMembershipsOrPeople(): void
    {
        $this->db->exec("INSERT INTO people (id, idir, name, role_level, account_type)
                VALUES (99002, 'FORMER', 'Former Admin', 0, 'partner'), (99003, 'RETIRED', 'Already Retired', 0, 'partner');
            INSERT INTO partner_contacts (partner_id, person_id, role) VALUES
                (9001, 99002, 'CLP Admin'), (9002, 99002, ''), (9002, 99001, 'CLP Committee member'),
                (9003, 99002, 'CLP Admin'), (9004, 99001, 'CLP Admin');
            INSERT INTO partner_contacts (partner_id, person_id, retired_at) VALUES (9001, 99003, '2025-01-01 10:00:00')");
        $people = $this->db->query('SELECT * FROM people ORDER BY id')->fetchAll();
        $this->assertSame('success', $this->move()['type']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE partner_id IN (9001, 9002) AND retired_at IS NULL')->fetchColumn());
        $this->assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE partner_id IN (9003, 9004) AND retired_at IS NULL')->fetchColumn());
        $this->assertSame('2025-01-01 10:00:00', $this->db->query('SELECT retired_at FROM partner_contacts WHERE person_id = 99003')->fetchColumn());
        $this->assertSame($people, $this->db->query('SELECT * FROM people ORDER BY id')->fetchAll());
        $events = $this->db->query("SELECT context_json FROM audit_log WHERE event_type = 'partners.decommissioned'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(4, array_sum(array_map(fn ($json) => json_decode($json, true)['contacts_retired'], $events)));
    }

    public function testContactAddedAfterReviewRequiresAnotherReview(): void
    {
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002]);
        $this->db->exec("INSERT INTO partner_contacts (partner_id, person_id) VALUES (9002, 99001)");
        $this->assertSame('warning', $this->move($plan)['type']);
        $this->assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE retired_at IS NULL')->fetchColumn());
    }

    public function testManualDecommissionRetiresContactsAndBlocksNewGrantsAndRestores(): void
    {
        $contactId = (int)$this->db->query('SELECT id FROM partner_contacts')->fetchColumn();
        $this->db->exec("UPDATE partners SET status = 'inactive' WHERE id = 9001");
        $this->assertNotEmpty($this->db->query('SELECT retired_at FROM partner_contacts')->fetchColumn());
        $this->assertSame('danger', restorePartnerContact($this->db, 9001, $contactId)['type']);
        $this->assertSame('danger', createLinkedPartnerContact($this->db, 9001, ['idir' => 'NEW', 'name' => 'New Admin'])['type']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM people WHERE idir = 'NEW'")->fetchColumn());

        $this->db->exec("UPDATE partners SET status = 'active' WHERE id = 9001");
        $this->assertNotEmpty($this->db->query('SELECT retired_at FROM partner_contacts')->fetchColumn(), 'Reactivation must not silently restore access.');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('inactiveGrantWrites')]
    public function testDatabaseRejectsDirectActiveGrantsOnInactivePartner(string $sql): void
    {
        $this->db->exec("UPDATE partners SET status = 'inactive' WHERE id = 9001");
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('Cannot grant access to an inactive partner');
        $this->db->exec($sql);
    }

    public static function inactiveGrantWrites(): array
    {
        return [
            ['INSERT INTO partner_contacts (partner_id, person_id) VALUES (9001, 99001)'],
            ['UPDATE partner_contacts SET retired_at = NULL WHERE partner_id = 9001'],
        ];
    }

    public function testEmptyPartnerStillRecordsDecommissionDateActorAndSuccessor(): void
    {
        $plan = previewPartnerMigration($this->db, [9004], 9003, []);
        $result = migratePartnerCourses(
            $this->db,
            $this->actor,
            [9004],
            9003,
            [],
            partnerMigrationReviewToken($plan, 'session-key'),
            'session-key'
        );
        $this->assertSame('success', $result['type']);
        $decommission = partnerDecommissionDetails($this->db, 9004);
        $this->assertSame(0, $decommission['courses_moved']);
        $this->assertSame('MIGRATOR', $decommission['actor']);
        $this->assertSame(9003, $decommission['successor_id']);
        $this->assertNotEmpty($decommission['decommissioned_at']);
    }

    public function testEarlierMigrationDetailsCanBeRecoveredFromMatchingHistory(): void
    {
        $this->assertSame('success', $this->move()['type']);
        $this->db->exec("DELETE FROM audit_log WHERE event_type = 'partners.decommissioned';
            UPDATE audit_log SET created_at = '2026-10-29 10:00:00' WHERE entity_type = 'partners' AND action = 'update';
            UPDATE course_partner_history SET changed_at = '2026-10-29 10:00:00'");
        $decommission = partnerDecommissionDetails($this->db, 9002);
        $this->assertSame('2026-10-29 10:00:00', $decommission['decommissioned_at']);
        $this->assertSame('MIGRATOR', $decommission['actor']);
        $this->assertSame(9003, $decommission['successor_id']);
        $this->assertSame(2, $decommission['courses_moved']);
        $this->assertTrue($decommission['recovered_from_course_history']);

        $this->db->exec("UPDATE course_partner_history SET changed_by = 'someone-else'");
        $this->assertNull(partnerDecommissionDetails($this->db, 9002)['successor_name']);
    }

    public function testDecommissionKeepsSuccessorNameAfterPartnerIsDeleted(): void
    {
        $this->assertSame('success', $this->move()['type']);
        $this->db->exec('UPDATE courses SET learninghub_partner_id = NULL WHERE learninghub_partner_id = 9003;
            DELETE FROM partner_aliases WHERE partner_id = 9003;
            DELETE FROM partners WHERE id = 9003');
        $decommission = partnerDecommissionDetails($this->db, 9001);
        $this->assertNull($decommission['successor_id']);
        $this->assertSame('New Partner', $decommission['successor_name']);
    }

    public function testManualDecommissionDoesNotInventSuccessorOrMissingHistory(): void
    {
        $this->assertNull(partnerDecommissionDetails($this->db, 9004));
        $this->db->exec("UPDATE partners SET status = 'inactive' WHERE id = 9004");
        $decommission = partnerDecommissionDetails($this->db, 9004);
        $this->assertSame('MIGRATOR', $decommission['actor']);
        $this->assertNull($decommission['successor_name']);
        $this->assertNull($decommission['courses_moved']);
    }

    public function testLaterManualDecommissionSupersedesEarlierMigration(): void
    {
        $this->assertSame('success', $this->move()['type']);
        $this->db->exec("UPDATE partners SET status = 'active' WHERE id = 9001;
            UPDATE partners SET status = 'inactive' WHERE id = 9001");
        $decommission = partnerDecommissionDetails($this->db, 9001);
        $this->assertSame('MIGRATOR', $decommission['actor']);
        $this->assertNull($decommission['successor_name']);
    }

    public function testNonAdminCannotMigrateEvenWithValidReview(): void
    {
        $this->actor = new \Actor('MIGRATOR', 99001, 0);
        $this->assertSame('danger', $this->move()['type']);
        $this->assertSame(9001, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MA'")->fetchColumn());
    }

    public function testHistoryTracksOrdinaryReassignmentsAndSurvivesPartnerDeletion(): void
    {
        $this->db->exec("UPDATE courses SET learninghub_partner_id = 9004 WHERE course_id = 'MA';
            UPDATE courses SET learninghub_partner_id = 9004 WHERE course_id = 'MA';
            UPDATE courses SET learninghub_partner_id = NULL WHERE course_id = 'MA';
            DELETE FROM partners WHERE id = 9004");
        $history = coursePartnerHistoryLoad($this->db, 'MA');
        $this->assertCount(2, $history);
        $this->assertSame('Unrelated', $history[0]['from_partner_name']);
        $this->assertNull($history[0]['from_partner_id']);
        $this->assertNull($history[0]['to_partner_name']);
        $this->assertSame('Unrelated', $history[1]['to_partner_name']);
        $this->assertNull($history[1]['to_partner_id']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSelections')]
    public function testInvalidSelectionIsRejected(array $sources, int $target, array $development): void
    {
        $this->expectException(\InvalidArgumentException::class);
        previewPartnerMigration($this->db, $sources, $target, $development);
    }

    public static function invalidSelections(): array
    {
        return [
            'empty' => [[], 9003, []],
            'self' => [[9001], 9001, []],
            'missing target' => [[9001], 99999, []],
            'missing source' => [[99999], 9003, []],
            'malformed' => [['9001oops'], 9003, []],
            'nested' => [[[9001]], 9003, []],
            'unselected development' => [[9001], 9003, [9002]],
        ];
    }

    public function testInactiveDestinationIsRejected(): void
    {
        $this->db->exec("UPDATE partners SET status = 'inactive' WHERE id = 9003");
        $this->expectException(\InvalidArgumentException::class);
        previewPartnerMigration($this->db, [9001], 9003, []);
    }

    public function testPartnerChoicesDefaultToActiveAndCanIncludeOtherStatuses(): void
    {
        $this->db->exec("UPDATE partners SET status = 'inactive' WHERE id = 9001;
            UPDATE partners SET status = 'requested' WHERE id = 9002;
            UPDATE partners SET status = 'rejected' WHERE id = 9004");
        $this->assertSame([9003], array_column(partnerMigrationOptions($this->db), 'id'));
        $this->assertCount(4, partnerMigrationOptions($this->db, true));
        $this->assertSame(1, previewPartnerMigration($this->db, [9001], 9003, [])['course_count']);
    }

    public function testPsalsChecklistIncludesInactiveAndExcludedCoursesAndSurvivesLaterEdits(): void
    {
        $this->db->exec("UPDATE courses SET platform = 'PSA Learning System', item_code = 'ITEM-A', elm_course_id = '123', hub_include_sync = 1 WHERE course_id = 'MA';
            UPDATE courses SET platform = 'PSA Learning System', status = 'Inactive', hub_include_sync = 0 WHERE course_id = 'MB'");
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002]);
        $this->assertCount(2, $plan['psals_courses']);
        $this->assertSame(['MA', 'MB'], array_column($plan['psals_courses'], 'course_id'));
        $this->assertSame([1, 0], array_column($plan['psals_courses'], 'hub_include_sync'));
        $this->assertSame(['Old A', 'Old B'], array_column($plan['psals_courses'], 'source_partner_name'));
        $result = $this->move($plan);
        $this->assertSame('success', $result['type']);
        $report = partnerMigrationReport($this->db, $result['report_id']);
        $this->assertSame('MIGRATOR', $report['actor']);
        $this->assertSame(partnerMigrationChecklist($plan), $report['checklist']);
        $this->db->exec("UPDATE courses SET course_name = 'Renamed', elm_course_id = '999' WHERE course_id = 'MA';
            UPDATE partners SET name = 'Renamed destination' WHERE id = 9003");
        $this->assertSame($report, partnerMigrationReport($this->db, $result['report_id']));
        $this->assertSame($result['report_id'], (int)recentPartnerMigrationReports($this->db)[0]['id']);
        $this->assertNull(partnerMigrationReport($this->db, 999999));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('psalsReviewFields')]
    public function testPsalsMetadataChangedAfterReviewRequiresAnotherReview(string $field, string $value): void
    {
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002]);
        $this->db->prepare("UPDATE courses SET $field = ? WHERE course_id = 'MA'")->execute([$value]);
        $this->assertSame('warning', $this->move($plan)['type']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
    }

    public static function psalsReviewFields(): array
    {
        // hub_include_sync defaults to 1 (#575), so excluding the course is the change.
        return [['platform', 'PSA Learning System'], ['item_code', 'ITEM-CHANGED'], ['elm_course_id', '12345'], ['hub_include_sync', '0']];
    }

    public function testChecklistCsvKeepsIdentifiersAndEscapesSpreadsheetFormulas(): void
    {
        $this->db->exec("UPDATE courses SET platform = 'PSA Learning System', course_name = '=1+1', item_code = 'ITEM-A', elm_course_id = '123' WHERE course_id = 'MA'");
        $checklist = partnerMigrationChecklist(previewPartnerMigration($this->db, [9001], 9003, []));
        $stream = fopen('php://memory', 'w+');
        writePartnerMigrationChecklistCsv($stream, $checklist);
        rewind($stream);
        $headers = fgetcsv($stream, 0, ',', '"', '');
        $row = array_combine($headers, fgetcsv($stream, 0, ',', '"', ''));
        fclose($stream);
        $this->assertSame("\t=1+1", $row['Course']);
        $this->assertSame('MA', $row['LSApp course ID']);
        $this->assertSame('ITEM-A', $row['ELM Item Code']);
        $this->assertSame('123', $row['ELM Course ID']);
        $this->assertStringEndsWith('LM_CI_ID=123', $row['ELM edit link']);
        $this->assertStringContainsString('type 1039', $row['Required action']);
    }

    public function testChecklistFailureRollsBackTheMigration(): void
    {
        $this->db->exec("CREATE TRIGGER fail_checklist BEFORE INSERT ON audit_log WHEN NEW.event_type = 'partners.courses_migrated'
            BEGIN SELECT RAISE(ABORT, 'checklist failure'); END");
        $this->assertSame('danger', $this->move()['type']);
        $this->assertSame(9001, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MA'")->fetchColumn());
        $this->assertSame('active', $this->db->query('SELECT status FROM partners WHERE id = 9001')->fetchColumn());
        $this->assertNull($this->db->query('SELECT retired_at FROM partner_contacts')->fetchColumn());
        $this->assertSame([], recentPartnerMigrationReports($this->db));
    }

    public function testConflictingAliasIsNotStolenFromAnotherPartner(): void
    {
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id) VALUES ('old a', 9004)");
        $this->expectException(\InvalidArgumentException::class);
        previewPartnerMigration($this->db, [9001], 9003, []);
    }

    public function testAdminEmailIsOffByDefaultEvenWhenContactsHaveEmail(): void
    {
        $this->db->exec("UPDATE people SET email = 'admin@example.test' WHERE id = 99001");
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002]);
        $this->assertFalse($plan['admin_notifications']['enabled']);
        $this->assertSame('success', $this->move($plan)['type']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
    }

    public function testAdminEmailsArePersonalizedAndGroupedByPersonAcrossRetiredMemberships(): void
    {
        $this->db->exec("UPDATE people SET email = 'admin@example.test', preferred_name = 'Alex', last_name = 'Smith' WHERE id = 99001;
            INSERT INTO people (id, idir, name, email) VALUES
                (99002, 'COMMITTEE', 'Committee Member', 'committee@example.test'),
                (99003, 'RETIRED', 'Already Retired', 'retired@example.test'),
                (99004, 'OTHER', 'Other Partner', 'other@example.test');
            INSERT INTO partner_contacts (partner_id, person_id, role, retired_at) VALUES
                (9002, 99001, 'Unknown', NULL),
                (9001, 99002, 'CLP Committee member', NULL),
                (9001, 99003, 'CLP Admin', '2026-01-01'),
                (9003, 99004, 'CLP Admin', NULL),
                (9004, 99004, 'CLP Admin', NULL)");
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002], true);
        $notifications = $plan['admin_notifications'];
        $this->assertSame(3, $plan['contact_count']);
        $this->assertCount(2, $notifications['recipients']);
        $this->assertSame([], $notifications['skipped']);
        $this->assertSame('Alex Smith', $notifications['recipients'][0]['name']);
        $this->assertSame(['Old A', 'Old B'], array_column($notifications['recipients'][0]['source_partners'], 'name'));
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());

        $result = $this->move($plan);
        $this->assertSame('success', $result['type']);
        $this->assertStringContainsString('2 admin emails queued.', $result['message']);
        $queued = $this->db->query('SELECT * FROM email_queue ORDER BY id')->fetchAll();
        $this->assertSame(['admin@example.test', 'committee@example.test'], array_column($queued, 'recipient_email'));
        $this->assertSame(['pending', 'pending'], array_column($queued, 'status'));
        $this->assertSame([0, 0], array_map('intval', array_column($queued, 'attempts')));
        $this->assertStringContainsString('Hello, Alex Smith,', $queued[0]['body_text']);
        $this->assertStringContainsString('Corporate Learning Partners Old A; Old B', $queued[0]['body_text']);
        $this->assertStringContainsString('have been merged with New Partner.', $queued[0]['body_text']);
        $this->assertStringContainsString('Your admin access has been turned off.', $queued[0]['body_text']);
        $this->assertStringContainsString('Thank you for your service.', $queued[0]['body_text']);
        $this->assertStringContainsString('Corporate Learning Partner Old A that you were associated with has been merged', $queued[1]['body_text']);
        $this->assertStringContainsString(absoluteUrl(LEARNINGHUB_BASE_PATH . '/partners/dashboard.php?partnerid=9003'), $queued[0]['body_text']);
        $context = json_decode($queued[0]['context_json'], true);
        $this->assertSame('partners.admin_retired', $context['event_trigger']);
        $this->assertSame([9001, 9002], $context['source_partner_ids']);
        $this->assertSame(9003, $context['target_partner_id']);
        $this->assertSame('MIGRATOR', $context['initiated_by']);
        $this->assertSame($notifications, partnerMigrationReport($this->db, $result['report_id'])['checklist']['admin_notifications']);
        $this->assertSame('warning', $this->move($plan)['type']);
        $this->assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
    }

    public function testMissingAndInvalidEmailsAreReportedAndAccessStillRetires(): void
    {
        $this->db->exec("INSERT INTO people (id, idir, name, email) VALUES (99002, 'INVALID', 'Invalid Address', 'not-an-address');
            INSERT INTO partner_contacts (partner_id, person_id) VALUES (9002, 99002)");
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002], true);
        $this->assertSame([], $plan['admin_notifications']['recipients']);
        $this->assertSame(['No email address recorded', 'Invalid email address'], array_column($plan['admin_notifications']['skipped'], 'reason'));
        $result = $this->move($plan);
        $this->assertSame('success', $result['type']);
        $this->assertStringContainsString('2 people could not be emailed', $result['message']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE retired_at IS NULL')->fetchColumn());
    }

    public function testChangingNotificationChoiceRequiresAnotherReview(): void
    {
        foreach ([false, true] as $reviewedChoice) {
            $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002], $reviewedChoice);
            $result = migratePartnerCourses($this->db, $this->actor, [9001, 9002], 9003, [9002], partnerMigrationReviewToken($plan, 'key'), 'key', !$reviewedChoice);
            $this->assertSame('warning', $result['type']);
        }
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notificationIdentityFields')]
    public function testRecipientChangesRequireAnotherReview(string $field): void
    {
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002], true);
        $this->db->prepare("UPDATE people SET $field = ? WHERE id = 99001")->execute(['changed@example.test']);
        $this->assertSame('warning', $this->move($plan)['type']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
    }

    public static function notificationIdentityFields(): array
    {
        return [['email'], ['name'], ['preferred_name'], ['last_name']];
    }

    public function testEmailQueueFailureRollsBackTheMigrationAndEarlierQueuedEmails(): void
    {
        $this->db->exec("UPDATE people SET email = 'admin@example.test' WHERE id = 99001;
            INSERT INTO people (id, idir, name, email) VALUES (99002, 'SECOND', 'Second Admin', 'fail@example.test');
            INSERT INTO partner_contacts (partner_id, person_id) VALUES (9002, 99002);
            CREATE TRIGGER fail_mail BEFORE INSERT ON email_queue WHEN NEW.recipient_email = 'fail@example.test'
            BEGIN SELECT RAISE(ABORT, 'test email queue failure'); END");
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002], true);
        $this->assertSame('danger', $this->move($plan)['type']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $this->assertSame(9001, (int)$this->db->query("SELECT learninghub_partner_id FROM courses WHERE course_id = 'MA'")->fetchColumn());
        $this->assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE retired_at IS NULL')->fetchColumn());
        $this->assertSame('active', $this->db->query('SELECT status FROM partners WHERE id = 9001')->fetchColumn());
        $this->assertSame([], recentPartnerMigrationReports($this->db));
    }

    public function testFailureAfterQueuingLeavesNoEmailsToDeliver(): void
    {
        $this->db->exec("UPDATE people SET email = 'admin@example.test' WHERE id = 99001;
            CREATE TRIGGER fail_receipt BEFORE INSERT ON audit_log WHEN NEW.event_type = 'partners.courses_migrated'
            BEGIN SELECT RAISE(ABORT, 'test receipt failure'); END");
        $plan = previewPartnerMigration($this->db, [9001, 9002], 9003, [9002], true);
        $this->assertSame('danger', $this->move($plan)['type']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM course_partner_history')->fetchColumn());
        $this->assertNull($this->db->query('SELECT retired_at FROM partner_contacts')->fetchColumn());
    }

    public function testEmailEscapesNamesInHtmlAndPreservesReadablePlainText(): void
    {
        $recipient = ['name' => 'Alex <Admin>', 'source_partners' => [['name' => 'Old & Co <script>alert(1)</script>']]];
        $message = partnerMigrationAdminEmail($recipient, 'New <Partner>', 'https://example.test/learninghub/partners/dashboard.php?partnerid=897');
        $this->assertStringContainsString('Hello, Alex <Admin>,', $message['body_text']);
        $this->assertStringContainsString('Hello, Alex &lt;Admin&gt;,', $message['body_html']);
        $this->assertStringContainsString('Old &amp; Co &lt;script&gt;', $message['body_html']);
        $this->assertStringContainsString('New &lt;Partner&gt;', $message['body_html']);
        $this->assertStringNotContainsString('<script>', $message['body_html']);
        $this->assertStringContainsString('href="https://example.test/learninghub/partners/dashboard.php?partnerid=897"', $message['body_html']);
    }
}
