<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

/**
 * Integration tests for sync/includes/course_sync_service.php::runCourseSync()
 * against a real SQLite DB + audit/FTS triggers (seeded from tests/setup.sql).
 *
 * These pin the high-risk Stage-2 behaviours of the item_code re-key:
 *   - item_code primary match updates in place (no duplicate insert) and
 *     backfills a blank elm_course_id from the feed;
 *   - elm_course_id fallback match backfills a blank item_code from the feed;
 *   - conflict policy: feed wins for elm_course_id, DB wins for item_code;
 *   - true no-match INSERTs with BOTH identity columns populated (the core fix —
 *     the current sync omits item_code entirely);
 *   - the name-collision guard skips the insert instead of duplicating;
 *   - the removal sweep is keyed by course_id (blank item_codes never collide).
 */
class ElmCourseSyncServiceTest extends TestCase
{
    private string $syncId;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../sync/includes/course_sync_service.php';

        // Sync logging tables (sync_runs, course_changes) live in sync/schema.sql.
        $this->db->exec((string) file_get_contents(__DIR__ . '/../../sync/schema.sql'));

        resetPartnerResolverCache();
        syncWarningsReset();

        // A partner so partner resolution + FK are exercised realistically.
        $this->db->exec("INSERT INTO partners (id, name, status) VALUES (1, 'PSA', 'active')");

