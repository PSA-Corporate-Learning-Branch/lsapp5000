<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/delete_registry.php';

/**
 * Pins the delete registry the way DashboardWidgetsTest pins the widget list:
 * the key list is asserted verbatim so adding a super-deletable entity is a
 * deliberate act that forces a test update (and a fresh look at the harness).
 */
class DeleteRegistryTest extends TestCase
{
    public function testRegistryCoversExactlyTheKnownDeletableTypes(): void
    {
        // Update this list ONLY when you have added the entity's handlers to
        // delete_service.php and proven the teardown. Phase 0 = the canary only.
        $this->assertSame(
            ['course_change_request', 'class', 'course', 'access_request', 'resource_review', 'venue', 'development_partner'],
            array_keys(deleteRegistry())
        );
    }

    public function testEveryEntryIsWellFormed(): void
    {
        foreach (deleteRegistry() as $type => $entry) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $type, "type key '$type'");

            foreach (['label', 'table', 'pk', 'min_role', 'describe', 'counts',
                      'cascade_children', 'manual_teardown', 'confirm_token',
                      'list_url', 'record_url'] as $key) {
                $this->assertArrayHasKey($key, $entry, "$type missing '$key'");
            }

            // Return URLs are base-relative (the endpoint prepends APP_BASE_PATH);
            // they must not already carry it.
            $this->assertStringStartsWith('/', $entry['list_url'], "$type list_url");
            $this->assertStringStartsWith('/', $entry['record_url'], "$type record_url");

            $this->assertNotSame('', trim((string)$entry['label']), "$type label");
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $entry['table'], "$type table");
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $entry['pk'], "$type pk");
            $this->assertSame(2, $entry['min_role'], "$type is super-only in Phase 0");
            $this->assertIsArray($entry['cascade_children'], "$type cascade_children");
            $this->assertIsArray($entry['manual_teardown'], "$type manual_teardown");
            $this->assertContains($entry['confirm_token'], ['pk'], "$type confirm_token");

            // Handler references are function-name strings (kept pure so this
            // test needs no DB). Optional hooks may be '' meaning "none".
            foreach (['describe', 'counts'] as $req) {
                $this->assertIsString($entry[$req]);
                $this->assertNotSame('', $entry[$req], "$type $req must name a function");
                $this->assertTrue(function_exists($entry[$req]) === false || is_callable($entry[$req]));
            }
            foreach (['pre_collect', 'after_commit'] as $opt) {
                if (($entry[$opt] ?? '') !== '') {
                    $this->assertIsString($entry[$opt]);
                }
            }
        }
    }

    public function testUnknownTypeResolvesToNull(): void
    {
        $this->assertNull(deleteRegistryEntry('not_a_real_type'));
        $this->assertNull(deleteRegistryEntry(''));
        $this->assertIsArray(deleteRegistryEntry('course_change_request'));
    }
}
