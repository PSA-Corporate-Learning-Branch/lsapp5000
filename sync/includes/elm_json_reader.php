<?php

declare(strict_types=1);

/** ELM query contracts, kept independent of the database and HTTP request. */
function elmJsonFieldMap(string $query): array
{
    return match ($query) {
        'GBC_LEARNINGHUB_SYNC2' => [
            'Course Code' => 'A.LM_CRSE_CODE', 'Course Name' => 'A.LM_CS_LONG_NM',
            'Course Description' => 'A.LM_CS_DESCR', 'Delivery Method' => 'F.LM_DM_LONG_NM',
            'Category' => 'C.LM_CS_LONG_NM', 'Learner Group' => 'I.LM_LRNR_GRP_DESCR',
            'Available Classes' => 'EXPR8_8', 'Link to ELM Search' => 'EXPR10_10',
            'Course Last Modified' => 'A.LM_ROW_MAINT_DTTM', 'Course Owner Org' => 'EXPR14_14',
            'Course ID' => 'A.LM_CI_ID', 'Short Name' => 'C.LM_CS_SHRT_NM',
        ],
        'GBC_ATWORK_CATALOG_KEYWORDS' => [
            'Course Code' => 'A.LM_CRSE_CODE', 'Keyword' => 'N.LM_KWRD',
            'Keyword Type ID' => 'N.LM_KWRD_TYPE_ID',
        ],
        // Preserve the existing enrolment service's 17-column input contract.
        'GBC_CURRENT_COURSE_INFO' => [
            'LM_CS_LONG_NM', 'LM_ACT_CD', 'LM_START_DT', 'LM_END_DT', 'LM_DM_LONG_NM',
            'LM_FCLTY', 'LM_ACT_STATUS', 'LM_MIN_ENRLMT', 'LM_MAX_ENRLMT', 'LM_STTS',
            'LM_RSRV_SEAT_MAX', 'EXPR12_12', 'LM_LST_ENRL_DT', 'LM_LST_DROP_DT',
            'LM_RMNDR_DT', 'LM_WTLST_ENRL_DT', 'CITY',
        ],
        default => throw new InvalidArgumentException("Unknown ELM query: $query"),
    };
}

/** Validate before returning any records to the reconciliation services. */
function readElmJsonExport(string $path, string $query, bool $allowEmpty = false): array
{
    $map = elmJsonFieldMap($query);
    $text = file_get_contents($path);
    if ($text === false) {
        throw new RuntimeException("Could not read $query JSON export.");
    }
    $document = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $text), false, 512, JSON_THROW_ON_ERROR);
    $result = $document->data->query ?? null;
    if (!is_object($document) || ($document->status ?? null) !== 'success' || !is_object($result)) {
        throw new RuntimeException("$query: expected a successful ELM query response.");
    }
    if (($result->{'queryname='} ?? null) !== $query) {
        throw new RuntimeException("$query: the uploaded file belongs to a different query.");
    }
    if (!isset($result->rows) || !is_array($result->rows) || !isset($result->numrows)
        || !is_int($result->numrows) || $result->numrows !== count($result->rows)) {
        throw new RuntimeException("$query: reported row count does not match the rows array.");
    }
    if ($result->numrows >= 20000) {
        throw new RuntimeException("$query: export reached the 20,000-row limit; completeness must be verified before syncing.");
    }
    if ($result->numrows === 0 && !$allowEmpty) {
        throw new RuntimeException("$query: empty export. Confirm this is intentional before allowing an empty feed.");
    }
    $numeric = ['EXPR8_8', 'N.LM_KWRD_TYPE_ID', 'LM_MIN_ENRLMT', 'LM_MAX_ENRLMT', 'LM_RSRV_SEAT_MAX', 'EXPR12_12'];
    $rows = [];
    foreach ($result->rows as $index => $source) {
        if (!is_object($source)) {
            throw new RuntimeException("$query: row " . ($index + 1) . ' is not an object.');
        }
        $row = [];
        foreach ($map as $target => $field) {
            if (!property_exists($source, $field)) {
                throw new RuntimeException("$query: row " . ($index + 1) . " is missing $field.");
            }
            $value = $source->{$field};
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                throw new RuntimeException("$query: invalid value for $field in row " . ($index + 1) . '.');
            }
            if (in_array($field, $numeric, true) && (!is_numeric($value) || (float)$value < 0 || (float)$value != (int)$value)) {
                throw new RuntimeException("$query: $field must be a non-negative whole number.");
            }
            $row[$target] = (string)$value;
        }
        $identity = $query === 'GBC_CURRENT_COURSE_INFO' ? $row[1] : $row['Course Code'];
        if (trim($identity) === '') {
            throw new RuntimeException("$query: row " . ($index + 1) . ' has no course/offering code.');
        }
        $rows[] = $row;
    }
    return $rows;
}

