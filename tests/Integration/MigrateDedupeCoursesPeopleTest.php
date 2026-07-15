<?php

namespace App\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * tools/migrate_dedupe_courses_people.php
 *
 * Runs the real script against a throwaway database via the --db override.
 *
 * The rules that matter, and the ones a careless dedup would break:
 *   - one person can hold SEVERAL roles on a course (318 such people on prod)
 *   - several people can share ONE role on a course (80 such courses on prod)
 *   - retire -> return keeps every stint
 * Only concurrent duplicates go, and the LATEST date is the survivor.
 */
class MigrateDedupeCoursesPeopleTest extends TestCase
{
    private string $dbPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = sys_get_temp_dir() . '/lsapp-dedupe-' . bin2hex(random_bytes(6)) . '.db';
    }

    protected function tearDown(): void
    {
        foreach ([$this->dbPath, $this->dbPath . '-wal', $this->dbPath . '-shm'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        parent::tearDown();
    }

    private function seed(): PDO
    {
        $db = new PDO('sqlite:' . $this->dbPath);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $db->exec("CREATE TABLE courses_people (
            course_id TEXT, role TEXT, person_id INTEGER, date TEXT, ended_at TEXT,
            PRIMARY KEY (course_id, person_id, role, date))");
        $db->exec("CREATE TABLE classes_people (
            class_id TEXT, role TEXT, person_id INTEGER, date TEXT, ended_at TEXT,
            PRIMARY KEY (class_id, person_id, role, date))");
        $db->exec("CREATE TABLE audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT, event_type TEXT, entity_type TEXT,
            entity_id TEXT, action TEXT, actor TEXT, ip_address TEXT,
            context_json TEXT, changes_json TEXT)");
        // The real table carries this; the migration must register the UDFs or
        // its own DELETEs throw.
        $db->exec("CREATE TRIGGER audit_courses_people_del AFTER DELETE ON courses_people BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('courses_people.deleted', 'courses_people', OLD.course_id, 'delete', audit_actor(), audit_ip(),
                json_object('course_id', OLD.course_id, 'person_id', OLD.person_id, 'role', OLD.role, 'date', OLD.date));
        END");

        $rows = [
            // The duplicate: same person, same role, twice active. Latest wins.
            ['C1', 'Course Steward', 1, '2024-04-09', null],
            ['C1', 'Course Steward', 1, '2025-09-03', null],
            // Same person, DIFFERENT role — must survive untouched.
            ['C1', 'Developer', 1, '2024-04-09', null],
            // Different person, SAME role — must survive untouched.
            ['C1', 'Course Steward', 2, '2024-04-09', null],
            // Retired then returned — two rows, one active. Not a duplicate.
            ['C2', 'Course Steward', 3, '2024-01-01', '2025-06-01'],
            ['C2', 'Course Steward', 3, '2026-01-01', null],
            // A duplicate whose dates tie — resolution must still be deterministic.
            ['C3', 'Developer', 4, '2024-04-09', null],
            ['C3', 'Developer', 4, '2024-04-09 00:00:01', null],
        ];
        $ins = $db->prepare("INSERT INTO courses_people (course_id, role, person_id, date, ended_at) VALUES (?, ?, ?, ?, ?)");
        foreach ($rows as $r) {
            $ins->execute($r);
        }

        return $db;
    }

    private function runMigration(array $args = []): array
    {
        $cmd = escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/migrate_dedupe_courses_people.php')
            . ' --db=' . escapeshellarg($this->dbPath)
            . ' ' . implode(' ', $args) . ' 2>&1';

        return ['output' => (string)shell_exec($cmd), 'db' => new PDO('sqlite:' . $this->dbPath)];
    }

    private function activeRoles(PDO $db, string $course, int $person): array
    {
        $s = $db->prepare("SELECT role FROM courses_people WHERE course_id = ? AND person_id = ? AND ended_at IS NULL ORDER BY role");
        $s->execute([$course, $person]);
        return $s->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testKeepsTheLatestDateAndDropsTheEarlier(): void
    {
        $this->seed();
        ['db' => $db] = $this->runMigration();

        $s = $db->prepare("SELECT date FROM courses_people WHERE course_id='C1' AND person_id=1 AND role='Course Steward'");
        $s->execute();
        $dates = $s->fetchAll(PDO::FETCH_COLUMN);

        $this->assertSame(['2025-09-03'], $dates, 'the later re-add survives; the import row goes');
    }

    public function testKeepsAPersonsOtherRolesOnTheSameCourse(): void
    {
        // One person can hold several roles on a course — 318 do on prod.
        $this->seed();
        ['db' => $db] = $this->runMigration();

        $this->assertSame(['Course Steward', 'Developer'], $this->activeRoles($db, 'C1', 1));
    }

    public function testKeepsOtherPeopleSharingTheRole(): void
    {
        // Several people can share one role — 80 courses do on prod. A unique
        // index on the existing (course_id, role) index would have killed these.
        $this->seed();
        ['db' => $db] = $this->runMigration();

        $s = $db->prepare("SELECT COUNT(*) FROM courses_people WHERE course_id='C1' AND role='Course Steward' AND ended_at IS NULL");
        $s->execute();
        $this->assertSame(2, (int)$s->fetchColumn(), 'person 1 and person 2 both keep the role');
    }

    public function testLeavesRetireReturnHistoryAlone(): void
    {
        $this->seed();
        ['db' => $db] = $this->runMigration();

        $s = $db->prepare("SELECT COUNT(*) FROM courses_people WHERE course_id='C2' AND person_id=3");
        $s->execute();
        $this->assertSame(2, (int)$s->fetchColumn(), 'both stints kept');

        $this->assertSame(['Course Steward'], $this->activeRoles($db, 'C2', 3), 'only the current stint is active');
    }

    public function testResolvesTiedDatesDeterministically(): void
    {
        $this->seed();
        ['db' => $db] = $this->runMigration();

        $s = $db->prepare("SELECT COUNT(*) FROM courses_people WHERE course_id='C3' AND person_id=4 AND ended_at IS NULL");
        $s->execute();
        $this->assertSame(1, (int)$s->fetchColumn());
    }

    public function testCreatesBothUniqueIndexes(): void
    {
        $this->seed();
        ['db' => $db] = $this->runMigration();

        foreach (['idx_courses_people_one_active', 'idx_classes_people_one_active'] as $idx) {
            $sql = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='index' AND name='$idx'")->fetchColumn();
            $this->assertStringContainsStringIgnoringCase('UNIQUE', $sql, "$idx");
            $this->assertStringContainsStringIgnoringCase('person_id', $sql, "$idx must key on person_id");
            $this->assertStringContainsStringIgnoringCase('ended_at IS NULL', $sql, "$idx must be partial");
        }
    }

    public function testTheConstraintHoldsAfterwards(): void
    {
        $this->seed();
        ['db' => $db] = $this->runMigration();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->expectException(\PDOException::class);
        $db->exec("INSERT INTO courses_people (course_id, role, person_id, date) VALUES ('C1', 'Course Steward', 1, '2026-12-12')");
    }

    public function testRecordsDeletionsInTheAuditLog(): void
    {
        // The rows are discarded, not lost — the trail is the recovery path.
        $this->seed();
        ['db' => $db] = $this->runMigration();

        $n = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE entity_type='courses_people' AND action='delete'")->fetchColumn();
        $this->assertSame(2, $n, 'both superseded rows are audited');

        $actor = (string)$db->query("SELECT actor FROM audit_log WHERE action='delete' LIMIT 1")->fetchColumn();
        $this->assertStringContainsString('dedupe', $actor);
    }

    public function testDryRunChangesNothing(): void
    {
        $this->seed();
        ['output' => $out, 'db' => $db] = $this->runMigration(['--dry-run']);

        $this->assertStringContainsStringIgnoringCase('dry run', $out);
        $this->assertSame(8, (int)$db->query("SELECT COUNT(*) FROM courses_people")->fetchColumn());
        $this->assertFalse(
            (bool)$db->query("SELECT 1 FROM sqlite_master WHERE name='idx_courses_people_one_active'")->fetchColumn()
        );
    }

    public function testIsIdempotent(): void
    {
        $this->seed();
        $this->runMigration();
        ['output' => $out, 'db' => $db] = $this->runMigration();

        $this->assertStringContainsStringIgnoringCase('already present', $out);
        $this->assertSame(6, (int)$db->query("SELECT COUNT(*) FROM courses_people")->fetchColumn());
    }
}
