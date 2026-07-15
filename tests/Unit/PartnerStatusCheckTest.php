<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * partners.status must admit every state the application writes.
 *
 * The CHECK was `status IN ('active', 'inactive')` while the app uses four
 * states, and that broke partner intake outright: new-partner-form.php inserts
 * 'requested' and got "CHECK constraint failed" instead of a partner request.
 * partners/index.php:53 writes 'rejected' and would have failed the same way,
 * as would an admin picking either from the edit form's own dropdown.
 *
 * How it happened is the lesson. The domain was enumerated from the DATA that
 * happened to exist at the time (26 active, 6 inactive — no partner was
 * mid-request that day) rather than from the CODE. A CHECK derived from a
 * snapshot of rows encodes a coincidence, not a rule, and then quietly forbids
 * the states that snapshot missed.
 *
 * Grepping for the writes is what defines this domain:
 *   learninghub/partners/new-partner-form.php:60  -> 'requested'
 *   partners/index.php:31                         -> 'active'   (approve)
 *   partners/index.php:53                         -> 'rejected' (reject)
 *   partners/index.php:786-789                    -> the admin edit dropdown,
 *                                                    offering all four
 */
class PartnerStatusCheckTest extends TestCase
{
    /**
     * @dataProvider validStatusProvider
     */
    public function testAcceptsEveryStatusTheAppWrites(string $status): void
    {
        $this->db->prepare("INSERT INTO partners (name, slug, status) VALUES (?, ?, ?)")
            ->execute(["Partner $status", "partner-$status", $status]);

        $stored = $this->db->query("SELECT status FROM partners WHERE slug = 'partner-$status'")->fetchColumn();
        $this->assertSame($status, $stored);
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function validStatusProvider(): array
    {
        return [
            'requested — new-partner-form.php inserts this' => ['requested'],
            'active — the approve action'                   => ['active'],
            'inactive — retired'                            => ['inactive'],
            'rejected — the reject action'                  => ['rejected'],
        ];
    }

    public function testTheRequestIntakePathWorks(): void
    {
        // The exact insert learninghub/partners/new-partner-form.php makes.
        $this->db->prepare("
            INSERT INTO partners (name, slug, description, link, employee_facing_contact, status)
            VALUES (:name, :slug, :description, :link, :contact, 'requested')
        ")->execute([
            ':name' => 'Ministry of Testing',
            ':slug' => 'ministry-of-testing',
            ':description' => 'A new partner request',
            ':link' => 'https://example.gov.bc.ca',
            ':contact' => 'someone@gov.bc.ca',
        ]);

        $this->assertSame(
            'requested',
            $this->db->query("SELECT status FROM partners WHERE slug = 'ministry-of-testing'")->fetchColumn()
        );
    }

    public function testTheApproveAndRejectPathsWork(): void
    {
        $this->db->exec("INSERT INTO partners (name, slug, status) VALUES ('Pending A', 'pending-a', 'requested')");
        $this->db->exec("INSERT INTO partners (name, slug, status) VALUES ('Pending B', 'pending-b', 'requested')");

        // partners/index.php:31 and :53
        $this->db->exec("UPDATE partners SET status = 'active' WHERE slug = 'pending-a'");
        $this->db->exec("UPDATE partners SET status = 'rejected' WHERE slug = 'pending-b'");

        $this->assertSame('active', $this->db->query("SELECT status FROM partners WHERE slug='pending-a'")->fetchColumn());
        $this->assertSame('rejected', $this->db->query("SELECT status FROM partners WHERE slug='pending-b'")->fetchColumn());
    }

    public function testStillRejectsAStatusTheAppNeverWrites(): void
    {
        // The constraint is widened to match the code, not removed.
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO partners (name, slug, status) VALUES ('Bogus', 'bogus', 'banana')");
    }

    public function testDefaultsToActive(): void
    {
        $this->db->exec("INSERT INTO partners (name, slug) VALUES ('Defaulted', 'defaulted')");
        $this->assertSame('active', $this->db->query("SELECT status FROM partners WHERE slug='defaulted'")->fetchColumn());
    }

    public function testTheAdminDropdownOffersExactlyTheAllowedStatuses(): void
    {
        // The edit form is the user-facing statement of the domain. If it offers
        // a status the schema rejects, an admin gets a 500 for using the UI as
        // designed — which is precisely how this broke.
        $src = (string)file_get_contents(__DIR__ . '/../../partners/index.php');
        preg_match('/id="edit_status".*?<\/select>/s', $src, $m);
        $this->assertNotEmpty($m, 'could not find the edit status dropdown');

        preg_match_all('/<option value="([a-z_]+)"/', $m[0], $opts);
        $offered = $opts[1];
        sort($offered);

        $ddl = (string)$this->db->query(
            "SELECT sql FROM sqlite_master WHERE type='table' AND name='partners'"
        )->fetchColumn();

        foreach ($offered as $status) {
            $this->assertStringContainsString(
                "'$status'",
                $ddl,
                "the edit form offers '$status' but the CHECK does not allow it"
            );
        }
    }
}
