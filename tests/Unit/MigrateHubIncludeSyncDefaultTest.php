<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../tools/migrate_hub_include_sync_default.php';

/**
 * tools/migrate_hub_include_sync_default.php (#575).
 *
 * Starts from tests/setup.sql with the courses column put back to its OLD
 * definition (`INTEGER DEFAULT 0`), then checks the migration:
 *   - sets every course to 1 except the kept exclusions, through audited UPDATEs;
 *   - rebuilds courses so the column is NOT NULL DEFAULT 1;
 *   - keeps rows, rowids, every index/trigger on courses (incl. the partner
 *     history trigger that lives outside the audit_* family) and the FTS index;
 *   - is a no-op on a second run, writes nothing on a dry run, and refuses to
 *     rebuild when the canonical column set doesn't match the live one.
 */
class MigrateHubIncludeSyncDefaultTest extends TestCase
{
    private const NEW_DEF = 'hub_include_sync INTEGER NOT NULL DEFAULT 1 CHECK(hub_include_sync IN (0, 1)),';
    private const OLD_DEF = 'hub_include_sync INTEGER DEFAULT 0 CHECK(hub_include_sync IN (0, 1)),';

    private string $canonical;

    protected function createTables(): void
    {
        $this->canonical = (string) file_get_contents(__DIR__ . '/../setup.sql');
        $old = str_replace(self::NEW_DEF, self::OLD_DEF, $this->canonical, $count);
        if ($count !== 1) {
            throw new \RuntimeException('tests/setup.sql must define courses.' . self::NEW_DEF . ' exactly once');
        }
        $this->db->exec($old);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO partners (id, name, status) VALUES (1, 'PSA', 'active'), (2, 'Other', 'active')");
        $this->db->exec("INSERT INTO courses (course_id, course_name, platform, hub_published, hub_include_sync, learninghub_partner_id) VALUES
            ('KEEP-A',  'Annual Review',            'PSA Learning System', 1, 0, 1),
            ('KEEP-B',  'Fierce Conversations',     'PSA Learning System', 1, 1, 1),
            ('SWEPT',   'Swept Course',             'PSA Learning System', 0, 0, 1),
            ('MANUAL',  'Accidentally Manual',      'PSA Learning System', 1, 0, 1),
            ('SYNCED',  'Already Synced',           'PSA Learning System', 1, 1, 1),
            ('MOODLE',  'Moodle Course Zebrafish',  'Moodle',              1, 0, 1)");
    }

    private function migrate(bool $apply = true, ?string $canonical = null): array
    {
        return runHubIncludeSyncDefaultMigration($this->db, $canonical ?? $this->canonical, ['KEEP-A', 'KEEP-B'], $apply);
    }

    /** @return array<string, int> */
    private function flags(): array
    {
        return array_map('intval', $this->db->query('SELECT course_id, hub_include_sync FROM courses ORDER BY course_id')->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** @return array{dflt: ?string, notnull: int} */
    private function columnInfo(): array
    {
        foreach ($this->db->query('PRAGMA table_info(courses)')->fetchAll(PDO::FETCH_ASSOC) as $col) {
            if ($col['name'] === 'hub_include_sync') {
                return ['dflt' => $col['dflt_value'], 'notnull' => (int) $col['notnull']];
            }
        }
        $this->fail('hub_include_sync column missing');
    }

    /** @return list<string> */
    private function coursesSchemaObjects(): array
    {
        return $this->db->query("SELECT type || ':' || name FROM sqlite_master
            WHERE tbl_name = 'courses' AND type IN ('index', 'trigger') ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testSetsEveryCourseToOneExceptTheKeptExclusions(): void
    {
        $this->migrate();

        $this->assertSame([
            'KEEP-A' => 0,
            'KEEP-B' => 0,
            'MANUAL' => 1,
            'MOODLE' => 1,
            'SWEPT'  => 1,
            'SYNCED' => 1,
        ], $this->flags());
    }

    public function testEveryFlipIsAuditedAndNothingElseIs(): void
    {
        $this->migrate();

        $rows = $this->db->query("SELECT entity_id, changes_json FROM audit_log
            WHERE entity_type = 'courses' AND action = 'update' ORDER BY entity_id")->fetchAll(PDO::FETCH_KEY_PAIR);

        $this->assertSame(['KEEP-B', 'MANUAL', 'MOODLE', 'SWEPT'], array_keys($rows), 'one audit row per changed course; unchanged courses untouched');
        $this->assertSame(['old' => 0, 'new' => 1], json_decode($rows['SWEPT'], true)['hub_include_sync']);
        $this->assertSame(['old' => 1, 'new' => 0], json_decode($rows['KEEP-B'], true)['hub_include_sync']);
        $this->assertArrayNotHasKey('modified_at', json_decode($rows['SWEPT'], true), 'a data fix, not an edit — modified_at is left alone');
    }

    public function testRebuildsTheColumnAsNotNullDefaultOne(): void
    {
        $this->assertSame(['dflt' => '0', 'notnull' => 0], $this->columnInfo(), 'fixture starts on the old definition');

        $this->migrate();

        $this->assertSame(['dflt' => '1', 'notnull' => 1], $this->columnInfo());
        $this->db->exec("INSERT INTO courses (course_id, course_name, platform) VALUES ('NEW', 'Created After', 'PSA Learning System')");
        $this->assertSame(1, (int) $this->db->query("SELECT hub_include_sync FROM courses WHERE course_id = 'NEW'")->fetchColumn());
    }

    public function testRebuildKeepsRowsRowidsIndexesTriggersAndSearch(): void
    {
        $rowidsBefore = $this->db->query('SELECT course_id, rowid FROM courses ORDER BY course_id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $objectsBefore = $this->coursesSchemaObjects();
        $this->assertContains('trigger:course_partner_assignment_history', $objectsBefore, 'fixture carries the non-audit trigger');

        $this->migrate();

        $this->assertSame($rowidsBefore, $this->db->query('SELECT course_id, rowid FROM courses ORDER BY course_id')->fetchAll(PDO::FETCH_KEY_PAIR));
        $this->assertSame($objectsBefore, $this->coursesSchemaObjects(), 'every index and trigger on courses survives');

        $hit = $this->db->query("SELECT course_id FROM courses_fts WHERE courses_fts MATCH 'Zebrafish'")->fetchColumn();
        $this->assertSame('MOODLE', $hit, 'external-content FTS index still lines up with the rebuilt table');

        // Triggers are live, not just present.
        $this->db->exec("UPDATE courses SET learninghub_partner_id = 2 WHERE course_id = 'SYNCED'");
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM course_partner_history WHERE course_id = 'SYNCED'")->fetchColumn());
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_log
            WHERE entity_id = 'SYNCED' AND json_extract(changes_json, '$.learninghub_partner_id') IS NOT NULL")->fetchColumn());
    }

    public function testSecondRunChangesNothing(): void
    {
        $this->migrate();
        $auditCount = (int) $this->db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
        $schema = $this->db->query("SELECT sql FROM sqlite_master WHERE name = 'courses'")->fetchColumn();

        $report = implode("\n", $this->migrate());

        $this->assertSame($auditCount, (int) $this->db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
        $this->assertSame($schema, $this->db->query("SELECT sql FROM sqlite_master WHERE name = 'courses'")->fetchColumn());
        $this->assertStringContainsString('no rebuild needed', $report);
    }

    public function testDryRunWritesNothing(): void
    {
        $flags = $this->flags();

        $report = implode("\n", $this->migrate(false));

        $this->assertSame($flags, $this->flags());
        $this->assertSame(['dflt' => '0', 'notnull' => 0], $this->columnInfo());
        $this->assertStringContainsString('would set hub_include_sync = 1 on 3 course(s)', $report);
        $this->assertStringContainsString('would set hub_include_sync = 0 on 1 course(s)', $report);
    }

    public function testRefusesToRebuildWhenColumnSetsDiffer(): void
    {
        // A column the live table has but the canonical definition lacks would be
        // silently dropped by the copy — that is a different migration's job.
        $this->db->exec('ALTER TABLE courses ADD COLUMN prod_only_column TEXT');
        $this->db->exec("UPDATE courses SET prod_only_column = 'keep me'");

        try {
            $this->migrate();
            $this->fail('expected the rebuild to refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('prod_only_column', $e->getMessage());
        }

        $this->assertSame(6, (int) $this->db->query("SELECT COUNT(*) FROM courses WHERE prod_only_column = 'keep me'")->fetchColumn(), 'courses untouched');
        $this->assertSame(['dflt' => '0', 'notnull' => 0], $this->columnInfo());
        $this->assertSame(0, $this->flags()['SWEPT'], 'the data flip is rolled back with the refusal');
    }

    public function testReportsAKeptCourseThatDoesNotExist(): void
    {
        $report = implode("\n", runHubIncludeSyncDefaultMigration($this->db, $this->canonical, ['KEEP-A', 'NOPE'], true));

        $this->assertStringContainsString('NOPE', $report);
        $this->assertSame(0, $this->flags()['KEEP-A']);
    }
}
