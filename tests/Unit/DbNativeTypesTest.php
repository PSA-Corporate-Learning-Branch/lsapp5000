<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Regression lock for the native-type DB boundary contract.
 *
 * pdo_sqlite returns native PHP types — INTEGER -> int, REAL -> float,
 * TEXT -> string — by DEFAULT on PHP 8.1+ (the project runs 8.3/8.4). The app
 * depends on this everywhere: role_level === comparisons, the COUNT() === 0
 * empty-state affordances, and JSON wire formats that must emit bare numbers.
 *
 * This is why the type-safety roadmap's "set PDO::ATTR_STRINGIFY_FETCHES=false"
 * step (docs/type-safety-audit-2026-06-07.md, Phase 2) is a no-op on this
 * runtime and was intentionally skipped — the values already arrive native.
 *
 * These assertions are the guard: if anyone ever sets ATTR_STRINGIFY_FETCHES=true
 * on the shared connections (includes/db_connection.php, includes/secondary_db.php),
 * or the runtime regresses below PHP 8.1, they go red — surfacing the silent
 * string-vs-int divergence before it ships. The connection here mirrors those
 * factories exactly (ERRMODE + FETCH_ASSOC, nothing else; see TestCase::setUp).
 */
class DbNativeTypesTest extends TestCase
{
    public function testIntegerRealAndTextColumnsReturnNativeTypes(): void
    {
        $this->db->exec("CREATE TEMP TABLE native_probe (i INTEGER, r REAL, t TEXT, n INTEGER)");
        $this->db->exec("INSERT INTO native_probe (i, r, t, n) VALUES (5, 1.5, 'abc', NULL)");

        $row = $this->db->query("SELECT i, r, t, n FROM native_probe")->fetch(PDO::FETCH_ASSOC);

        $this->assertSame(5, $row['i'], 'INTEGER column must return a native int, not "5"');
        $this->assertSame(1.5, $row['r'], 'REAL column must return a native float, not "1.5"');
        $this->assertSame('abc', $row['t'], 'TEXT column must return a native string');
        $this->assertNull($row['n'], 'NULL must return null');
    }

    public function testIntegerColumnIsNativeViaPreparedStatement(): void
    {
        $this->db->exec("CREATE TEMP TABLE native_probe_prep (i INTEGER)");
        $this->db->exec("INSERT INTO native_probe_prep (i) VALUES (42)");

        $stmt = $this->db->prepare("SELECT i FROM native_probe_prep WHERE i = ?");
        $stmt->execute([42]);
        $this->assertSame(42, $stmt->fetchColumn(), 'Prepared-statement fetch must also return native int');
    }

    public function testCountAggregateReturnsNativeIntSoEqualsZeroHolds(): void
    {
        // Guards the Phase 0 bug class: `COUNT(*) === 0` is permanent dead code
        // only when the aggregate comes back as the string "0" (pre-8.1). On
        // PHP 8.1+ it is int 0, so the strict comparison works.
        $count = $this->db->query(
            "SELECT COUNT(*) AS c FROM sqlite_master WHERE type = 'no-such-type'"
        )->fetchColumn();

        $this->assertSame(0, $count);
        $this->assertTrue($count === 0, '`COUNT() === 0` must hold for empty-state affordances to render');
    }

    public function testRbacRoleLevelComesBackAsNativeInt(): void
    {
        // role_level gates every privileged check via getUserRoleLevel(); a
        // string here would silently break the === comparisons it feeds.
        $this->loadFixture('basic_data.sql');
        $level = $this->db->query(
            "SELECT role_level FROM people WHERE role_level IS NOT NULL ORDER BY id LIMIT 1"
        )->fetchColumn();

        $this->assertIsInt($level, 'people.role_level must be a native int for RBAC === checks');
    }
}
