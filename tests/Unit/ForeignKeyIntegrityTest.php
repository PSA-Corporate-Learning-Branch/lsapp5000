<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Guards against regressions in foreign-key integrity. The test DB is freshly
 * built from tests/setup.sql each run, so any violation here means a fixture
 * or migration is producing orphaned rows.
 */
class ForeignKeyIntegrityTest extends TestCase
{
    public function testNoForeignKeyViolations(): void
    {
        $this->db->exec('PRAGMA foreign_keys = ON');
        $violations = $this->db->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($violations)) {
            $msg = "Found " . count($violations) . " FK violations:\n";
            foreach (array_slice($violations, 0, 10) as $v) {
                $msg .= "  " . $v['table'] . " rowid=" . ($v['rowid'] ?? '?')
                    . " -> " . $v['parent'] . " (fkid=" . ($v['fkid'] ?? '?') . ")\n";
            }
            if (count($violations) > 10) {
                $msg .= "  ...and " . (count($violations) - 10) . " more.\n";
            }
            $this->fail($msg);
        }

        $this->assertEmpty($violations);
    }
}
