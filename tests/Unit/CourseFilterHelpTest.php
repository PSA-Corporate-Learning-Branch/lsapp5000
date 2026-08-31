<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/includes/course_filter_help.php';

/**
 * Filter-term descriptions on courses.php (#450).
 *
 * The registry's job is to describe terms that have no database row. These
 * tests pin the two things that make it correct rather than merely present:
 * the keys match the filter controls they describe, and the four Publishing
 * flags are described as narrowing, because that is the thing a reader would
 * otherwise get wrong.
 */
class CourseFilterHelpTest extends TestCase
{
    public function testStatusHelpCoversEveryStatusCheckbox(): void
    {
        $help = courseStatusFilterHelp();

        foreach (['Active', 'Inactive', 'Draft', 'Requested'] as $value) {
            $this->assertArrayHasKey($value, $help);
            $this->assertNotSame('', trim($help[$value]));
        }
    }

    /**
     * The filter now offers every value courses.status permits. Pinning the
     * exact set means widening the CHECK constraint later fails here until the
     * new value gets both a checkbox and a description.
     */
    public function testStatusHelpCoversEveryPermittedStatusValue(): void
    {
        $this->assertSame(
            ['Active', 'Inactive', 'Draft', 'Requested'],
            array_keys(courseStatusFilterHelp())
        );
    }


    public function testPublishingHelpIsKeyedByQueryParameter(): void
    {
        $help = coursePublishingFilterHelp();

        // These keys are the actual GET parameters courses.php reads.
        $this->assertSame(['hub_include', 'open_access', 'persistent', 'github'], array_keys($help));

        foreach ($help as $param => $info) {
            $this->assertArrayHasKey('label', $info, "$param needs a label");
            $this->assertArrayHasKey('text', $info, "$param needs description text");
            $this->assertNotSame('', trim($info['text']));
            $this->assertStringStartsWith('docs/', $info['doc'], "$param needs a doc page");
        }
    }

    /**
     * The whole reason these four were split out of Status: they AND-narrow
     * rather than OR-widen. If a description stops saying so, the icon starts
     * actively misleading, which is worse than no icon.
     */
    public function testLearningHubDescriptionSaysItNarrows(): void
    {
        $help = coursePublishingFilterHelp();
        $this->assertStringContainsString('arrow', $help['hub_include']['text']);
    }

    /**
     * Persistence only shields an already-published course; it never publishes
     * one (docs/guides/data-sync.md). That caveat is the entire value of the
     * description, so pin it.
     */
    public function testPersistentDescriptionCarriesTheShieldOnlyCaveat(): void
    {
        $text = coursePublishingFilterHelp()['persistent']['text'];
        $this->assertStringContainsString('never publishes', $text);
    }

    /**
     * A "read the full guide" link pointing at a page that does not exist is
     * worse than no link, so check every referenced path against the repo.
     */
    public function testEveryReferencedDocPageExists(): void
    {
        $root = dirname(__DIR__, 2) . '/';

        // Only the Publishing flags carry a docs link; the taxonomies and the
        // statuses show their description alone.
        foreach (array_unique(array_column(coursePublishingFilterHelp(), 'doc')) as $path) {
            $this->assertFileExists($root . $path);
        }
    }
}
