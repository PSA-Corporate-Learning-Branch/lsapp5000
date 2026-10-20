<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

class MinistrySyncTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/ministry_service.php';
        require_once __DIR__ . '/../../tools/migrate_ministries.php';
    }

    /** @param list<array<string, mixed>>|null $rows */
    private function feed(?array $rows = null): string
    {
        return json_encode(['ministries' => $rows ?? [
            ['name' => "Citizens' Services", 'acronym' => 'CITZ', 'sector' => 'Governance Sector'],
            ['name' => 'Health', 'acronym' => 'HLTH', 'sector' => 'Health Sector'],
        ]], JSON_THROW_ON_ERROR);
    }

    private function auditCount(): int
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE entity_type = 'ministries'")->fetchColumn();
    }

    public function testImportAndIdenticalRerunPreserveIdsTimestampsAndAuditTrail(): void
    {
        $this->assertSame(
            ['added' => 2, 'updated' => 0, 'deactivated' => 0, 'unchanged' => 0],
            syncMinistries($this->db, $this->feed())
        );
        $before = getMinistries($this->db);
        $this->assertSame(['CITZ', 'HLTH'], array_column($before, 'acronym'));
        $this->assertSame(2, $this->auditCount());

        $this->assertSame(
            ['added' => 0, 'updated' => 0, 'deactivated' => 0, 'unchanged' => 2],
            syncMinistries($this->db, $this->feed())
        );
        $this->assertSame($before, getMinistries($this->db));
        $this->assertSame(2, $this->auditCount());
        $this->assertSame($before[0], getMinistryByAcronym($this->db, ' citz '));
        $this->assertNull(getMinistryByAcronym($this->db, 'UNKNOWN'));
    }

    public function testChangesRemovalAndReactivationPreserveLocalIds(): void
    {
        syncMinistries($this->db, $this->feed());
        $before = getMinistries($this->db);
        $changed = $this->feed([
            ['name' => 'Renamed Services', 'acronym' => 'citz', 'sector' => 'New Sector'],
        ]);
        $this->assertSame(
            ['added' => 0, 'updated' => 1, 'deactivated' => 1, 'unchanged' => 0],
            syncMinistries($this->db, $changed)
        );
        $this->assertCount(1, getMinistries($this->db));
        $this->assertCount(2, getMinistries($this->db, true));
        $renamed = getMinistryByAcronym($this->db, 'CITZ');
        $this->assertSame($before[0]['id'], $renamed['id']);
        $this->assertSame('Renamed Services', $renamed['name']);
        $this->assertSame('New Sector', $renamed['sector']);
        $this->assertSame(0, (int)getMinistryByAcronym($this->db, 'HLTH')['is_active']);
        $this->assertSame(4, $this->auditCount());

        $again = syncMinistries($this->db, $changed);
        $this->assertSame(0, $again['deactivated']);
        $this->assertSame(4, $this->auditCount());

        syncMinistries($this->db, $this->feed());
        $this->assertSame(array_column($before, 'id'), array_column(getMinistries($this->db), 'id'));
        $this->assertSame(1, (int)getMinistryByAcronym($this->db, 'HLTH')['is_active']);
    }

    public function testNewAcronymCreatesNewIdAndRetainsHistoricalKey(): void
    {
        syncMinistries($this->db, $this->feed());
        $old = getMinistryByAcronym($this->db, 'CITZ');
        syncMinistries($this->db, $this->feed([
            ['name' => "Citizens' Services", 'acronym' => 'NEW', 'sector' => 'Governance Sector'],
        ]));

        $this->assertNotSame($old['id'], getMinistryByAcronym($this->db, 'NEW')['id']);
        $this->assertSame($old['id'], getMinistryByAcronym($this->db, 'CITZ')['id']);
        $this->assertSame(0, (int)getMinistryByAcronym($this->db, 'CITZ')['is_active']);
    }

    public function testDryRunReportsAllProposedChangesWithoutWrites(): void
    {
        syncMinistries($this->db, $this->feed());
        $before = getMinistries($this->db, true);
        $result = syncMinistries($this->db, $this->feed([
            ['name' => 'Renamed', 'acronym' => 'CITZ', 'sector' => 'Governance Sector'],
            ['name' => 'Forests', 'acronym' => 'FOR', 'sector' => 'Natural Resource Sector'],
        ]), true);

        $this->assertSame(['added' => 1, 'updated' => 1, 'deactivated' => 1, 'unchanged' => 0], $result);
        $this->assertSame($before, getMinistries($this->db, true));
        $this->assertSame(2, $this->auditCount());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidFeeds(): iterable
    {
        yield 'malformed JSON' => ['{"ministries":'];
        yield 'HTML response' => ['<html>Unavailable</html>'];
        yield 'missing list' => ['{}'];
        yield 'null' => ['null'];
        yield 'empty list' => ['{"ministries":[]}'];
        yield 'object instead of array' => ['{"ministries":{"0":{"acronym":"A","name":"A","sector":"A"}}}'];
        yield 'missing sector' => ['{"ministries":[{"acronym":"A","name":"A"}]}'];
        yield 'numeric name' => ['{"ministries":[{"acronym":"A","name":123,"sector":"A"}]}'];
        yield 'blank field' => ['{"ministries":[{"acronym":"A","name":" ","sector":"A"}]}'];
        yield 'invalid acronym' => ['{"ministries":[{"acronym":"A B","name":"A","sector":"A"}]}'];
        yield 'duplicate acronym' => ['{"ministries":[
            {"acronym":"A","name":"First","sector":"A"},
            {"acronym":" a ","name":"Second","sector":"B"}
        ]}'];
        yield 'invalid row after valid row' => ['{"ministries":[
            {"acronym":"NEW","name":"New","sector":"New"},
            null
        ]}'];
    }

    #[DataProvider('invalidFeeds')]
    public function testInvalidSnapshotsLeaveExistingDataUntouched(string $json): void
    {
        syncMinistries($this->db, $this->feed());
        $before = getMinistries($this->db, true);
        $error = null;
        try {
            syncMinistries($this->db, $json);
        } catch (Throwable $e) {
            $error = $e;
        }
        $this->assertNotNull($error);
        $this->assertSame($before, getMinistries($this->db, true));
        $this->assertSame(2, $this->auditCount());
        $this->assertFalse($this->db->inTransaction());
    }

    public function testDatabaseFailureRollsBackEarlierWritesAndAuditEvents(): void
    {
        syncMinistries($this->db, $this->feed());
        $before = getMinistries($this->db, true);
        $this->db->exec("
            CREATE TRIGGER fail_ministry_deactivation BEFORE UPDATE ON ministries
            WHEN NEW.is_active = 0 BEGIN SELECT RAISE(ABORT, 'test failure'); END
        ");

        try {
            syncMinistries($this->db, $this->feed([
                ['name' => 'Changed', 'acronym' => 'CITZ', 'sector' => 'New'],
                ['name' => 'Forests', 'acronym' => 'FOR', 'sector' => 'Natural Resource Sector'],
            ]));
            $this->fail('Expected the database to reject deactivation.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('test failure', $e->getMessage());
        }

        $this->assertSame($before, getMinistries($this->db, true));
        $this->assertSame(2, $this->auditCount());
        $this->assertFalse($this->db->inTransaction());
    }

    public function testMigrationCreatesCanonicalTableAndTriggersAndCanBeRepeated(): void
    {
        $this->db->exec('DROP TABLE ministries');
        migrateMinistries($this->db);
        syncMinistries($this->db, $this->feed());
        $before = getMinistries($this->db, true);
        migrateMinistries($this->db);

        $this->assertSame($before, getMinistries($this->db, true));
        $canonical = new PDO('sqlite::memory:');
        $canonical->sqliteCreateFunction('audit_actor', static fn () => 'test', 0);
        $canonical->sqliteCreateFunction('audit_ip', static fn () => 'cli', 0);
        $canonical->sqliteCreateFunction('audit_diff', static fn ($old, $new) => null, 2);
        $canonical->exec(file_get_contents(__DIR__ . '/../../database/schema.sql'));
        $query = "SELECT type, name, sql FROM sqlite_master WHERE tbl_name = 'ministries' ORDER BY type, name";
        $this->assertSame(
            $canonical->query($query)->fetchAll(PDO::FETCH_ASSOC),
            $this->db->query($query)->fetchAll(PDO::FETCH_ASSOC)
        );
        $this->assertSame(2, $this->auditCount());
    }

    public function testAcronymIsUniqueRegardlessOfCase(): void
    {
        syncMinistries($this->db, $this->feed());
        $this->expectException(PDOException::class);
        $this->db->exec("INSERT INTO ministries (acronym, name, sector) VALUES ('citz', 'Duplicate', 'Sector')");
    }
}
