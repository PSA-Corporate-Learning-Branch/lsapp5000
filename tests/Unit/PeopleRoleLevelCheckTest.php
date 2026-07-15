<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * role_level is the authorization tier. The database must constrain it.
 *
 * getUserRoleLevel() coalesces a missing value to 0, so a corrupt role_level
 * fails closed rather than escalating — but that is a catch, not a guarantee.
 * It means a bad write is silently absorbed as a demotion instead of being
 * rejected. The domain belongs in the schema, next to people.status, which has
 * been CHECKed all along despite mattering less.
 */
class PeopleRoleLevelCheckTest extends TestCase
{
    public function testAcceptsTheThreeDefinedTiers(): void
    {
        foreach ([0, 1, 2] as $level) {
            $this->db->prepare("INSERT INTO people (idir, name, status, role_level) VALUES (?, 'T', 'Active', ?)")
                ->execute(["tier$level", $level]);
        }

        $count = (int)$this->db->query("SELECT COUNT(*) FROM people WHERE idir LIKE 'tier%'")->fetchColumn();
        $this->assertSame(3, $count);
    }

    /**
     * @dataProvider invalidLevelProvider
     */
    public function testRejectsValuesOutsideTheTier(int $level): void
    {
        $this->expectException(\PDOException::class);
        $this->db->prepare("INSERT INTO people (idir, name, status, role_level) VALUES (?, 'T', 'Active', ?)")
            ->execute(["bad$level", $level]);
    }

    /**
     * @return array<string, array{0:int}>
     */
    public static function invalidLevelProvider(): array
    {
        return [
            'above the top tier'   => [3],
            'far above'            => [999],
            'negative'             => [-1],
            'the unauth sentinel'  => [-1],
        ];
    }

    public function testRejectsNull(): void
    {
        // -1 means "not authenticated" in getUserRoleLevel() and is never a
        // stored value; NULL previously was storable and meant nothing at all.
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO people (idir, name, status, role_level) VALUES ('nulluser', 'T', 'Active', NULL)");
    }

    public function testDefaultsToUserTierWhenOmitted(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status) VALUES ('defaulted', 'T', 'Active')");
        $level = $this->db->query("SELECT role_level FROM people WHERE idir = 'defaulted'")->fetchColumn();
        $this->assertSame(0, (int)$level, 'a person with no explicit tier must be a plain user');
    }

    public function testRejectsAnUpdateOutOfRange(): void
    {
        // The realistic corruption path is an UPDATE, not an INSERT.
        $this->db->exec("INSERT INTO people (idir, name, status, role_level) VALUES ('promote', 'T', 'Active', 0)");
        $this->expectException(\PDOException::class);
        $this->db->exec("UPDATE people SET role_level = 99 WHERE idir = 'promote'");
    }

    public function testSchemaAndTestSetupAgree(): void
    {
        // schema.sql once said `role_level INTEGER DEFAULT 0` while
        // tests/setup.sql and the live database both said NOT NULL — so tests
        // ran against a stricter constraint than a fresh install produced, and
        // the NULL case was untested by construction. Pin them together.
        $schema = (string)file_get_contents(__DIR__ . '/../../database/schema.sql');
        $setup  = (string)file_get_contents(__DIR__ . '/../setup.sql');

        foreach (['database/schema.sql' => $schema, 'tests/setup.sql' => $setup] as $label => $sql) {
            $this->assertMatchesRegularExpression(
                '/role_level\s+INTEGER\s+NOT NULL\s+DEFAULT\s+0\s+CHECK\s*\(\s*role_level\s+IN\s*\(0,\s*1,\s*2\)\s*\)/i',
                $sql,
                "$label must declare role_level NOT NULL with the tier CHECK"
            );
        }
    }
}
