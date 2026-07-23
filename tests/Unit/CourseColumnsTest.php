<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the courses.php column registry and selection helpers.
 *
 * The helpers in includes/course_columns.php are pure functions (request
 * params + cookie in, column key list out; course row in, cell HTML/export
 * text out), so these tests need no database or app bootstrap.
 */
class CourseColumnsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/course_columns.php';
    }

    // ---------------- Registry ----------------

    public function testRegistryEntriesHaveLabels(): void
    {
        foreach (courseColumnRegistry() as $key => $def) {
            $this->assertIsString($key);
            $this->assertNotSame('', $def['label'], "Column '$key' must have a label");
            $this->assertArrayHasKey('sort', $def, "Column '$key' must declare a sort key (or null)");
        }
    }

    public function testDefaultColumnsAllExistInRegistry(): void
    {
        $registry = courseColumnRegistry();
        foreach (defaultCourseColumns() as $key) {
            $this->assertArrayHasKey($key, $registry);
        }
    }

    public function testDefaultColumnsAreDeliberate(): void
    {
        // Changing the default set is a UX decision, not a side effect —
        // this test makes it deliberate. Partner was dropped from the
        // pre-picker legacy six by request (2026-07-08).
        $this->assertSame(
            ['method', 'topic', 'audience', 'status', 'added'],
            defaultCourseColumns()
        );
    }

    // ---------------- Normalization ----------------

    public function testNormalizeFiltersUnknownKeys(): void
    {
        $this->assertSame(
            ['method', 'status'],
            normalizeCourseColumnKeys(['method', 'bogus', 'status', ''])
        );
    }

    public function testNormalizePreservesGivenOrderAndDedupes(): void
    {
        // Submission order IS display order — the arrange arrows depend on it.
        $this->assertSame(
            ['status', 'method', 'topic'],
            normalizeCourseColumnKeys(['status', 'method', 'topic', 'method'])
        );
    }

    public function testNormalizeIgnoresNonStringValues(): void
    {
        $this->assertSame(
            ['topic'],
            normalizeCourseColumnKeys([42, ['nested'], 'topic', null])
        );
    }

    // ---------------- Request resolution ----------------

    public function testResolvePrefersSubmittedColumnsAndMarksCustomized(): void
    {
        $result = resolveCourseColumns(
            ['cols_set' => '1', 'cols' => ['status', 'platform', 'method']],
            'topic,audience'
        );
        $this->assertSame(['status', 'platform', 'method'], $result['columns']);
        $this->assertTrue($result['customized']);
    }

    public function testResolveCookiePreservesSavedOrder(): void
    {
        $result = resolveCourseColumns([], 'github,method,topic');
        $this->assertSame(['github', 'method', 'topic'], $result['columns']);
        $this->assertFalse($result['customized']);
    }

    // ---------------- Arrange (move left/right) ----------------

    public function testMoveColumnRightSwapsWithNeighbour(): void
    {
        $this->assertSame(
            ['method', 'status', 'topic'],
            moveCourseColumnKey(['method', 'topic', 'status'], 'topic', 'right')
        );
    }

    public function testMoveColumnLeftSwapsWithNeighbour(): void
    {
        $this->assertSame(
            ['topic', 'method', 'status'],
            moveCourseColumnKey(['method', 'topic', 'status'], 'topic', 'left')
        );
    }

    public function testMoveColumnAtEdgeIsNoOp(): void
    {
        $keys = ['method', 'topic', 'status'];
        $this->assertSame($keys, moveCourseColumnKey($keys, 'method', 'left'));
        $this->assertSame($keys, moveCourseColumnKey($keys, 'status', 'right'));
    }

    public function testMoveUnknownColumnIsNoOp(): void
    {
        $keys = ['method', 'topic'];
        $this->assertSame($keys, moveCourseColumnKey($keys, 'zorp', 'left'));
        $this->assertSame($keys, moveCourseColumnKey($keys, 'status', 'right'));
    }

    // ---------------- Picker ordering ----------------

    public function testPickerOrderListsSelectedFirstThenRestInRegistryOrder(): void
    {
        $order = courseColumnPickerOrder(['status', 'method']);
        $this->assertSame(['status', 'method'], array_slice($order, 0, 2));
        // The remainder is every other registry key, in registry order.
        $expectedRest = array_values(array_diff(array_keys(courseColumnRegistry()), ['status', 'method']));
        $this->assertSame($expectedRest, array_slice($order, 2));
    }

    public function testPickerOrderCoversWholeRegistry(): void
    {
        $order = courseColumnPickerOrder([]);
        $this->assertSame(array_keys(courseColumnRegistry()), $order);
    }

    public function testResolveSubmittedJunkIsFiltered(): void
    {
        $result = resolveCourseColumns(['cols_set' => '1', 'cols' => ['nope', 'topic']], null);
        $this->assertSame(['topic'], $result['columns']);
        $this->assertTrue($result['customized']);
    }

    public function testResolveSubmittedEmptySelectionMeansCourseOnly(): void
    {
        $result = resolveCourseColumns(['cols_set' => '1'], 'method,topic');
        $this->assertSame([], $result['columns']);
        $this->assertTrue($result['customized']);
    }

    public function testResolveSubmittedScalarColsTreatedAsEmpty(): void
    {
        $result = resolveCourseColumns(['cols_set' => '1', 'cols' => 'method'], null);
        $this->assertSame([], $result['columns']);
        $this->assertTrue($result['customized']);
    }

    public function testResolveFallsBackToCookie(): void
    {
        $result = resolveCourseColumns([], 'method,github');
        $this->assertSame(['method', 'github'], $result['columns']);
        $this->assertFalse($result['customized']);
    }

    public function testResolveNoneCookieMeansCourseOnly(): void
    {
        $result = resolveCourseColumns([], 'none');
        $this->assertSame([], $result['columns']);
        $this->assertFalse($result['customized']);
    }

    public function testResolveGarbageCookieFallsBackToDefaults(): void
    {
        $result = resolveCourseColumns([], 'zorp,blat');
        $this->assertSame(defaultCourseColumns(), $result['columns']);
        $this->assertFalse($result['customized']);
    }

    public function testResolveNoInputFallsBackToDefaults(): void
    {
        $result = resolveCourseColumns([], null);
        $this->assertSame(defaultCourseColumns(), $result['columns']);
        $this->assertFalse($result['customized']);
    }

    // ---------------- Cookie round-trip ----------------

    public function testCookieRoundTrip(): void
    {
        $keys = ['topic', 'model', 'hub'];
        $this->assertSame($keys, decodeCourseColumnsCookie(encodeCourseColumnsCookie($keys)));
    }

    public function testCookieEncodeEmptyIsNoneSentinel(): void
    {
        $this->assertSame('none', encodeCourseColumnsCookie([]));
        $this->assertSame([], decodeCourseColumnsCookie('none'));
    }

    public function testCookieDecodeInvalidReturnsNull(): void
    {
        $this->assertNull(decodeCourseColumnsCookie(null));
        $this->assertNull(decodeCourseColumnsCookie(''));
        $this->assertNull(decodeCourseColumnsCookie('zorp,blat'));
    }

    // ---------------- Cell rendering ----------------

    public function testStatusCellRendersBadge(): void
    {
        $html = renderCourseCell('status', ['status' => 'Active']);
        $this->assertStringContainsString('badge', $html);
        $this->assertStringContainsString('success', $html);
        $this->assertStringContainsString('Active', $html);
    }

    public function testMethodCellLinksToFilter(): void
    {
        $html = renderCourseCell('method', ['method' => 'Webinar']);
        $this->assertStringContainsString('delivery%5B%5D=Webinar', $html);
        $this->assertStringContainsString('>Webinar<', $html);
    }

    public function testCellEscapesHtml(): void
    {
        $html = renderCourseCell('short_name', ['course_short' => '<script>x</script>']);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testGithubCellEmptyWithoutRepoUrl(): void
    {
        $html = renderCourseCell('github', ['repository_url' => null]);
        $this->assertStringNotContainsString('href', $html);
    }

    public function testGithubCellLinksRepo(): void
    {
        $html = renderCourseCell('github', ['repository_url' => 'https://github.com/org/repo']);
        $this->assertStringContainsString('https://github.com/org/repo', $html);
    }

    public function testGithubCellRejectsUnsafeScheme(): void
    {
        // F-3: a javascript:/data: URL must never be emitted as an href.
        $html = renderCourseCell('github', ['repository_url' => 'javascript:alert(document.cookie)']);
        $this->assertStringNotContainsString('href', $html);
        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function testModelCellUsesNameLookup(): void
    {
        $html = renderCourseCell('model', ['completion_model' => 'facilitated'], [
            'modelNames' => ['facilitated' => 'Facilitated Cohort'],
        ]);
        $this->assertStringContainsString('Facilitated Cohort', $html);
        $this->assertStringContainsString('models%5B%5D=facilitated', $html);
    }

    public function testEnrollCellFormatsRange(): void
    {
        $this->assertStringContainsString('10–25', renderCourseCell('enroll', ['min_enroll' => 10, 'max_enroll' => 25]));
        $this->assertStringContainsString('min 10', renderCourseCell('enroll', ['min_enroll' => 10, 'max_enroll' => null]));
        $this->assertStringContainsString('max 25', renderCourseCell('enroll', ['min_enroll' => null, 'max_enroll' => 25]));
    }

    public function testDateCellsFormatDates(): void
    {
        $this->assertStringContainsString('Mar 5, 2026', renderCourseCell('added', ['requested' => '2026-03-05 10:00:00']));
        $this->assertStringContainsString('Jan 2, 2025', renderCourseCell('effective', ['effective_date' => '2025-01-02']));
    }

    // ---------------- Export values ----------------

    public function testExportBadgeColumnsAreYesOrEmpty(): void
    {
        $this->assertSame('Yes', courseColumnExportValue('hub', ['hub_published' => 1]));
        $this->assertSame('', courseColumnExportValue('hub', ['hub_published' => 0]));
        $this->assertSame('Yes', courseColumnExportValue('open_access', ['open_access_optin' => 1]));
    }

    public function testExportDatesAreIsoDates(): void
    {
        $this->assertSame('2026-03-05', courseColumnExportValue('added', ['requested' => '2026-03-05 10:00:00']));
    }

    public function testExportModelUsesNameLookup(): void
    {
        $this->assertSame(
            'Facilitated Cohort',
            courseColumnExportValue('model', ['completion_model' => 'facilitated'], [
                'modelNames' => ['facilitated' => 'Facilitated Cohort'],
            ])
        );
    }

    public function testExportGithubIsRepoUrl(): void
    {
        $this->assertSame(
            'https://github.com/org/repo',
            courseColumnExportValue('github', ['repository_url' => 'https://github.com/org/repo'])
        );
    }

    // ---------------- Hidden input preservation ----------------

    public function testHiddenInputsPreserveScalarsAndArrays(): void
    {
        $html = courseColumnsHiddenInputs(
            ['search' => 'excel', 'topics' => ['A', 'B'], 'cols' => ['method'], 'cols_set' => '1'],
            ['cols', 'cols_set']
        );
        $this->assertStringContainsString('name="search" value="excel"', $html);
        $this->assertStringContainsString('name="topics[]" value="A"', $html);
        $this->assertStringContainsString('name="topics[]" value="B"', $html);
        $this->assertStringNotContainsString('cols', $html);
    }

    public function testHiddenInputsEscapeValues(): void
    {
        $html = courseColumnsHiddenInputs(['search' => '"><script>'], []);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
    }
}