/** Write on the same filesystem, then promote the complete file atomically. */
function writeElmJsonFile(string $path, array $data): void
{
    $body = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $temporary = tempnam(dirname($path), '.elm-');
    if ($temporary === false) {
        throw new RuntimeException('Could not create temporary JSON file.');
    }
    try {
        if (file_put_contents($temporary, $body . "\n") === false || !rename($temporary, $path)) {
            throw new RuntimeException("Could not save $path.");
        }
    } finally {
        if (file_exists($temporary)) {
            unlink($temporary);
        }
    }
}

function elmIntermediateFields(): array
{
    return ['Course Code', 'Course Name', 'Course Description', 'Delivery Method', 'Category', 'Learner Group',
        'Available Classes', 'Link to ELM Search', 'Course Last Modified', 'Course Owner Org', 'Course ID',
        'Keywords', 'Group', 'Audience', 'Topic'];
}

function readElmIntermediate(string $path, bool $allowEmpty = false): array
{
    $text = file_get_contents($path);
    if ($text === false) {
        throw new RuntimeException('Intermediate JSON not found. Run Stage 1 first.');
    }
    $document = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
    if (!is_object($document) || ($document->format ?? null) !== 'lsapp-elm-courses-v1'
        || !isset($document->rows) || !is_array($document->rows)
        || ($document->numrows ?? null) !== count($document->rows)) {
        throw new RuntimeException('Invalid intermediate course JSON.');
    }
    if (!$allowEmpty && count($document->rows) === 0) {
        throw new RuntimeException('Intermediate feed is empty; confirm before reconciling all courses as absent.');
    }
    $rows = [];
    foreach ($document->rows as $source) {
        if (!is_object($source)) {
            throw new RuntimeException('Invalid intermediate course row.');
        }
        $row = get_object_vars($source);
        foreach (elmIntermediateFields() as $field) {
            if (!array_key_exists($field, $row) || !is_string($row[$field])) {
                throw new RuntimeException("Invalid intermediate course field: $field.");
            }
        }
        if (trim($row['Course Code']) === '') {
            throw new RuntimeException('Intermediate row has no course code.');
        }
        $rows[] = $row;
    }
    return $rows;
}

/** Catalog and keywords are promoted as one immutable batch, never a mixed pair. */
function elmCatalogPaths(string $directory): array
{
    $manifest = $directory . 'catalog_batch.json';
    if (!file_exists($manifest)) {
        return [$directory . 'GBC_LEARNINGHUB_SYNC2.json', $directory . 'GBC_ATWORK_CATALOG_KEYWORDS.json'];
    }
    $batch = json_decode((string)file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR)['batch'] ?? '';
    if (!is_string($batch) || !preg_match('/^[a-f0-9]{24}$/D', $batch)) {
        throw new RuntimeException('Invalid catalog upload batch.');
    }
    $base = $directory . 'batches/' . $batch . '/';
    return [$base . 'GBC_LEARNINGHUB_SYNC2.json', $base . 'GBC_ATWORK_CATALOG_KEYWORDS.json'];
}

function storeElmCatalogBatch(string $directory, string $catalog, string $keywords): void
{
    // Fully validate both files before changing the active batch pointer.
    readElmJsonExport($catalog, 'GBC_LEARNINGHUB_SYNC2');
    readElmJsonExport($keywords, 'GBC_ATWORK_CATALOG_KEYWORDS');
    $batch = bin2hex(random_bytes(12));
    $base = $directory . 'batches/' . $batch . '/';
    if (!mkdir($base, 0770, true) && !is_dir($base)) {
        throw new RuntimeException('Could not stage catalog upload.');
    }
    if (!copy($catalog, $base . 'GBC_LEARNINGHUB_SYNC2.json') || !copy($keywords, $base . 'GBC_ATWORK_CATALOG_KEYWORDS.json')) {
        throw new RuntimeException('Could not stage both catalog files.');
    }
    writeElmJsonFile($directory . 'catalog_batch.json', ['batch' => $batch]);
}
