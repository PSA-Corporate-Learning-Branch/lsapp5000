<?php

declare(strict_types=1);

/**
 * Sync warning collector.
 *
 * Stage 1 (process.php) accumulates warnings into an in-memory store, then
 * writes a sidecar JSON file alongside the intermediate CSV. Stage 2
 * (elm-course-sync.php) reads the sidecar and appends warnings to its run log.
 *
 * Warnings are deduplicated by (category, key) so repeated drops of the same
 * value collapse into a single entry with an occurrence count. The detail
 * field is recorded once per unique key (first non-null wins).
 */

if (!function_exists('syncWarningsStore')) {

    function &syncWarningsStore(): array
    {
        static $store = [];
        return $store;
    }

    function syncWarningsReset(): void
    {
        $store = &syncWarningsStore();
        $store = [];
    }

    function recordSyncWarning(string $category, string $key, ?string $detail = null): void
    {
        $store = &syncWarningsStore();
        if (!isset($store[$category])) {
            $store[$category] = [];
        }
        if (!isset($store[$category][$key])) {
            $store[$category][$key] = ['count' => 0, 'detail' => $detail];
        }
        $store[$category][$key]['count']++;
        if ($detail !== null && $store[$category][$key]['detail'] === null) {
            $store[$category][$key]['detail'] = $detail;
        }
    }

    function getSyncWarnings(): array
    {
        return syncWarningsStore();
    }

    function writeSyncWarningsFile(string $path): bool
    {
        $payload = [
            'generated_at' => date('Y-m-d H:i:s'),
            'warnings'     => syncWarningsStore(),
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        return file_put_contents($path, $json) !== false;
    }

    function readSyncWarningsFile(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['warnings']) || !is_array($data['warnings'])) {
            return [];
        }
        return $data['warnings'];
    }

    function formatSyncWarningsSummary(array $warnings): string
    {
        if (empty($warnings)) {
            return "No warnings recorded.\n";
        }
        $out = '';
        foreach ($warnings as $category => $bucket) {
            $totalDistinct = count($bucket);
            $totalOcc = array_sum(array_column($bucket, 'count'));
            $out .= "  • {$category}: {$totalDistinct} distinct value(s), {$totalOcc} occurrence(s)\n";
            foreach ($bucket as $key => $entry) {
                $detail = !empty($entry['detail']) ? " — {$entry['detail']}" : '';
                $out .= "      - \"{$key}\" ×{$entry['count']}{$detail}\n";
            }
        }
        return $out;
    }
}
