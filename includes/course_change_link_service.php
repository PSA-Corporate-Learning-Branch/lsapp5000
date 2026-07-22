<?php

/**
 * Course-change link reconciliation (#294).
 *
 * The change-request edit form pre-fills existing links into the SAME
 * hyperlinks[] fields it uses for new ones, so processLinks() used to
 * "DELETE all + reinsert everything" on every submit — logging a spurious
 * link_added timeline entry (and churning the audit log + resetting created_at)
 * for links nobody touched, even on a no-op submit.
 *
 * diffChangeLinks() reconciles the submitted set against what is stored so only
 * genuine additions and removals are written. It is a pure function (no DB) so
 * it is unit-testable; the caller (processLinks) does the actual INSERT/DELETE
 * and timeline logging from its result.
 */

/**
 * Normalised identity for a change link.
 *
 * Descriptions are stored HTML-encoded, and the pre-filled edit form round-trips
 * them back to the browser-decoded text, so an unchanged link can arrive looking
 * different from its stored row. Decoding entities on both sides collapses those
 * representations to the same key, so a re-submitted unchanged link matches and
 * is left alone.
 */
function changeLinkKey(string $url, string $description): string
{
    return trim($url) . "\x1f" . trim(html_entity_decode($description, ENT_QUOTES | ENT_HTML5));
}

/**
 * Diff submitted links against the stored ones.
 *
 * @param list<array{id?: int|string, url: string, description?: string|null}> $existing  Stored rows.
 * @param list<array{url: string, description?: string|null}>                   $submitted Validated submissions (raw description).
 * @return array{
 *     insert: list<array{url: string, description: string}>,
 *     delete: list<array{id: int|string|null, url: string, description: string}>
 * }
 */
function diffChangeLinks(array $existing, array $submitted): array
{
    $existingByKey = [];
    foreach ($existing as $row) {
        $key = changeLinkKey((string)$row['url'], (string)($row['description'] ?? ''));
        // First occurrence wins so genuine duplicate rows collapse harmlessly.
        if (!array_key_exists($key, $existingByKey)) {
            $existingByKey[$key] = $row;
        }
    }

    $submittedByKey = [];
    foreach ($submitted as $link) {
        $key = changeLinkKey((string)$link['url'], (string)($link['description'] ?? ''));
        $submittedByKey[$key] = [
            'url' => (string)$link['url'],
            'description' => (string)($link['description'] ?? ''),
        ];
    }

    $insert = [];
    foreach ($submittedByKey as $key => $link) {
        if (!array_key_exists($key, $existingByKey)) {
            $insert[] = $link;
        }
    }

    $delete = [];
    foreach ($existingByKey as $key => $row) {
        if (!array_key_exists($key, $submittedByKey)) {
            $delete[] = [
                'id' => $row['id'] ?? null,
                'url' => (string)$row['url'],
                'description' => (string)($row['description'] ?? ''),
            ];
        }
    }

    return ['insert' => $insert, 'delete' => $delete];
}
