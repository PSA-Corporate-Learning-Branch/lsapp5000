<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class PartnerResolverTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../../sync/includes/sync_warnings.php';
        require_once __DIR__ . '/../../sync/includes/partner_resolver.php';

        syncWarningsReset();
        resetPartnerResolverCache();

        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (530, 'Emergency Management and Climate Readiness', 'emcr', 'active')");
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (59,  'PSA Corporate Learning Branch',          'psa-clb', 'active')");
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (6,   'Workplace Health and Safety',            'whs', 'active')");

        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id, source) VALUES ('EMCR', 530, 'test')");
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id, source) VALUES ('PSA',  59,  'test')");
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id, source) VALUES ('CLB',  59,  'test')");
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id, source) VALUES ('WHS',  6,   'test')");
    }

    public function testResolvesShortCodeToCanonicalName(): void
    {
        [$id, $name] = resolvePartnerAlias($this->db, 'EMCR');
        $this->assertSame(530, $id);
        $this->assertSame('Emergency Management and Climate Readiness', $name);
    }

    public function testTwoAliasesCanPointToSamePartner(): void
    {
        [$idA] = resolvePartnerAlias($this->db, 'PSA');
        [$idB] = resolvePartnerAlias($this->db, 'CLB');
        $this->assertSame(59, $idA);
        $this->assertSame(59, $idB);
    }

    public function testResolvesCanonicalNameWhenPassedDirectly(): void
    {
        [$id, $name] = resolvePartnerAlias($this->db, 'Workplace Health and Safety');
        $this->assertSame(6, $id);
        $this->assertSame('Workplace Health and Safety', $name);
    }

    public function testCaseInsensitiveFallback(): void
    {
        [$id, $name] = resolvePartnerAlias($this->db, 'emcr');
        $this->assertSame(530, $id);
        $this->assertSame('Emergency Management and Climate Readiness', $name);
    }

    public function testUnknownAliasReturnsNullsAndRecordsWarning(): void
    {
        [$id, $name] = resolvePartnerAlias($this->db, 'NEVERHEARDOFIT');
        $this->assertNull($id);
        $this->assertNull($name);

        $warnings = getSyncWarnings();
        $this->assertArrayHasKey('partner_alias_not_found', $warnings);
        $this->assertArrayHasKey('NEVERHEARDOFIT', $warnings['partner_alias_not_found']);
        $this->assertSame(1, $warnings['partner_alias_not_found']['NEVERHEARDOFIT']['count']);
    }

    public function testRepeatedUnknownAliasIncrementsCounter(): void
    {
        resolvePartnerAlias($this->db, 'GHOST');
        resolvePartnerAlias($this->db, 'GHOST');
        resolvePartnerAlias($this->db, 'GHOST');

        $warnings = getSyncWarnings();
        $this->assertSame(3, $warnings['partner_alias_not_found']['GHOST']['count']);
    }

    public function testEmptyInputReturnsNullsWithoutWarning(): void
    {
        [$id, $name] = resolvePartnerAlias($this->db, '');
        $this->assertNull($id);
        $this->assertNull($name);

        $warnings = getSyncWarnings();
        $this->assertEmpty($warnings);
    }

    public function testWorksWhenAliasTableIsAbsent(): void
    {
        // Drop the alias table to verify graceful fallback to partners.name lookup.
        $db = new \PDO('sqlite::memory:');
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE partners (id INTEGER PRIMARY KEY, name TEXT, slug TEXT, status TEXT)");
        $db->exec("INSERT INTO partners (id, name, slug, status) VALUES (1, 'Solo Partner', 'solo', 'active')");

        resetPartnerResolverCache();
        [$id, $name] = resolvePartnerAlias($db, 'Solo Partner');
        $this->assertSame(1, $id);
        $this->assertSame('Solo Partner', $name);
    }
}
