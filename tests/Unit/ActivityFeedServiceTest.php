<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Unit tests for the activity feed (audit log → social-style posts).
 *
 * The feed is a read model over audit_log. Three things must hold:
 *
 *  1. It is an ALLOWLIST. audit_log records leave entries, people-record
 *     edits, settings and saved queries; the feed is visible to every
 *     authenticated user, so a table only appears once it is deliberately
 *     registered. The privacy tests here are the reason the registry exists.
 *  2. Noise is dropped, not summarised: no-op updates (the login stamp alone is
 *     ~20% of the log), bookkeeping-only diffs, read/export access events.
 *  3. Grouping is deterministic and append-stable, so a post's id survives new
 *     rows arriving — RSS guids (phase 2) depend on it.
 */
class ActivityFeedServiceTest extends TestCase
{
    private const NOW = '2026-11-24 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/activity_feed_service.php';
    }

    /**
     * Build an audit_log-shaped row.
     *
     * @param array<string, mixed>|null $changes
     * @param array<string, mixed>|null $context
     * @return array<string, mixed>
     */
    private function row(
        int $id,
        string $at,
        string $actor,
        string $entityType,
        string $action,
        string $entityId,
        ?array $changes = null,
        ?array $context = null,
        ?string $eventType = null
    ): array {
        return [
            'id' => $id,
            'created_at' => $at,
            'actor' => $actor,
            'entity_type' => $entityType,
            'action' => $action,
            'entity_id' => $entityId,
            'event_type' => $eventType ?? ($entityType . '.' . $action . 'd'),
            'changes_json' => $changes === null ? null : json_encode($changes),
            'context_json' => $context === null ? null : json_encode($context),
        ];
    }

    /**
     * Prepare + group in one go, for the pure grouping tests.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $humans
     * @return list<array<string, mixed>>
     */
    private function posts(array $rows, array $humans = ['lmgood', 'mstayber', 'sflynn', 'lreimer']): array
    {
        return activityGroupRows(activityPrepareRows($rows, array_fill_keys($humans, true)));
    }

    // ---------------- Allowlist / privacy ----------------

    public function testRegistryNeverAdmitsSensitiveTables(): void
    {
        $registry = activityEntityRegistry();
        foreach (
            [
                'leave_entries',        // team sees only OOO — never the leave itself
                'app_settings',
                'saved_queries',
                'api_tokens',
                'calendar_tokens',
                'access_requests',
                'email_templates',
                'notification_digest_items',
                'partner_contacts',
                'courses_changes_timeline', // derivative of courses_changes; pure duplication
                'page_feedback_comment_mentions',
            ] as $table
        ) {
            $this->assertArrayNotHasKey($table, $registry, "'$table' must never reach the activity feed");
        }
    }

    public function testPeopleRecordEditsNeverAppearOnlyNewPeople(): void
    {
        $registry = activityEntityRegistry();
        $this->assertSame(['insert'], $registry['people']['actions'], 'people: only "added to the directory" is feed-worthy');

        $title = $this->row(1, '2026-11-24 09:00:00', 'cli', 'people', 'update', 'jdoe', ['title' => ['old' => 'A', 'new' => 'B']]);
        $this->assertFalse(activityRowIsFeedWorthy($title));
    }

    public function testLeaveEntriesAreDroppedEvenWithRealChanges(): void
    {
        $leave = $this->row(1, '2026-11-24 09:00:00', 'lmgood', 'leave_entries', 'insert', '5', null, ['person_id' => 1]);
        $this->assertFalse(activityRowIsFeedWorthy($leave));
        $this->assertSame([], $this->posts([$leave]));
    }

    public function testEveryRegisteredKindIsDescribed(): void
    {
        $kinds = activitySubjectKinds();
        foreach (activityEntityRegistry() as $table => $def) {
            $this->assertArrayHasKey($def['kind'], $kinds, "'$table' maps to undescribed kind '{$def['kind']}'");
        }
    }

    // ---------------- Noise ----------------

    public function testLoginStampWithNoDiffIsDropped(): void
    {
        // includes/auth.php stamps people.last_accessed_at on login; the trigger's
        // diff ignores that column, so the row lands with changes_json NULL.
        $stamp = $this->row(1, '2026-11-24 09:00:00', 'sflynn', 'courses', 'update', 'C1');
        $this->assertFalse(activityRowIsFeedWorthy($stamp));
    }

    public function testBookkeepingOnlyDiffIsDropped(): void
    {
        $row = $this->row(1, '2026-11-24 09:00:00', 'mstayber', 'courses_changes', 'update', 'CHG1', [
            'date_modified' => ['old' => 1, 'new' => 2],
        ]);
        $this->assertFalse(activityRowIsFeedWorthy($row));
    }

    public function testBookkeepingFieldsAreStrippedButRealChangesKept(): void
    {
        $changes = activityMeaningfulChanges(json_encode([
            'modified' => ['old' => 'a', 'new' => 'b'],
            'status' => ['old' => 'Pending', 'new' => 'Active'],
        ]));
        $this->assertSame(['status'], array_keys($changes));
    }

    public function testAccessEventsAreDropped(): void
    {
        $download = $this->row(1, '2026-11-24 09:00:00', 'sflynn', 'courses_changes_files', 'download', 'x.msg', null, ['changeid' => 'CHG1'], 'access');
        $this->assertFalse(activityRowIsFeedWorthy($download));
    }

    public function testUnregisteredCustomActionsAreDropped(): void
    {
        $rename = $this->row(1, '2026-11-24 09:00:00', 'ahaggett', 'people', 'rename_idir', '166', null, ['from' => 'a']);
        $this->assertFalse(activityRowIsFeedWorthy($rename));
    }

    // ---------------- Roots ----------------

    public function testClassSessionsCollapseToTheirBaseId(): void
    {
        $root = activityRootOf($this->row(1, self::NOW, 'lmgood', 'classes', 'insert', '20261123140225-3'));
        $this->assertSame(['kind' => 'class', 'id' => '20261123140225'], $root);

        $facilitator = activityRootOf($this->row(2, self::NOW, 'lmgood', 'classes_people', 'insert', '20261123140225-3:112'));
        $this->assertSame(['kind' => 'class', 'id' => '20261123140225'], $facilitator);
    }

    public function testNonNumericClassSuffixIsNotASession(): void
    {
        // Real ids include legacy un-suffixed ones and at least one hex suffix.
        $this->assertSame('20261119130836-e14b', activityClassBaseId('20261119130836-e14b'));
        $this->assertSame('20210326100031', activityClassBaseId('20210326100031'));
    }

    public function testOnlyATimestampIdHasSessions(): void
    {
        // Sessions are `<14-digit timestamp>-<n>`. An id in any other shape,
        // like the accessibility seed's CLS-013, is one class: reading its
        // number as a session merged every CLS-0NN into one class called CLS.
        $this->assertSame('20240425111615', activityClassBaseId('20240425111615-6'));
        $this->assertSame('CLS-013', activityClassBaseId('CLS-013'));
        $this->assertSame('CLS-020', activityClassBaseId('CLS-020'));
    }

    public function testChildInsertFindsItsParentInTheSnapshot(): void
    {
        $comment = $this->row(1, self::NOW, 'mstayber', 'courses_changes_comments', 'insert', '3870', null, ['id' => 3870, 'changeid' => 'CHG1']);
        $this->assertSame(['kind' => 'change', 'id' => 'CHG1'], activityRootOf($comment));
    }

    public function testCompositeIdsYieldTheirParent(): void
    {
        $team = activityRootOf($this->row(1, self::NOW, 'sflynn', 'courses_people', 'update', '88:44', ['role' => ['old' => 'a', 'new' => 'b']]));
        $this->assertSame(['kind' => 'course', 'id' => '88'], $team);

        $fn = activityRootOf($this->row(2, self::NOW, 'sflynn', 'functions_documentation', 'insert', '26:docs/guides/x.md'));
        $this->assertSame(['kind' => 'doc', 'id' => 'docs/guides/x.md'], $fn);
    }

    public function testChildUpdateWithoutSnapshotAsksForALookup(): void
    {
        // Update triggers store only the diff, so the parent is not in the row.
        $sr = $this->row(1, self::NOW, 'mstayber', 'classes_changes', 'update', '20261123-121232', ['status' => ['old' => 'Pending', 'new' => 'Completed']]);
        $this->assertSame(
            ['kind' => 'class', 'lookup' => ['table' => 'classes_changes', 'pk' => 'id', 'column' => 'class_id', 'id' => '20261123-121232']],
            activityRootOf($sr)
        );
    }

    // ---------------- Grouping ----------------

    public function testSystemBurstCollapsesIntoOnePost(): void
    {
        $rows = [];
        for ($i = 0; $i < 47; $i++) {
            $rows[] = $this->row(100 + $i, '2026-11-24 08:27:25', 'elm-enrolment-sync', 'classes', 'update', 'C' . $i . '-0', [
                'enrolled' => ['old' => 1, 'new' => 2],
            ]);
        }
        $posts = $this->posts($rows);

        $this->assertCount(1, $posts);
        $this->assertFalse($posts[0]['human']);
        $this->assertCount(47, $posts[0]['subjects']);
        $this->assertSame('enrolment', activityPostVerb($posts[0])['verb']);
    }

    public function testSystemBurstsSeparatedByAGapAreSeparatePosts(): void
    {
        $posts = $this->posts([
            $this->row(1, '2026-11-23 08:23:00', 'elm-enrolment-sync', 'classes', 'update', 'A-0', ['enrolled' => ['old' => 1, 'new' => 2]]),
            $this->row(2, '2026-11-24 08:27:00', 'elm-enrolment-sync', 'classes', 'update', 'A-0', ['enrolled' => ['old' => 2, 'new' => 3]]),
        ]);
        $this->assertCount(2, $posts);
    }

    public function testHumanSessionMergesSubjectsOfTheSameKind(): void
    {
        // Shape of a real burst: three 4-session classes scheduled with a facilitator each.
        $rows = [];
        $id = 1;
        foreach (['20261123135422', '20261123135915', '20261123140225'] as $n => $base) {
            $at = sprintf('2026-11-23 14:%02d:00', 54 + $n * 4);
            for ($s = 0; $s < 4; $s++) {
                $rows[] = $this->row($id++, $at, 'lmgood', 'classes', 'insert', "$base-$s", null, ['class_id' => "$base-$s"]);
                $rows[] = $this->row($id++, $at, 'lmgood', 'classes_people', 'insert', "$base-$s:112", null, ['class_id' => "$base-$s"]);
            }
        }
        $posts = $this->posts($rows);

        $this->assertCount(1, $posts);
        $this->assertSame('lmgood', $posts[0]['actor_key']);
        $this->assertSame(['20261123135422', '20261123135915', '20261123140225'], array_column($posts[0]['subjects'], 'id'));
        $this->assertSame('created', activityPostVerb($posts[0])['verb']);
    }

    public function testDifferentKindsInOneSessionAreSeparatePosts(): void
    {
        $posts = $this->posts([
            $this->row(1, '2026-11-23 15:04:47', 'mstayber', 'courses_changes', 'insert', 'CHG1', null, ['changeid' => 'CHG1']),
            $this->row(2, '2026-11-23 15:15:38', 'mstayber', 'classes', 'update', 'X-0', ['status' => ['old' => 'Pending', 'new' => 'Active']]),
        ]);
        $this->assertSame(['class', 'change'], array_column($posts, 'kind'));
    }

    public function testHumanSessionGapSplitsPosts(): void
    {
        $posts = $this->posts([
            $this->row(1, '2026-11-23 09:00:00', 'sflynn', 'courses', 'update', 'C1', ['course_name' => ['old' => 'a', 'new' => 'b']]),
            $this->row(2, '2026-11-23 09:31:00', 'sflynn', 'courses', 'update', 'C1', ['course_name' => ['old' => 'b', 'new' => 'c']]),
        ]);
        $this->assertCount(2, $posts);
    }

    public function testActorMatchingIsCaseInsensitive(): void
    {
        // Both spellings exist in the real log.
        $posts = $this->posts([
            $this->row(1, '2026-11-23 09:00:00', 'LREIMER', 'courses', 'update', 'C1', ['course_name' => ['old' => 'a', 'new' => 'b']]),
            $this->row(2, '2026-11-23 09:05:00', 'lreimer', 'courses', 'update', 'C1', ['course_name' => ['old' => 'b', 'new' => 'c']]),
        ]);
        $this->assertCount(1, $posts);
        $this->assertTrue($posts[0]['human']);
    }

    public function testPostIdIsStableWhenLaterRowsArrive(): void
    {
        $rows = [];
        for ($i = 0; $i < 5; $i++) {
            $rows[] = $this->row(10 + $i, '2026-11-24 08:27:2' . $i, 'elm-enrolment-sync', 'classes', 'update', "C$i-0", ['enrolled' => ['old' => 1, 'new' => 2]]);
        }
        $early = $this->posts(array_slice($rows, 0, 2));
        $late = $this->posts($rows);

        $this->assertSame($early[0]['id'], $late[0]['id']);
    }

    public function testPostsAreMostRecentFirst(): void
    {
        $posts = $this->posts([
            $this->row(1, '2026-11-20 09:00:00', 'sflynn', 'courses', 'update', 'C1', ['course_name' => ['old' => 'a', 'new' => 'b']]),
            $this->row(2, '2026-11-23 09:00:00', 'mstayber', 'courses', 'update', 'C2', ['course_name' => ['old' => 'a', 'new' => 'b']]),
        ]);
        $this->assertSame(['mstayber', 'sflynn'], array_column($posts, 'actor_key'));
    }

    // ---------------- Verbs and phrasing ----------------

    public function testVerbPrioritisesCreationOverEverythingElse(): void
    {
        $posts = $this->posts([
            $this->row(1, '2026-11-23 15:04:47', 'mstayber', 'courses_changes', 'insert', 'CHG1', null, ['changeid' => 'CHG1']),
            $this->row(2, '2026-11-23 15:04:47', 'mstayber', 'courses_changes_comments', 'insert', '9', null, ['changeid' => 'CHG1']),
            $this->row(3, '2026-11-23 15:05:39', 'mstayber', 'courses_changes', 'update', 'CHG1', ['progress' => ['old' => 'Not Started', 'new' => 'Ready to Publish']]),
        ]);
        $this->assertSame('created', activityPostVerb($posts[0])['verb']);
        $this->assertSame('opened', activityVerbPhrase('created', 'change', null, 1)['before']);
    }

    public function testProgressPhraseCarriesTheNewValue(): void
    {
        $posts = $this->posts([
            $this->row(1, '2026-11-23 15:05:39', 'mstayber', 'courses_changes', 'update', 'CHG1', ['progress' => ['old' => 'Not Started', 'new' => 'In Review']]),
        ]);
        $verb = activityPostVerb($posts[0]);
        $this->assertSame(['verb' => 'progress', 'value' => 'In Review'], $verb);
        $this->assertSame(['before' => 'moved', 'after' => 'to In Review'], activityVerbPhrase('progress', 'change', 'In Review', 1));
    }

    public function testCancellingAClassIsCalledOut(): void
    {
        $posts = $this->posts([
            $this->row(1, '2026-11-23 10:00:00', 'sflynn', 'classes', 'update', 'X-0', ['status' => ['old' => 'Active', 'new' => 'Cancelled']]),
        ]);
        $this->assertSame('cancelled', activityPostVerb($posts[0])['verb']);
    }

    public function testCommentOnlyPostIsCommentedOn(): void
    {
        $posts = $this->posts([
            $this->row(1, '2026-11-23 10:00:00', 'sflynn', 'page_feedback_comments', 'insert', '99', null, ['thread_id' => 12]),
        ]);
        $this->assertSame('commented', activityPostVerb($posts[0])['verb']);
        $this->assertSame('commented on', activityVerbPhrase('commented', 'thread', null, 1)['before']);
    }

    /**
     * Four course link tables (hosting platforms, technologies, learning
     * outcomes, related courses) log under entity_type 'courses' with the
     * course's id; only event_type names the table. They are edits to the
     * course, never its creation or deletion.
     */
    public function testCourseLinkTableRowsAreEditsNotCreationOrDeletion(): void
    {
        $technology = ['course_id' => 'C1', 'course_technology_id' => 8];
        $related = ['course_id' => 'C1', 'related_course_id' => 'C2', 'relationship_type_id' => 1];
        $added = activityDescribeRow($this->row(1, self::NOW, 'sflynn', 'courses', 'insert', 'C1', null, $technology, 'courses_course_technologies.inserted'));
        $removed = activityDescribeRow($this->row(2, self::NOW, 'sflynn', 'courses', 'delete', 'C1', null, $related, 'courses_related_courses.deleted'));
        $this->assertSame(['verb' => 'updated', 'value' => null, 'label' => 'Added a technology'], $added);
        $this->assertSame(['verb' => 'updated', 'value' => null, 'label' => 'Unlinked a related course'], $removed);

        // The course's own insert and delete keep their meaning.
        $this->assertSame('created', activityDescribeRow($this->row(3, self::NOW, 'sflynn', 'courses', 'insert', 'C1', null, ['course_id' => 'C1']))['verb']);
        $this->assertSame('deleted', activityDescribeRow($this->row(4, self::NOW, 'sflynn', 'courses', 'delete', 'C1', null, ['course_id' => 'C1']))['verb']);
    }

    /**
     * Saving the course form deletes and re-inserts the course's hosting
     * platform, and saving a class re-inserts its facilitators, even when
     * nothing changed. Such a pair cancels out; a save with nothing else in it
     * is not activity.
     */
    public function testResavedRowsCancelOut(): void
    {
        $platform = ['course_id' => 'C1', 'hosting_platform_id' => 4];
        $posts = $this->posts([
            $this->row(1, '2026-11-19 15:22:10', 'sflynn', 'courses', 'update', 'C1', ['hub_published' => ['old' => 0, 'new' => 1]]),
            $this->row(2, '2026-11-19 15:22:10', 'sflynn', 'courses', 'delete', 'C1', null, $platform, 'courses_hosting_platforms.deleted'),
            $this->row(3, '2026-11-19 15:22:11', 'sflynn', 'courses', 'insert', 'C1', null, $platform, 'courses_hosting_platforms.inserted'),
            // A re-save with nothing else: the course drops out of the post.
            $this->row(4, '2026-11-19 15:40:00', 'sflynn', 'courses', 'delete', 'C2', null, ['course_id' => 'C2', 'hosting_platform_id' => 4], 'courses_hosting_platforms.deleted'),
            $this->row(5, '2026-11-19 15:40:00', 'sflynn', 'courses', 'insert', 'C2', null, ['course_id' => 'C2', 'hosting_platform_id' => 4], 'courses_hosting_platforms.inserted'),
            // A class save re-inserting the same facilitator.
            $this->row(6, '2026-11-19 15:45:00', 'sflynn', 'classes_people', 'delete', 'X-0:112', null, ['class_id' => 'X-0', 'person_id' => 112]),
            $this->row(7, '2026-11-19 15:45:00', 'sflynn', 'classes_people', 'insert', 'X-0:112', null, ['class_id' => 'X-0', 'person_id' => 112]),
        ]);

        $this->assertCount(1, $posts);
        $this->assertSame('course', $posts[0]['kind']);
        $this->assertSame(['C1'], array_column($posts[0]['subjects'], 'id'));
        $this->assertCount(1, $posts[0]['subjects'][0]['rows']);
    }

    public function testARealLinkChangeIsKept(): void
    {
        $posts = $this->posts([
            // Platform 4 replaced by 5: different snapshots, so no cancelling.
            $this->row(1, '2026-11-19 15:22:10', 'sflynn', 'courses', 'delete', 'C1', null, ['course_id' => 'C1', 'hosting_platform_id' => 4], 'courses_hosting_platforms.deleted'),
            $this->row(2, '2026-11-19 15:22:10', 'sflynn', 'courses', 'insert', 'C1', null, ['course_id' => 'C1', 'hosting_platform_id' => 5], 'courses_hosting_platforms.inserted'),
            // Removed, then re-added an hour later: two real events.
            $this->row(3, '2026-11-19 15:30:00', 'sflynn', 'classes_people', 'delete', 'X-0:112', null, ['class_id' => 'X-0', 'person_id' => 112]),
            $this->row(4, '2026-11-19 16:30:00', 'sflynn', 'classes_people', 'insert', 'X-0:112', null, ['class_id' => 'X-0', 'person_id' => 112]),
        ]);

        $ids = [];
        foreach ($posts as $post) {
            foreach ($post['subjects'] as $subject) {
                foreach ($subject['rows'] as $row) {
                    $ids[] = (int)$row['id'];
                }
            }
        }
        sort($ids);
        $this->assertSame([1, 2, 3, 4], $ids);
    }

    public function testRowLabelsDescribeFieldChangesWithoutLongText(): void
    {
        $label = activityDescribeRow($this->row(1, self::NOW, 'sflynn', 'classes', 'update', 'X-0', [
            'status' => ['old' => 'Pending', 'new' => 'Active'],
            'request_notes' => ['old' => 'short', 'new' => str_repeat('long text ', 20)],
        ]))['label'];

        $this->assertStringContainsString('Status: Pending → Active', $label);
        $this->assertStringContainsString('Edited request notes', $label);
        $this->assertStringNotContainsString('long text', $label);
    }

    public function testPersonIdFieldsAreShownAsNames(): void
    {
        $label = activityDescribeRow(
            $this->row(1, self::NOW, 'sflynn', 'classes', 'update', 'X-0', ['assigned_person_id' => ['old' => null, 'new' => 73]]),
            [73 => 'Jane Doe']
        )['label'];
        $this->assertSame('Assigned to: — → Jane Doe', $label);
    }

    // ---------------- Actors and time ----------------

    public function testSystemActorLabels(): void
    {
        $this->assertSame('ELM enrolment sync', activityActorLabel('elm-enrolment-sync'));
        $this->assertSame('Data migration: hub include sync default', activityActorLabel('migrate_hub_include_sync_default'));
        $this->assertSame('Command-line task', activityActorLabel('cli'));
    }

    public function testRelativeTime(): void
    {
        $now = (int)strtotime(self::NOW);
        $this->assertSame('just now', activityRelativeTime('2026-11-24 11:59:40', $now));
        $this->assertSame('5 min ago', activityRelativeTime('2026-11-24 11:55:00', $now));
        $this->assertSame('3 h ago', activityRelativeTime('2026-11-24 09:00:00', $now));
        $this->assertSame('yesterday', activityRelativeTime('2026-11-23 09:00:00', $now));
        $this->assertSame('Nov 20', activityRelativeTime('2026-11-20 09:00:00', $now));
    }

    // ---------------- Loader (database) ----------------

    private function seedAudit(array $rows): void
    {
        $this->db->exec('DELETE FROM audit_log'); // fixture loads fire the triggers
        $stmt = $this->db->prepare('
            INSERT INTO audit_log (id, event_type, entity_type, entity_id, action, actor, ip_address, changes_json, context_json, created_at)
            VALUES (:id, :event_type, :entity_type, :entity_id, :action, :actor, \'cli\', :changes_json, :context_json, :created_at)
        ');
        foreach ($rows as $r) {
            $stmt->execute([
                ':id' => $r['id'],
                ':event_type' => $r['event_type'],
                ':entity_type' => $r['entity_type'],
                ':entity_id' => $r['entity_id'],
                ':action' => $r['action'],
                ':actor' => $r['actor'],
                ':changes_json' => $r['changes_json'],
                ':context_json' => $r['context_json'],
                ':created_at' => $r['created_at'],
            ]);
        }
    }

    private function load(array $opts = []): array
    {
        return activityFeedLoad($this->db, $opts + ['now' => (int)strtotime(self::NOW)]);
    }

    public function testLoaderResolvesTitlesLinksAndHumanActors(): void
    {
        $this->loadFixture('basic_data.sql');
        $this->seedAudit([
            $this->row(1, '2026-11-24 09:00:00', 'test001', 'courses', 'update', 'COURSE001', ['status' => ['old' => 'Draft', 'new' => 'Active']]),
        ]);

        $posts = $this->load();
        $this->assertCount(1, $posts);
        $this->assertTrue($posts[0]['human']);
        $this->assertSame('Test User 1', $posts[0]['actor']['label']);
        $this->assertSame('Test Course 1', $posts[0]['subjects'][0]['title']);
        $this->assertStringEndsWith('/course.php?id=COURSE001', $posts[0]['subjects'][0]['url']);
    }

    public function testLoaderResolvesAChildUpdateToItsParentByLookup(): void
    {
        $this->loadFixture('basic_data.sql');
        $this->db->exec("INSERT INTO classes_changes (id, class_id, status) VALUES ('SR1', 'CLASS001', 'Pending')");
        $this->seedAudit([
            $this->row(1, '2026-11-24 09:00:00', 'test001', 'classes_changes', 'update', 'SR1', ['status' => ['old' => 'Pending', 'new' => 'Completed']]),
        ]);

        $posts = $this->load();
        $this->assertCount(1, $posts);
        $this->assertSame('class', $posts[0]['kind']);
        $this->assertSame('CLASS001', $posts[0]['subjects'][0]['id']);
        $this->assertSame('service-completed', $posts[0]['verb']);
    }

    public function testSelfAssignmentReadsAsThemselves(): void
    {
        $this->loadFixture('basic_data.sql');
        $this->seedAudit([
            $this->row(1, '2026-11-24 09:00:00', 'test001', 'classes', 'update', 'CLASS001', ['assigned_person_id' => ['old' => null, 'new' => 1]]),
        ]);

        $posts = $this->load();
        $this->assertSame('assigned', $posts[0]['verb']);
        $this->assertSame(['before' => 'assigned', 'after' => 'to themselves'], $posts[0]['phrase']);
    }

    public function testLoaderDropsAChildWhoseParentCannotBeFound(): void
    {
        $this->loadFixture('basic_data.sql');
        $this->seedAudit([
            $this->row(1, '2026-11-24 09:00:00', 'test001', 'classes_changes', 'update', 'GONE', ['status' => ['old' => 'Pending', 'new' => 'Completed']]),
        ]);
        $this->assertSame([], $this->load());
    }

    public function testLoaderExcludesTeamVisibilityFeedback(): void
    {
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            INSERT INTO page_feedback_threads (id, page_url, page_path, note_body, created_by, visibility)
            VALUES (1, '/a', '/a', 'x', 'test001', 'internal'), (2, '/b', '/b', 'y', 'test001', 'team')
        ");
        $this->seedAudit([
            $this->row(1, '2026-11-24 09:00:00', 'test001', 'page_feedback_comments', 'insert', '10', null, ['thread_id' => 1]),
            $this->row(2, '2026-11-24 09:01:00', 'test001', 'page_feedback_comments', 'insert', '11', null, ['thread_id' => 2]),
        ]);

        $posts = $this->load();
        $this->assertCount(1, $posts);
        $this->assertSame(['1'], array_column($posts[0]['subjects'], 'id'));
    }

    public function testLoaderRespectsTheWindowAndFilters(): void
    {
        $this->loadFixture('basic_data.sql');
        $this->seedAudit([
            $this->row(1, '2026-10-01 09:00:00', 'test001', 'courses', 'update', 'COURSE001', ['course_name' => ['old' => 'a', 'new' => 'b']]),
            $this->row(2, '2026-11-24 08:00:00', 'elm-course-sync', 'courses', 'update', 'COURSE002', ['hub_published' => ['old' => 0, 'new' => 1]]),
            $this->row(3, '2026-11-24 09:00:00', 'test002', 'classes', 'update', 'CLASS001', ['status' => ['old' => 'Active', 'new' => 'Cancelled']]),
        ]);

        $this->assertCount(2, $this->load(), 'the October row is outside the default 14-day window');
        $this->assertCount(3, $this->load(['days' => 90]));
        $this->assertSame(['test002'], array_column($this->load(['include_system' => false]), 'actor_key'));
        $this->assertSame(['elm-course-sync'], array_column($this->load(['actor' => 'ELM-COURSE-SYNC']), 'actor_key'));
        $this->assertSame(['class'], array_column($this->load(['kinds' => ['class']]), 'kind'));
    }

    /**
     * A subject-scoped load (the course page's timeline) reads that one
     * subject's whole history: no time window, every table that rolls up to it,
     * and nothing from any other subject.
     */
    public function testSubjectScopeLoadsOneSubjectsWholeHistory(): void
    {
        $this->loadFixture('basic_data.sql');
        $this->db->exec("INSERT INTO courses_notes (id, course_id, note, created_by_id) VALUES (40, 'COURSE001', 'n', 1), (41, 'COURSE002', 'n', 1)");
        $this->seedAudit([
            // A year old: far outside any feed window.
            $this->row(1, '2025-11-24 09:00:00', 'test001', 'courses', 'update', 'COURSE001', ['status' => ['old' => 'Draft', 'new' => 'Active']]),
            $this->row(2, '2026-11-20 09:00:00', 'test002', 'courses_people', 'insert', 'COURSE001:5', null, ['course_id' => 'COURSE001', 'person_id' => 3, 'role' => 'Developer']),
            $this->row(3, '2026-11-20 09:05:00', 'test002', 'courses', 'insert', 'COURSE001', null, ['course_id' => 'COURSE001', 'course_technology_id' => 8], 'courses_course_technologies.inserted'),
            // A note update carries no snapshot; it is found through courses_notes.
            $this->row(4, '2026-11-21 09:00:00', 'test003', 'courses_notes', 'update', '40', ['note' => ['old' => 'a', 'new' => 'b']]),
            // Other subjects: never included.
            $this->row(5, '2026-11-21 09:00:00', 'test003', 'courses', 'update', 'COURSE002', ['status' => ['old' => 'Draft', 'new' => 'Active']]),
            $this->row(6, '2026-11-21 09:10:00', 'test003', 'courses_notes', 'update', '41', ['note' => ['old' => 'a', 'new' => 'b']]),
            $this->row(7, '2026-11-21 09:20:00', 'test003', 'courses', 'update', 'COURSE0010', ['status' => ['old' => 'Draft', 'new' => 'Active']]),
            $this->row(8, '2026-11-21 09:30:00', 'test003', 'classes', 'update', 'CLASS001', ['status' => ['old' => 'Active', 'new' => 'Cancelled']]),
        ]);

        $posts = $this->load(['subject' => ['kind' => 'course', 'id' => 'COURSE001']]);

        $ids = [];
        foreach ($posts as $post) {
            $this->assertSame(['COURSE001'], array_column($post['subjects'], 'id'));
            $ids[] = $post['id'];
        }
        $this->assertSame(['test003-course-4', 'test002-course-2', 'test001-course-1'], $ids);
    }

    public function testSubjectScopeSqlCoversEveryTableOfTheKind(): void
    {
        [$sql, $params] = activitySubjectScopeSql('course', 'C1');
        foreach (['courses', 'courses_people', 'courses_notes', 'courses_links'] as $table) {
            $this->assertContains($table, $params);
        }
        $this->assertStringNotContainsString('C1', $sql, 'the id is bound, never interpolated');
        $this->assertSame(['', []], activitySubjectScopeSql('nonsense', 'C1'));
    }
}
