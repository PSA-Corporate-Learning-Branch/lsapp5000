<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Contract tests for sync/includes/course_matcher.php — the pure matching,
 * identity-reconciliation, and name-collision logic for the ELM course sync's
 * re-keying on item_code (with elm_course_id fallback).
 *
 * Design reference: the "re-key the ELM course sync on item_code" plan.
 * Locked decisions encoded here:
 *   - Primary match on normalized UPPER(TRIM(item_code)), non-blank only —
 *     NEVER blank-to-blank (the Sept-17-2025 MBCPS data-loss guard).
 *   - Fallback match on elm_course_id, non-blank only.
 *   - Bidirectional backfill on match: blank elm_course_id <- feed Course ID;
 *     blank item_code <- feed Course Code.
 *   - Conflict policy: elm_course_id is FEED-authoritative (overwrite + log);
 *     item_code is ADMIN-authoritative (keep DB + log conflict).
 *   - Name-collision guard: skip insert when an existing PSALS course matches
 *     by normalized name but not by identity.
 *   - Removal sweep keyed by the unique course_id (never by item_code).
 *
 * The matcher is deliberately side-effect-free so it is unit-testable without
 * the CSV/file/DB harness, mirroring SyncHelpersTest / SyncLoggingTest.
 */
class ElmCourseMatchTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../sync/includes/course_matcher.php';
    }

    /**
     * Minimal existing-course row as the matcher consumes it.
     *
     * @return array<string, mixed>
     */
    private function course(string $courseId, string $itemCode, string $elmCourseId, string $name = ''): array
    {
        return [
            'course_id'     => $courseId,
            'item_code'     => $itemCode,
            'elm_course_id' => $elmCourseId,
            'course_name'   => $name,
        ];
    }

    // ── normalizers ────────────────────────────────────────────────────────

    public function testNormalizeItemCodeUppercasesAndTrims(): void
    {
        $this->assertSame('ITEM-1234', normalizeItemCode('  item-1234 '));
        $this->assertSame('ITEM-1234', normalizeItemCode('ITEM-1234'));
        $this->assertSame('', normalizeItemCode(''));
        $this->assertSame('', normalizeItemCode('   '));
        $this->assertSame('', normalizeItemCode(null));
    }

    public function testNormalizeCourseNameLowercasesTrimsAndCollapsesWhitespace(): void
    {
        $this->assertSame('workplace safety 101', normalizeCourseName('  Workplace   Safety 101 '));
        $this->assertSame('workplace safety 101', normalizeCourseName("Workplace\tSafety\n101"));
        $this->assertSame('', normalizeCourseName(''));
        $this->assertSame('', normalizeCourseName(null));
    }

    // ── index building ─────────────────────────────────────────────────────

    public function testBuildIndexesSkipsBlankKeysAndIndexesByAllAxes(): void
    {
        $indexes = buildCourseMatchIndexes([
            $this->course('C1', 'ITEM-A', '111', 'Alpha'),
            $this->course('C2', '', '222', 'Beta'),          // blank item_code
            $this->course('C3', 'ITEM-C', '', 'Gamma'),      // blank elm_course_id
            $this->course('C4', '', '', 'Delta'),            // both blank
        ]);

        // item_code index: only non-blank, normalized keys
        $this->assertArrayHasKey('ITEM-A', $indexes['byItemCode']);
        $this->assertArrayHasKey('ITEM-C', $indexes['byItemCode']);
        $this->assertArrayNotHasKey('', $indexes['byItemCode']);
        $this->assertCount(2, $indexes['byItemCode']);

        // elm index: only non-blank
        $this->assertArrayHasKey('111', $indexes['byElmId']);
        $this->assertArrayHasKey('222', $indexes['byElmId']);
        $this->assertArrayNotHasKey('', $indexes['byElmId']);
        $this->assertCount(2, $indexes['byElmId']);

        // name index: all courses with a non-blank name
        $this->assertArrayHasKey('delta', $indexes['byName']);

        // no spurious collisions
        $this->assertSame([], $indexes['itemCodeCollisions']);
    }

    public function testBuildIndexesDetectsItemCodeCollisions(): void
    {
        $indexes = buildCourseMatchIndexes([
            $this->course('C1', 'DUP-1', '111', 'Alpha'),
            $this->course('C2', 'dup-1', '222', 'Beta'),  // same normalized code
        ]);

        $this->assertArrayHasKey('DUP-1', $indexes['itemCodeCollisions']);
        $this->assertEqualsCanonicalizing(['C1', 'C2'], $indexes['itemCodeCollisions']['DUP-1']);
    }

    // ── matching ───────────────────────────────────────────────────────────

    public function testItemCodeMatchIsCaseAndWhitespaceInsensitive(): void
    {
        $indexes = buildCourseMatchIndexes([$this->course('C1', 'ITEM-1234', '999', 'Alpha')]);

        $m = matchFeedCourse($indexes, ' item-1234 ', '');

        $this->assertSame('matched', $m['result']);
        $this->assertSame('item_code', $m['matched_via']);
        $this->assertSame('C1', $m['course']['course_id']);
    }

    public function testBlankFeedItemCodeNeverMatchesBlankDbItemCode(): void
    {
        // The Sept-17-2025 MBCPS guard: two blank-item_code courses must not
        // collide, and a blank feed code must not match them.
        $indexes = buildCourseMatchIndexes([
            $this->course('C1', '', '', 'Alpha'),
            $this->course('C2', '', '', 'Beta'),
        ]);

        $m = matchFeedCourse($indexes, '', '');

        $this->assertSame('no_match', $m['result']);
        $this->assertNull($m['matched_via']);
        $this->assertNull($m['course']);
    }

    public function testElmCourseIdFallbackWhenItemCodeBlank(): void
    {
        $indexes = buildCourseMatchIndexes([$this->course('C1', '', '20055', 'Alpha')]);

        $m = matchFeedCourse($indexes, '', '20055');

        $this->assertSame('matched', $m['result']);
        $this->assertSame('elm_course_id', $m['matched_via']);
        $this->assertSame('C1', $m['course']['course_id']);
    }

    public function testItemCodeTakesPrecedenceOverElmCourseId(): void
    {
        // Feed item_code points at courseX; feed elm points at a DIFFERENT
        // courseY. item_code must win.
        $indexes = buildCourseMatchIndexes([
            $this->course('CX', 'ITEM-A', '111', 'Alpha'),
            $this->course('CY', 'ITEM-B', '222', 'Beta'),
        ]);

        $m = matchFeedCourse($indexes, 'ITEM-A', '222');

        $this->assertSame('matched', $m['result']);
        $this->assertSame('item_code', $m['matched_via']);
        $this->assertSame('CX', $m['course']['course_id']);
    }

    public function testAmbiguousItemCodeMatchIsReportedNotGuessed(): void
    {
        $indexes = buildCourseMatchIndexes([
            $this->course('C1', 'DUP-1', '111', 'Alpha'),
            $this->course('C2', 'DUP-1', '222', 'Beta'),
        ]);

        $m = matchFeedCourse($indexes, 'dup-1', '');

        $this->assertSame('ambiguous', $m['result']);
        $this->assertSame('item_code', $m['matched_via']);
        $this->assertNull($m['course']);
    }

    public function testNoMatchWhenNeitherKeyHits(): void
    {
        $indexes = buildCourseMatchIndexes([$this->course('C1', 'ITEM-A', '111', 'Alpha')]);

        $m = matchFeedCourse($indexes, 'ITEM-NOPE', '999');

        $this->assertSame('no_match', $m['result']);
    }

    // ── identity reconciliation (backfill + conflict policy) ────────────────

    public function testBackfillElmCourseIdWhenDbBlankOnItemMatch(): void
    {
        $existing = $this->course('C1', 'ITEM-A', '', 'Alpha');

        $r = reconcileCourseIdentity($existing, 'ITEM-A', '555');

        $this->assertSame('backfill', $r['elm_course_id']['action']);
        $this->assertSame('555', $r['elm_course_id']['value']);
        $this->assertFalse($r['elm_course_id']['conflict']);
        $this->assertSame('keep', $r['item_code']['action']);
    }

    public function testBackfillItemCodeWhenDbBlankOnElmMatch(): void
    {
        $existing = $this->course('C1', '', '555', 'Alpha');

        $r = reconcileCourseIdentity($existing, 'ITEM-A', '555');

        $this->assertSame('backfill', $r['item_code']['action']);
        $this->assertSame('ITEM-A', $r['item_code']['value']);
        $this->assertFalse($r['item_code']['conflict']);
        $this->assertSame('keep', $r['elm_course_id']['action']);
    }

    public function testItemCodeConflictKeepsDbAndFlags(): void
    {
        // Admin-entered item_code is identity: a differing feed code does NOT
        // overwrite it; it is kept and the conflict is flagged for logging.
        $existing = $this->course('C1', 'ITEM-OLD', '555', 'Alpha');

        $r = reconcileCourseIdentity($existing, 'ITEM-NEW', '555');

        $this->assertSame('keep', $r['item_code']['action']);
        $this->assertTrue($r['item_code']['conflict']);
        $this->assertSame('ITEM-OLD', $r['item_code']['old']);
        $this->assertSame('ITEM-NEW', $r['item_code']['feed']);
    }

    public function testElmCourseIdConflictPrefersFeedAndFlags(): void
    {
        // elm_course_id is FEED-authoritative: a differing feed value overwrites
        // the DB value, and the change is flagged for logging.
        $existing = $this->course('C1', 'ITEM-A', '111', 'Alpha');

        $r = reconcileCourseIdentity($existing, 'ITEM-A', '222');

        $this->assertSame('overwrite', $r['elm_course_id']['action']);
        $this->assertSame('222', $r['elm_course_id']['value']);
        $this->assertSame('111', $r['elm_course_id']['old']);
        $this->assertTrue($r['elm_course_id']['conflict']);
    }

    public function testItemCodeCaseOnlyDifferenceIsNotAConflictAndPreservesAdminForm(): void
    {
        // DB 'ITEM-A' vs feed 'item-a' normalize equal — keep the admin's form,
        // no write, no conflict.
        $existing = $this->course('C1', 'ITEM-A', '555', 'Alpha');

        $r = reconcileCourseIdentity($existing, 'item-a', '555');

        $this->assertSame('keep', $r['item_code']['action']);
        $this->assertFalse($r['item_code']['conflict']);
    }

    public function testBlankFeedValuesNeverOverwritePopulatedDbIdentity(): void
    {
        // An item-only feed row (no elm) and a populated DB elm must leave the
        // DB elm untouched; likewise a blank feed item_code never clears a
        // populated DB item_code.
        $existing = $this->course('C1', 'ITEM-A', '555', 'Alpha');

        $r = reconcileCourseIdentity($existing, '', '');

        $this->assertSame('keep', $r['elm_course_id']['action']);
        $this->assertFalse($r['elm_course_id']['conflict']);
        $this->assertSame('keep', $r['item_code']['action']);
        $this->assertFalse($r['item_code']['conflict']);
    }

    // ── name-collision guard ────────────────────────────────────────────────

    public function testNameCollisionFoundForUnmatchedFeedCourse(): void
    {
        $indexes = buildCourseMatchIndexes([
            $this->course('C1', 'ITEM-A', '111', 'Workplace Safety 101'),
        ]);

        $hit = findNameCollision($indexes, '  workplace   safety 101 ');

        $this->assertNotNull($hit);
        $this->assertSame('C1', $hit['course_id']);
    }

    public function testNoNameCollisionWhenNamesDiffer(): void
    {
        $indexes = buildCourseMatchIndexes([
            $this->course('C1', 'ITEM-A', '111', 'Workplace Safety 101'),
        ]);

        $this->assertNull(findNameCollision($indexes, 'Totally Different Course'));
    }

    // ── removal sweep keyed by course_id ────────────────────────────────────

    public function testUnmatchedCourseIdsKeyByCourseIdNotItemCode(): void
    {
        // Two courses with blank item_code but distinct course_ids must both be
        // tracked independently — keying the sweep by item_code would collapse
        // them and lose one (the Sept-17-2025 collision class).
        $existing = [
            $this->course('C1', '', '', 'Alpha'),
            $this->course('C2', '', '', 'Beta'),
            $this->course('C3', 'ITEM-C', '333', 'Gamma'),
        ];

        // Only C1 was matched against the feed this run.
        $unmatched = unmatchedCourseIds($existing, ['C1' => true]);

        $this->assertEqualsCanonicalizing(['C2', 'C3'], $unmatched);
    }
}