        $this->db->exec("INSERT INTO sync_runs (started_at, status) VALUES (datetime('now'), 'running')");
        $this->syncId = (string) $this->db->lastInsertId();
    }

    /** @param array<string, mixed> $overrides */
    private function seedCourse(array $overrides): void
    {
        $row = array_merge([
            'course_id'      => 'C-' . bin2hex(random_bytes(4)),
            'status'         => 'Active',
            'course_name'    => 'Seeded Course',
            'item_code'      => '',
            'elm_course_id'  => '',
            'platform'       => 'PSA Learning System',
            'hub_published'  => 1,
            'hub_include_sync' => 1,
            'hub_persistent' => 0,
        ], $overrides);

        $cols = implode(', ', array_keys($row));
        $placeholders = implode(', ', array_map(static fn ($k) => ':' . $k, array_keys($row)));
        $stmt = $this->db->prepare("INSERT INTO courses ($cols) VALUES ($placeholders)");
        $stmt->execute($row);
    }

    /** @param array<string, string> $overrides */
    private function feedRow(array $overrides): array
    {
        return array_merge([
            'Course Code'        => '',
            'Course Name'        => 'Feed Course',
            'Course Description' => 'A description',
            'Delivery Method'    => 'Webinar',
            'Course ID'          => '',
            'Keywords'           => '',
            'Audience'           => '',
            'Topic'              => '',
            'Course Owner Org'   => '',
            'Link to ELM Search' => '',
        ], $overrides);
    }

    /** @param list<array<string, string>> $rows */
    private function runSync(array $rows): array
    {
        return runCourseSync($this->db, $rows, [
            'sync_id' => $this->syncId,
            'actor'   => 'test',
            'now'     => '2026-06-20 12:00:00',
        ]);
    }

    private function fetchCourse(string $courseId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM courses WHERE course_id = ?");
        $stmt->execute([$courseId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function countPsals(): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM courses WHERE platform = 'PSA Learning System'")->fetchColumn();
    }

    // ── matching + backfill ──────────────────────────────────────────────────

    public function testItemCodeMatchUpdatesInPlaceAndBackfillsElm(): void
    {
        $this->seedCourse(['course_id' => 'C1', 'item_code' => 'ITEM-A', 'elm_course_id' => '', 'course_name' => 'Old Name']);

        $result = $this->runSync([
            $this->feedRow(['Course Code' => 'ITEM-A', 'Course ID' => '555', 'Course Name' => 'New Name']),
        ]);

        $this->assertSame(1, $this->countPsals(), 'must update in place, not insert a duplicate');
        $c1 = $this->fetchCourse('C1');
        $this->assertSame('555', $c1['elm_course_id'], 'blank elm_course_id backfilled from feed');
        $this->assertSame('New Name', $c1['course_name']);
        $this->assertSame('Active', $c1['status']);
        $this->assertSame(0, $result['stats']['new']);
    }

    public function testElmFallbackMatchBackfillsItemCode(): void
    {
        $this->seedCourse(['course_id' => 'C1', 'item_code' => '', 'elm_course_id' => '555']);

        $this->runSync([
            $this->feedRow(['Course Code' => 'ITEM-A', 'Course ID' => '555']),
        ]);

        $this->assertSame(1, $this->countPsals());
        $this->assertSame('ITEM-A', $this->fetchCourse('C1')['item_code'], 'blank item_code backfilled from feed');
    }

    public function testItemCodeMatchIsCaseInsensitive(): void
    {
        $this->seedCourse(['course_id' => 'C1', 'item_code' => 'ITEM-A', 'elm_course_id' => '']);

        $this->runSync([$this->feedRow(['Course Code' => 'item-a', 'Course ID' => '555'])]);

        $this->assertSame(1, $this->countPsals(), 'case-insensitive item_code match — no duplicate');
        $this->assertSame('555', $this->fetchCourse('C1')['elm_course_id']);
    }

    // ── conflict policy ──────────────────────────────────────────────────────

    public function testItemCodeConflictKeepsDbValueAndIsReported(): void
    {
        $this->seedCourse(['course_id' => 'C1', 'item_code' => 'ITEM-OLD', 'elm_course_id' => '555']);

        $result = $this->runSync([
            $this->feedRow(['Course Code' => 'ITEM-NEW', 'Course ID' => '555']),
        ]);

        $this->assertSame('ITEM-OLD', $this->fetchCourse('C1')['item_code'], 'admin item_code is authoritative — kept');
        $this->assertNotEmpty($result['conflicts'], 'the disagreement is reported');
        $this->assertSame('item_code', $result['conflicts'][0]['field']);
    }

    public function testElmConflictPrefersFeedAndOverwrites(): void
    {
        $this->seedCourse(['course_id' => 'C1', 'item_code' => 'ITEM-A', 'elm_course_id' => '111']);

        $result = $this->runSync([
            $this->feedRow(['Course Code' => 'ITEM-A', 'Course ID' => '222']),
        ]);

        $this->assertSame('222', $this->fetchCourse('C1')['elm_course_id'], 'feed is authoritative for elm_course_id');
        $this->assertNotEmpty($result['conflicts']);
    }

    // ── insert (the core bug fix) ────────────────────────────────────────────

    public function testNoMatchInsertsNewCourseWithBothIdentityColumns(): void
    {
        $result = $this->runSync([
            $this->feedRow(['Course Code' => 'ITEM-X', 'Course ID' => '999', 'Course Name' => 'Brand New Course']),
        ]);

        $this->assertSame(1, $result['stats']['new']);
        $this->assertSame(1, $this->countPsals());
        $row = $this->db->query("SELECT * FROM courses WHERE item_code = 'ITEM-X'")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'item_code must be written on insert (current sync omits it)');
        $this->assertSame('999', $row['elm_course_id']);
        $this->assertSame('Active', $row['status']);
        $this->assertSame('PSA Learning System', $row['platform']);
    }

    // ── name-collision guard ─────────────────────────────────────────────────

    public function testNameCollisionSkipsInsert(): void
    {
        $this->seedCourse(['course_id' => 'C1', 'item_code' => 'ITEM-A', 'elm_course_id' => '111', 'course_name' => 'Workplace Safety 101']);

        $result = $this->runSync([
            $this->feedRow(['Course Code' => 'ITEM-Z', 'Course ID' => '888', 'Course Name' => 'workplace  safety 101']),
        ]);

        $this->assertSame(0, $result['stats']['new'], 'name match → no insert');
        $this->assertSame(1, $this->countPsals());
        $this->assertNotEmpty($result['collisions']);
        $this->assertSame('C1', $result['collisions'][0]['lsapp_course_id']);
    }

    // ── no-op writes (#397 audit-noise fix) ──────────────────────────────────

    public function testFullyInSyncCourseIsNotRewritten(): void
    {
        // Seed a course that matches the feed row on every synced field, so the
        // run must classify it unchanged AND leave the row untouched — the old
        // behaviour ran the UPDATE unconditionally, bumping modified_at and
        // flooding the audit log with modified_at-only entries every run.
        $this->seedCourse([
            'course_id'          => 'C1',
            'item_code'          => 'ITEM-A',
            'elm_course_id'      => '555',
            'course_name'        => 'Feed Course',
            'course_description' => 'A description',
            'course_name_slug'   => 'feed-course',
            'delivery_method_id' => 5,
            'keywords'           => '',
            'modified_at'        => '2026-01-01 00:00:00',
        ]);
        $auditBefore = $this->countCourseAuditRows('C1');

        $result = $this->runSync([
            $this->feedRow(['Course Code' => 'ITEM-A', 'Course ID' => '555']),
        ]);

        $this->assertSame(1, $result['stats']['unchanged']);
        $this->assertSame(0, $result['stats']['updated']);
        $c1 = $this->fetchCourse('C1');
        $this->assertSame('2026-01-01 00:00:00', $c1['modified_at'], 'no-op sync must not bump modified_at');
        $this->assertSame($auditBefore, $this->countCourseAuditRows('C1'), 'no-op sync must not write audit rows');
    }

    public function testDriftedSlugIsRepairedEvenWhenFieldsMatch(): void
    {
        // Slug drift alone must still write (data repair) even though every
        // logged field matches — but it stays out of the sync history stats.
        $this->seedCourse([
            'course_id'          => 'C1',
            'item_code'          => 'ITEM-A',
            'elm_course_id'      => '555',
            'course_name'        => 'Feed Course',
            'course_description' => 'A description',
            'course_name_slug'   => 'stale-slug',
            'delivery_method_id' => 5,
            'keywords'           => '',
            'modified_at'        => '2026-01-01 00:00:00',
        ]);

        $result = $this->runSync([
            $this->feedRow(['Course Code' => 'ITEM-A', 'Course ID' => '555']),
        ]);

        $this->assertSame(1, $result['stats']['unchanged']);
        $this->assertSame('feed-course', $this->fetchCourse('C1')['course_name_slug']);
    }

    private function countCourseAuditRows(string $courseId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM audit_log WHERE entity_type = 'courses' AND entity_id = ?");
        $stmt->execute([$courseId]);
        return (int) $stmt->fetchColumn();
    }

    // ── removal sweep keyed by course_id ─────────────────────────────────────

    public function testSweepStripsUnmatchedActiveCourseButNotMatched(): void
    {
        $this->seedCourse(['course_id' => 'C1', 'item_code' => 'ITEM-A', 'elm_course_id' => '111', 'hub_published' => 1, 'hub_include_sync' => 1]);
        $this->seedCourse(['course_id' => 'C2', 'item_code' => 'ITEM-B', 'elm_course_id' => '222', 'hub_published' => 1, 'hub_include_sync' => 1]);

        // Feed contains only C1.
        $this->runSync([$this->feedRow(['Course Code' => 'ITEM-A', 'Course ID' => '111'])]);

        $this->assertSame(1, (int) $this->fetchCourse('C1')['hub_published'], 'matched course stays published');
        $this->assertSame(0, (int) $this->fetchCourse('C2')['hub_published'], 'unmatched course stripped from hub');
        $this->assertSame(1, (int) $this->fetchCourse('C2')['hub_include_sync'], 'the sweep never writes hub_include_sync (#575)');
    }

    public function testSweepOfUnpublishedSyncManagedCourseWritesNothing(): void
    {
        // Already off the hub and still sync-managed: nothing to remove, and the
        // sweep must not "record" the absence by zeroing the flag (#575).
        $this->seedCourse(['course_id' => 'C-OFF', 'item_code' => 'ITEM-OFF', 'elm_course_id' => '444', 'hub_published' => 0, 'hub_include_sync' => 1]);
        $auditBefore = $this->courseUpdateAuditCount('C-OFF');

        $result = $this->runSync([$this->feedRow(['Course Code' => 'ITEM-OTHER', 'Course ID' => '999', 'Course Name' => 'Unrelated'])]);

        $c = $this->fetchCourse('C-OFF');
        $this->assertSame(0, (int) $c['hub_published']);
        $this->assertSame(1, (int) $c['hub_include_sync'], 'still sync-managed');
        $this->assertSame($auditBefore, $this->courseUpdateAuditCount('C-OFF'), 'no write at all');
        $this->assertSame(0, $result['stats']['removed_from_hub']);
    }

    public function testSweepKeyedByCourseIdSoBlankItemCodesDoNotCollide(): void
    {
        // Two active courses, both with blank item_code (the Sept-17-2025 class).
        $this->seedCourse(['course_id' => 'C2', 'item_code' => '', 'elm_course_id' => '222', 'hub_published' => 1, 'hub_include_sync' => 1]);
        $this->seedCourse(['course_id' => 'C3', 'item_code' => '', 'elm_course_id' => '333', 'hub_published' => 1, 'hub_include_sync' => 1]);

        // Neither is in the feed.
        $this->runSync([$this->feedRow(['Course Code' => 'ITEM-NEW', 'Course ID' => '999', 'Course Name' => 'Unrelated'])]);

        $this->assertSame(0, (int) $this->fetchCourse('C2')['hub_published'], 'C2 swept independently');
        $this->assertSame(0, (int) $this->fetchCourse('C3')['hub_published'], 'C3 swept independently — not collapsed with C2');
    }

    public function testKeylessFeedRowIsIgnored(): void
    {
        $before = $this->countPsals();

        $result = $this->runSync([
            $this->feedRow(['Course Code' => '', 'Course ID' => '', 'Course Name' => 'No Keys Here']),
        ]);

        $this->assertSame($before, $this->countPsals(), 'a row with no item_code and no elm id cannot create a blank-keyed course');
        $this->assertSame(0, $result['stats']['new']);
    }

    // ── courses excluded from the sync (hub_include_sync = 0) ────────────────
    // hub_include_sync = 0 means exactly one thing: a person excluded this
    // course from the sync (#575). The sync reads the flag and never writes it.
    // An excluded course is skipped entirely — by the sweep (legacy parity:
    // the old sync skipped HubIncludeSync='no' courses, so admins could keep a
    // PSALS course on the HUB that the processed feed never contains, e.g.
    // Annual Review) and by a feed match — whether or not it is published.

    public function testSweepSkipsManuallyManagedCourse(): void
    {
        $this->seedCourse([
            'course_id' => 'C-MANUAL', 'item_code' => 'ITEM-956', 'elm_course_id' => '18239',
            'hub_published' => 1, 'hub_include_sync' => 0,
        ]);

        // Feed does not contain the course.
        $result = $this->runSync([$this->feedRow(['Course Code' => 'ITEM-OTHER', 'Course ID' => '999', 'Course Name' => 'Unrelated'])]);

        $c = $this->fetchCourse('C-MANUAL');
        $this->assertSame(1, (int) $c['hub_published'], 'manually managed course must stay on the hub');
        $this->assertSame(0, (int) $c['hub_include_sync'], 'manual flag preserved');
        $this->assertSame(0, $result['stats']['removed_from_hub']);
        $this->assertSame(1, $result['stats']['skipped_manual']);
        $types = array_column($result['events'], 'type');
        $this->assertContains('skipped_manual', $types, 'the skip is surfaced in the run log');
    }

    public function testManualSkipTakesPrecedenceOverPersistence(): void
    {
        // Legacy checked HubIncludeSync='no' before HubIncludePersist: a manual
        // course is skipped outright, its persist state untouched.
        $this->seedCourse([
            'course_id' => 'C-MANPERSIST', 'item_code' => 'ITEM-605', 'elm_course_id' => '17893',
            'hub_published' => 1, 'hub_include_sync' => 0,
            'hub_persistent' => 1, 'hub_persist_state' => 'active',
        ]);

        $result = $this->runSync([$this->feedRow(['Course Code' => 'ITEM-OTHER', 'Course ID' => '999', 'Course Name' => 'Unrelated'])]);

        $c = $this->fetchCourse('C-MANPERSIST');
        $this->assertSame(1, (int) $c['hub_published']);
        $this->assertSame('active', $c['hub_persist_state'], 'persist state untouched — manual skip wins');
        $this->assertSame(0, $result['stats']['persisted_inactive']);
        $this->assertSame(1, $result['stats']['skipped_manual']);
    }

    public function testSweepSkipsExcludedCourseEvenWhenUnpublished(): void
    {
        // Excluded AND off the hub: still the admin's call, so the sweep skips
        // it outright — no write, logged like any other excluded course.
        $this->seedCourse([
            'course_id' => 'C-OUT', 'item_code' => 'ITEM-OUT', 'elm_course_id' => '555',
            'hub_published' => 0, 'hub_include_sync' => 0,
        ]);
        $auditBefore = $this->courseUpdateAuditCount('C-OUT');

        $result = $this->runSync([$this->feedRow(['Course Code' => 'ITEM-OTHER', 'Course ID' => '999', 'Course Name' => 'Unrelated'])]);

        $this->assertSame($auditBefore, $this->courseUpdateAuditCount('C-OUT'), 'no write at all');
        $this->assertSame(1, $result['stats']['skipped_manual']);
        $this->assertSame(0, $result['stats']['removed_from_hub']);
    }

    public function testMatchedExcludedCourseIsLeftEntirelyUntouched(): void
    {
        // An excluded course that IS in the processed feed: matched (so it is
        // never inserted again as a duplicate) but not updated in any way —
        // not its fields, not its hub presence, not the flag. Covers both a
        // published excluded course and an unpublished one, which the old
        // inference (#303) would have republished and pulled back under sync.
        $this->seedCourse([
            'course_id' => 'C-OUT-PUB', 'item_code' => 'ITEM-956', 'elm_course_id' => '18239',
            'course_name' => 'Hand-kept name', 'hub_published' => 1, 'hub_include_sync' => 0,
        ]);
        $this->seedCourse([
            'course_id' => 'C-OUT-OFF', 'item_code' => 'ITEM-957', 'elm_course_id' => '18240',
            'course_name' => 'Deliberately off the hub', 'hub_published' => 0, 'hub_include_sync' => 0,
        ]);
        $psalsBefore = $this->countPsals();
        $auditBefore = [
            'C-OUT-PUB' => $this->courseUpdateAuditCount('C-OUT-PUB'),
            'C-OUT-OFF' => $this->courseUpdateAuditCount('C-OUT-OFF'),
        ];

        $result = $this->runSync([
            $this->feedRow(['Course Code' => 'ITEM-956', 'Course ID' => '18239', 'Course Name' => 'Name From ELM']),
            $this->feedRow(['Course Code' => 'ITEM-957', 'Course ID' => '18240', 'Course Name' => 'Another ELM Name']),
        ]);

        $pub = $this->fetchCourse('C-OUT-PUB');
        $this->assertSame('Hand-kept name', $pub['course_name'], 'fields are not refreshed from ELM');
        $this->assertSame(1, (int) $pub['hub_published']);
        $this->assertSame(0, (int) $pub['hub_include_sync']);

        $off = $this->fetchCourse('C-OUT-OFF');
        $this->assertSame('Deliberately off the hub', $off['course_name']);
        $this->assertSame(0, (int) $off['hub_published'], 'an excluded course is never republished by a match');
        $this->assertSame(0, (int) $off['hub_include_sync'], 'and never pulled back under sync');

        foreach ($auditBefore as $courseId => $count) {
            $this->assertSame($count, $this->courseUpdateAuditCount($courseId), "{$courseId}: no write at all");
        }
        $this->assertSame($psalsBefore, $this->countPsals(), 'matched, so no duplicate insert');
        $this->assertSame(0, $result['stats']['updated']);
        $this->assertSame(0, $result['stats']['unchanged']);
        $this->assertSame(0, $result['stats']['new']);
        $this->assertSame(2, $result['stats']['skipped_manual']);

        $logged = $this->db->prepare("SELECT COUNT(*) FROM course_changes WHERE sync_id = ? AND change_type = 'skipped_manual'");
        $logged->execute([$this->syncId]);
        $this->assertSame(2, (int) $logged->fetchColumn(), 'each skip is in the run log');
    }

    public function testSweptCourseReturningToFeedIsRepublished(): void
    {
        // A swept course is off the hub but still sync-managed (the sweep only
        // clears hub_published). When it returns to the feed it is republished.
        $this->seedCourse([
            'course_id' => 'C-SWEPT', 'item_code' => 'ITEM-A', 'elm_course_id' => '111',
            'hub_published' => 0, 'hub_include_sync' => 1,
        ]);

        $this->runSync([$this->feedRow(['Course Code' => 'ITEM-A', 'Course ID' => '111', 'Course Name' => 'Back Again'])]);

        $c = $this->fetchCourse('C-SWEPT');
        $this->assertSame(1, (int) $c['hub_published'], 'republished');
        $this->assertSame(1, (int) $c['hub_include_sync'], 'still sync-managed');
    }

    public function testSyncNeverLogsOrWritesIncludeSync(): void
    {
        // Run every path that used to touch the flag — insert, match, sweep —
        // and confirm none of them wrote it or logged a change to it.
        $this->seedCourse(['course_id' => 'C-MATCH', 'item_code' => 'ITEM-M', 'elm_course_id' => '701', 'hub_published' => 0, 'hub_include_sync' => 1, 'course_name' => 'Old']);
        $this->seedCourse(['course_id' => 'C-GONE', 'item_code' => 'ITEM-G', 'elm_course_id' => '702', 'hub_published' => 1, 'hub_include_sync' => 1]);

        $this->runSync([
            $this->feedRow(['Course Code' => 'ITEM-M', 'Course ID' => '701', 'Course Name' => 'New']),
            $this->feedRow(['Course Code' => 'ITEM-NEW', 'Course ID' => '703', 'Course Name' => 'Brand New']),
        ]);

        $logged = $this->db->prepare("SELECT COUNT(*) FROM course_changes WHERE sync_id = ? AND field_name = 'hub_include_sync'");
        $logged->execute([$this->syncId]);
        $this->assertSame(0, (int) $logged->fetchColumn(), 'no course_changes row for hub_include_sync');

        $audited = (int) $this->db->query("SELECT COUNT(*) FROM audit_log
            WHERE entity_type = 'courses' AND action = 'update'
              AND json_extract(changes_json, '$.hub_include_sync') IS NOT NULL")->fetchColumn();
        $this->assertSame(0, $audited, 'no update anywhere changed hub_include_sync');

        $new = $this->db->query("SELECT hub_include_sync FROM courses WHERE item_code = 'ITEM-NEW'")->fetchColumn();
        $this->assertSame(1, (int) $new, 'a course the sync creates starts sync-managed');
    }

    private function courseUpdateAuditCount(string $courseId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM audit_log WHERE entity_type = 'courses' AND entity_id = ? AND action = 'update'");
        $stmt->execute([$courseId]);
        return (int) $stmt->fetchColumn();
    }

    // ── Provenance + notifications (#317) ─────────────────────────────

    public function testNewCourseCarriesRequestProvenanceFromSyncBot(): void
    {
        $this->assertFalse(
            (bool) $this->db->query("SELECT id FROM people WHERE idir = 'syncbot'")->fetchColumn(),
            'precondition: no syncbot in the test DB'
        );

        $result = $this->runSync([$this->feedRow(['Course Code' => 'ITEM-NEW', 'Course ID' => '901', 'Course Name' => 'Brand New Course'])]);
        $this->assertSame(1, $result['stats']['new']);

        $bot = $this->db->query("SELECT id, first_name, last_name FROM people WHERE idir = 'syncbot'")->fetch();
        $this->assertNotFalse($bot, 'syncbot person is self-created');
        $this->assertSame('Sync', $bot['first_name']);
        $this->assertSame('Bot', $bot['last_name']);

        $course = $this->db->query("SELECT requested, requested_by_person_id FROM courses WHERE item_code = 'ITEM-NEW'")->fetch();
        $this->assertNotEmpty($course['requested'], 'requested timestamp is set');
        $this->assertSame((int) $bot['id'], (int) $course['requested_by_person_id'], 'requested_by is the sync bot');
    }

    public function testSyncBotBlankNamesAreBackfilled(): void
    {
        $this->db->exec("INSERT INTO people (idir, first_name, last_name, role_level) VALUES ('syncbot', '', '', 0)");
        $existingId = (int) $this->db->lastInsertId();

        $this->assertSame($existingId, resolveSyncBotPersonId($this->db), 'existing row is reused, never duplicated');
        $bot = $this->db->query("SELECT first_name, last_name FROM people WHERE id = $existingId")->fetch();
        $this->assertSame('Sync', $bot['first_name']);
        $this->assertSame('Bot', $bot['last_name']);
    }

    public function testRunQueuesNewCourseEmailAndHeartbeat(): void
    {
        // Wire both dormant templates to a function group with one member.
        $this->db->exec("INSERT INTO people (idir, first_name, last_name, email, role_level) VALUES ('monitor1', 'Mon', 'Itor', 'monitor@gov.bc.ca', 0)");
        $personId = (int) $this->db->lastInsertId();
        $this->db->exec("INSERT INTO functions (category, name, description) VALUES ('Technology Support', 'Test Monitors', '')");
        $functionId = (int) $this->db->lastInsertId();
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES ($functionId, $personId)");
        $this->db->exec("UPDATE email_templates SET recipient_function_id = $functionId, is_active = 1
                         WHERE slug IN ('elm-sync-new-course', 'elm-sync-run-summary')");

        $result = $this->runSync([$this->feedRow(['Course Code' => 'ITEM-N1', 'Course ID' => '902', 'Course Name' => 'Notify Me'])]);

        $this->assertSame(1, $result['notifications']['new_course'], 'one new-course email queued');
        $this->assertSame(1, $result['notifications']['heartbeat'], 'heartbeat queued');

        $subjects = $this->db->query("SELECT subject FROM email_queue ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(2, $subjects);
        $this->assertStringContainsString('Notify Me', implode(' | ', $subjects));
        $this->assertStringContainsString('ELM course sync ran', implode(' | ', $subjects));
    }

    public function testHeartbeatQueuesEvenWhenNothingChanged(): void
    {
        $this->db->exec("INSERT INTO people (idir, first_name, last_name, email, role_level) VALUES ('tele1', 'Tele', 'Metry', 'tele@gov.bc.ca', 0)");
        $personId = (int) $this->db->lastInsertId();
        $this->db->exec("INSERT INTO functions (category, name, description) VALUES ('Technology Support', 'Telemetry Test', '')");
        $functionId = (int) $this->db->lastInsertId();
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES ($functionId, $personId)");
        $this->db->exec("UPDATE email_templates SET recipient_function_id = $functionId, is_active = 1 WHERE slug = 'elm-sync-run-summary'");

        // An empty feed run: no changes, but the heartbeat must still fire —
        // its absence is the whole signal.
        $result = $this->runSync([]);
        $this->assertSame(1, $result['notifications']['heartbeat']);
        $this->assertSame(0, $result['notifications']['new_course']);
    }

    public function testNotificationsAreSilentWhileTemplatesAreDormant(): void
    {
        // Fresh DB: templates seeded inactive/unwired — a run queues nothing
        // and, critically, does not fail.
        $result = $this->runSync([$this->feedRow(['Course Code' => 'ITEM-N2', 'Course ID' => '903', 'Course Name' => 'Quiet One'])]);
        $this->assertSame(1, $result['stats']['new']);
        $this->assertSame(0, $result['notifications']['new_course']);
        $this->assertSame(0, $result['notifications']['heartbeat']);
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
    }
}
