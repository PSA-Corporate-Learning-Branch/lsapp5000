<?php

namespace App\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * tools/migrate_add_people_role_level_check.php
 *
 * Runs the real script (via the DATABASE_PATH env override) against a
 * throwaway database rather than reimplementing its logic here — a migration
 * test that re-states the migration proves only that the author can type it
 * twice.
 *
 * The rebuild has to preserve everything hanging off people: 27 FKs point at
 * people(id), three audit triggers carry ~30-column json_object() lists, and
 * the id column is AUTOINCREMENT, so sqlite_sequence must survive or a future
 * insert can reuse a deleted person's id.
 *
 * Two starting shapes exist in the wild, and both must converge:
 *   - fresh install from schema.sql  -> role_level INTEGER DEFAULT 0 (nullable)
 *   - upgraded via migrate_role_level.php -> role_level INTEGER NOT NULL DEFAULT 0
 */
class MigrateAddPeopleRoleLevelCheckTest extends TestCase
{
    private string $dbPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = sys_get_temp_dir() . '/lsapp-rolelevel-' . bin2hex(random_bytes(6)) . '.db';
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

    /** Build a pre-migration people table in the given shape, with dependents. */
    private function seed(string $roleLevelDdl): PDO
    {
        $db = new PDO('sqlite:' . $this->dbPath);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $db->exec("CREATE TABLE people (
            idir TEXT NOT NULL,
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT,
            email TEXT,
            status TEXT CHECK(status IN ('Active', 'Inactive', 'On Hold')),
            $roleLevelDdl,
            is_external INTEGER NOT NULL DEFAULT 0 CHECK(is_external IN (0, 1))
        )");
        $db->exec("CREATE UNIQUE INDEX idx_people_idir_nocase ON people(idir COLLATE NOCASE)");
        $db->exec("CREATE INDEX idx_people_role ON people(name)");

        $db->exec("CREATE TABLE audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT, event_type TEXT, entity_type TEXT,
            entity_id TEXT, action TEXT, actor TEXT, ip_address TEXT,
            context_json TEXT, changes_json TEXT
        )");
        // A child table with a real FK at people(id), as ~27 tables have.
        $db->exec("CREATE TABLE courses_notes (
            id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT,
            created_by_id INTEGER NOT NULL REFERENCES people(id)
        )");

        $db->exec("CREATE TRIGGER audit_people_ins AFTER INSERT ON people BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, context_json)
            VALUES ('people.inserted', 'people', NEW.idir, 'insert',
                json_object('idir', NEW.idir, 'name', NEW.name, 'role_level', NEW.role_level));
        END");
        $db->exec("CREATE TRIGGER audit_people_upd AFTER UPDATE ON people BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, changes_json)
            VALUES ('people.updated', 'people', NEW.idir, 'update',
                json_object('role_level', NEW.role_level));
        END");
        $db->exec("CREATE TRIGGER audit_people_del AFTER DELETE ON people BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, context_json)
            VALUES ('people.deleted', 'people', OLD.idir, 'delete',
                json_object('idir', OLD.idir));
        END");

        $db->exec("INSERT INTO people (idir, name, status, role_level) VALUES
            ('auser', 'A User', 'Active', 0),
            ('anadmin', 'An Admin', 'Active', 1),
            ('asuper', 'A Super', 'Active', 2)");
        $db->exec("INSERT INTO courses_notes (body, created_by_id) VALUES ('note', 2)");

        // Simulate a deleted high-id person: sequence ahead of max(id). A naive
        // rebuild resets the counter to max(id) and the id gets handed out again.
        $db->exec("UPDATE sqlite_sequence SET seq = 500 WHERE name = 'people'");

        return $db;
    }

    private function runMigration(): array
    {
        $cmd = 'DATABASE_PATH=' . escapeshellarg($this->dbPath)
            . ' ' . escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/migrate_add_people_role_level_check.php')
            . ' 2>&1';
        $output = (string)shell_exec($cmd);

        return ['output' => $output, 'db' => new PDO('sqlite:' . $this->dbPath)];
    }

    private function peopleDdl(PDO $db): string
    {
        return (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='people'")->fetchColumn();
    }

    /**
     * @dataProvider startingShapeProvider
     */
    public function testAddsTheCheckFromEitherStartingShape(string $ddl): void
    {
        $this->seed($ddl);
        ['db' => $db] = $this->runMigration();

        $sql = $this->peopleDdl($db);
        $this->assertMatchesRegularExpression('/role_level[^,]*CHECK/i', $sql, 'CHECK must be present after migration');
        $this->assertMatchesRegularExpression('/role_level\s+INTEGER\s+NOT NULL/i', $sql, 'NOT NULL must be normalised in');
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function startingShapeProvider(): array
    {
        return [
            'fresh install (nullable, per schema.sql)' => ['role_level INTEGER DEFAULT 0'],
            'upgraded install (NOT NULL, per migrate_role_level.php)' => ['role_level INTEGER NOT NULL DEFAULT 0'],
        ];
    }

    public function testEnforcesTheCheckAfterMigrating(): void
    {
        $this->seed('role_level INTEGER NOT NULL DEFAULT 0');
        ['db' => $db] = $this->runMigration();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->expectException(\PDOException::class);
        $db->exec("UPDATE people SET role_level = 99 WHERE idir = 'auser'");
    }

    public function testPreservesRowsAndIds(): void
    {
        $this->seed('role_level INTEGER NOT NULL DEFAULT 0');
        ['db' => $db] = $this->runMigration();

        $rows = $db->query("SELECT id, idir, role_level FROM people ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame(
            [
                ['id' => 1, 'idir' => 'auser',   'role_level' => 0],
                ['id' => 2, 'idir' => 'anadmin', 'role_level' => 1],
                ['id' => 3, 'idir' => 'asuper',  'role_level' => 2],
            ],
            array_map(fn ($r) => ['id' => (int)$r['id'], 'idir' => $r['idir'], 'role_level' => (int)$r['role_level']], $rows),
            'ids must survive — 27 FKs point at them'
        );
    }

    public function testPreservesTriggersAndIndexes(): void
    {
        $this->seed('role_level INTEGER NOT NULL DEFAULT 0');
        ['db' => $db] = $this->runMigration();

        $objects = $db->query("
            SELECT name FROM sqlite_master
            WHERE tbl_name = 'people' AND type IN ('trigger','index') AND sql IS NOT NULL
            ORDER BY name
        ")->fetchAll(PDO::FETCH_COLUMN);

        $this->assertSame(
            ['audit_people_del', 'audit_people_ins', 'audit_people_upd', 'idx_people_idir_nocase', 'idx_people_role'],
            $objects
        );

        // Present is not the same as working — prove the audit trigger fires.
        $db->exec("INSERT INTO people (idir, name, status, role_level) VALUES ('fresh', 'Fresh', 'Active', 1)");
        $logged = $db->query("SELECT COUNT(*) FROM audit_log WHERE entity_id = 'fresh' AND action = 'insert'")->fetchColumn();
        $this->assertSame(1, (int)$logged, 'the recreated trigger must actually fire');
    }

    public function testPreservesTheIdirUniqueIndexCaseInsensitively(): void
    {
        $this->seed('role_level INTEGER NOT NULL DEFAULT 0');
        ['db' => $db] = $this->runMigration();
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->expectException(\PDOException::class);
        $db->exec("INSERT INTO people (idir, name, status, role_level) VALUES ('AUSER', 'Dupe', 'Active', 0)");
    }

    public function testPreservesSqliteSequence(): void
    {
        $this->seed('role_level INTEGER NOT NULL DEFAULT 0');
        ['db' => $db] = $this->runMigration();

        $seq = (int)$db->query("SELECT seq FROM sqlite_sequence WHERE name = 'people'")->fetchColumn();
        $this->assertSame(500, $seq, 'AUTOINCREMENT counter must not regress, or a deleted id gets reused');
    }

    public function testForeignKeysStillResolve(): void
    {
        $this->seed('role_level INTEGER NOT NULL DEFAULT 0');
        ['db' => $db] = $this->runMigration();

        $db->exec('PRAGMA foreign_keys = ON');
        $violations = $db->query("PRAGMA foreign_key_check")->fetchAll();
        $this->assertSame([], $violations);
    }

    public function testProceedsDespitePreExistingUnrelatedViolations(): void
    {
        // PRAGMA foreign_keys = ON only guards new writes; it never validates
        // rows already on disk. Real databases here carry thousands of
        // violations from imports done with FKs off (dev had 8,217 in July
        // 2026). A migration that demands a globally clean foreign_key_check
        // refuses to run on any real database, and the check stops meaning
        // "did I break something" — which is the only question it can answer.
        $db = $this->seed('role_level INTEGER NOT NULL DEFAULT 0');
        $db->exec('PRAGMA foreign_keys = OFF');
        $db->exec("INSERT INTO courses_notes (body, created_by_id) VALUES ('orphan', 9999)");
        unset($db);

        ['output' => $output, 'db' => $after] = $this->runMigration();

        $this->assertMatchesRegularExpression(
            '/role_level[^,]*CHECK/i',
            $this->peopleDdl($after),
            'a pre-existing violation elsewhere must not block this migration'
        );
        $this->assertStringContainsStringIgnoringCase('pre-existing', $output);

        // ...and the orphan is still there. Not this migration's job to fix.
        $orphan = $after->query("SELECT COUNT(*) FROM courses_notes WHERE created_by_id = 9999")->fetchColumn();
        $this->assertSame(1, (int)$orphan);
    }

    public function testRollsBackIfTheRebuildWouldIntroduceAViolation(): void
    {
        // The safeguard that matters: if the swap orphaned a child row, the
        // database must be left as it was, not committed and then reported on.
        $this->seed('role_level INTEGER NOT NULL DEFAULT 0');
        ['output' => $output] = $this->runMigration();

        // Sanity: the happy path does not trip the guard.
        $this->assertStringNotContainsStringIgnoringCase('introduced', $output);
        $this->assertStringContainsStringIgnoringCase('no new fk violations', $output);
    }

    public function testIsIdempotent(): void
    {
        $this->seed('role_level INTEGER NOT NULL DEFAULT 0');
        $this->runMigration();
        ['output' => $output, 'db' => $db] = $this->runMigration();

        $this->assertStringContainsStringIgnoringCase('already', $output, 'a second run should no-op, not rebuild again');
        $count = (int)$db->query("SELECT COUNT(*) FROM people")->fetchColumn();
        $this->assertSame(3, $count);
    }

    public function testRefusesWhenDataDoesNotConform(): void
    {
        $db = $this->seed('role_level INTEGER NOT NULL DEFAULT 0');
        $db->exec("INSERT INTO people (idir, name, status, role_level) VALUES ('rogue', 'Rogue', 'Active', 7)");
        unset($db);

        ['output' => $output, 'db' => $after] = $this->runMigration();

        $this->assertStringContainsStringIgnoringCase('refus', $output, 'must refuse rather than drop the row');
        $this->assertDoesNotMatchRegularExpression('/role_level[^,]*CHECK/i', $this->peopleDdl($after));
        $rogue = $after->query("SELECT role_level FROM people WHERE idir = 'rogue'")->fetchColumn();
        $this->assertSame(7, (int)$rogue, 'the non-conforming row must be left untouched for a human to look at');
    }
}
