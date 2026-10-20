<?php

/**
 * Shared ministry directory (#547).
 *
 * Acronyms are the source's natural key; local IDs remain stable across syncs.
 * Keep the feed adapter separate from persistence so a future API can replace it.
 */

const MINISTRY_FEED_URL = 'https://raw.githubusercontent.com/bcgov/ministry-org-names/refs/heads/main/ministry-names.json';

/**
 * Fetch the public feed with bounded connection/read time and verified HTTPS.
 * No credentials are required. Failed responses must never reach persistence.
 */
function fetchMinistryJson(): string
{
    $curl = curl_init(MINISTRY_FEED_URL);
    if ($curl === false) {
        throw new RuntimeException('Could not initialize the ministry feed request.');
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'LSApp ministry sync',
    ]);

    try {
        $body = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if (!is_string($body)) {
            throw new RuntimeException('Ministry feed request failed: ' . curl_error($curl));
        }
        if ($status !== 200) {
            throw new RuntimeException("Ministry feed returned HTTP {$status}; expected 200.");
        }
        return $body;
    } finally {
        curl_close($curl);
    }
}

/**
 * Validate the entire snapshot before any database writes.
 *
 * Reject empty feeds and duplicate keys rather than accidentally deactivating
 * every ministry or accepting an ambiguous snapshot.
 *
 * @return list<array{acronym: string, name: string, sector: string}>
 */
function parseMinistryJson(string $json): array
{
    $document = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    if (
        !is_object($document)
        || !isset($document->ministries)
        || !is_array($document->ministries)
        || $document->ministries === []
    ) {
        throw new UnexpectedValueException('Ministry feed must contain a non-empty ministries array.');
    }

    $ministries = [];
    $seen = [];
    foreach ($document->ministries as $index => $row) {
        foreach (['acronym', 'name', 'sector'] as $field) {
            if (!is_object($row) || !isset($row->$field) || !is_string($row->$field) || trim($row->$field) === '') {
                throw new UnexpectedValueException("Ministry at index {$index} has an invalid {$field}.");
            }
        }

        $acronym = strtoupper(trim($row->acronym));
        if (!preg_match('/^[A-Z][A-Z0-9]*$/D', $acronym)) {
            throw new UnexpectedValueException("Ministry at index {$index} has an invalid acronym.");
        }
        if (isset($seen[$acronym])) {
            throw new UnexpectedValueException("Duplicate ministry acronym: {$acronym}.");
        }
        $seen[$acronym] = true;
        $ministries[] = [
            'acronym' => $acronym,
            'name' => trim($row->name),
            'sector' => trim($row->sector),
        ];
    }

    return $ministries;
}

/**
 * Apply one complete feed snapshot atomically. Removed ministries are retained
 * as inactive so existing references can still resolve them.
 *
 * Dry runs return the proposed counts without writing rows or audit events.
 *
 * @return array{added: int, updated: int, deactivated: int, unchanged: int}
 */
function syncMinistries(PDO $db, string $json, bool $dryRun = false): array
{
    $ministries = parseMinistryJson($json);
    $counts = ['added' => 0, 'updated' => 0, 'deactivated' => 0, 'unchanged' => 0];

    $db->beginTransaction();
    try {
        $existing = [];
        $rows = $db->query('SELECT * FROM ministries')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $existing[strtoupper($row['acronym'])] = $row;
        }

        $insert = $db->prepare('INSERT INTO ministries (acronym, name, sector) VALUES (?, ?, ?)');
        $update = $db->prepare("
            UPDATE ministries
            SET name = ?, sector = ?, is_active = 1, updated_at = datetime('now', 'localtime')
            WHERE id = ?
        ");
        $deactivate = $db->prepare("
            UPDATE ministries SET is_active = 0, updated_at = datetime('now', 'localtime') WHERE id = ?
        ");

        foreach ($ministries as $ministry) {
            $old = $existing[$ministry['acronym']] ?? null;
            if ($old === null) {
                $counts['added']++;
                if (!$dryRun) {
                    $insert->execute([$ministry['acronym'], $ministry['name'], $ministry['sector']]);
                }
            } elseif ($old['name'] !== $ministry['name'] || $old['sector'] !== $ministry['sector'] || !(int)$old['is_active']) {
                $counts['updated']++;
                if (!$dryRun) {
                    $update->execute([$ministry['name'], $ministry['sector'], $old['id']]);
                }
            } else {
                $counts['unchanged']++;
            }
            unset($existing[$ministry['acronym']]);
        }

        foreach ($existing as $old) {
            if ((int)$old['is_active'] === 1) {
                $counts['deactivated']++;
                if (!$dryRun) {
                    $deactivate->execute([$old['id']]);
                }
            }
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return $counts;
}

/**
 * List current ministries for pickers, optionally including historical entries.
 *
 * @return list<array<string, mixed>>
 */
function getMinistries(PDO $db, bool $includeInactive = false): array
{
    $stmt = $db->prepare('SELECT * FROM ministries WHERE is_active = 1 OR ? = 1 ORDER BY name COLLATE NOCASE');
    $stmt->bindValue(1, (int)$includeInactive, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Resolve an acronym, including inactive ministries for historical references.
 *
 * @return array<string, mixed>|null
 */
function getMinistryByAcronym(PDO $db, string $acronym): ?array
{
    $stmt = $db->prepare('SELECT * FROM ministries WHERE acronym = ?');
    $stmt->execute([strtoupper(trim($acronym))]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}
