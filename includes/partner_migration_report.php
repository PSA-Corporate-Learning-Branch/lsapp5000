<?php

/** Persistent ELM handoff for partner migrations, stored in the audit log. */

require_once __DIR__ . '/helpers.php';

/**
 * @param array<string, mixed> $plan
 * @return array<string, mixed>
 */
function partnerMigrationChecklist(array $plan): array
{
    return [
        'target' => ['id' => (int)$plan['target']['id'], 'name' => $plan['target']['name']],
        'sources' => array_map(static fn (array $source): array => [
            'id' => (int)$source['partner']['id'],
            'name' => $source['partner']['name'],
        ], $plan['sources']),
        'course_count' => $plan['course_count'],
        'alias_names' => $plan['alias_names'],
        'psals_courses' => $plan['psals_courses'],
        'admin_notifications' => $plan['admin_notifications'],
    ];
}

/** @return array<string, mixed>|null */
function partnerMigrationReport(PDO $db, int $reportId): ?array
{
    $stmt = $db->prepare(
        "SELECT id, actor, created_at, context_json FROM audit_log
          WHERE id = ? AND event_type = 'partners.courses_migrated' AND action = 'migrate'"
    );
    $stmt->execute([$reportId]);
    $report = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($report === false) {
        return null;
    }
    $checklist = json_decode((string)$report['context_json'], true);
    if (!is_array($checklist) || !isset($checklist['target']['id'], $checklist['target']['name'])
        || !is_array($checklist['psals_courses'] ?? null) || !is_array($checklist['alias_names'] ?? null)) {
        return null;
    }
    return ['id' => (int)$report['id'], 'actor' => $report['actor'], 'created_at' => $report['created_at'], 'checklist' => $checklist];
}

/** @return list<array<string, mixed>> */
function recentPartnerMigrationReports(PDO $db): array
{
    return $db->query(
        "SELECT id, actor, created_at FROM audit_log
          WHERE event_type = 'partners.courses_migrated' AND action = 'migrate'
          ORDER BY id DESC LIMIT 10"
    )->fetchAll(PDO::FETCH_ASSOC);
}

function partnerMigrationElmEditUrl(?string $elmId): ?string
{
    if (trim((string)$elmId) === '') {
        return null;
    }
    return 'https://learning.gov.bc.ca/psp/CHIPSPLM/EMPLOYEE/ELM/c/LM_COURSESTRUCTURE.LM_CI_LA_CMP.GBL?LM_CI_ID='
        . rawurlencode(trim((string)$elmId));
}

/**
 * @param resource $stream
 * @param array<string, mixed> $checklist
 */
function writePartnerMigrationChecklistCsv($stream, array $checklist): void
{
    fputcsv($stream, [
        'Course', 'LSApp course ID', 'ELM Item Code', 'ELM Course ID', 'Status', 'Include in ELM sync',
        'Previous learning partner', 'Destination learning partner', 'ELM edit link', 'Required action',
    ], ',', '"', '');
    foreach ($checklist['psals_courses'] as $course) {
        $action = 'Confirm the destination Learning Partner keyword is mapped in LSApp Aliases; '
            . 'replace the old keyword in ELM with exactly one Learning Partner keyword (type 1039); '
            . 'keep the Item Code and ELM Course ID; re-export both catalog and keyword queries and verify Course Catalog Sync.';
        if (empty($course['item_code']) || empty($course['elm_course_id'])) {
            $action .= ' Missing ELM identifier: confirm the existing course in ELM before editing.';
        }
        if (!(int)$course['hub_include_sync']) {
            $action .= ' This course has Include in sync disabled; retain that setting unless separately approved.';
        }
        fputcsv($stream, csvSafeRow([
            (string)$course['course_name'],
            (string)$course['course_id'],
            (string)($course['item_code'] ?? ''),
            (string)($course['elm_course_id'] ?? ''),
            (string)$course['status'],
            (int)$course['hub_include_sync'] ? 'Yes' : 'No',
            (string)$course['source_partner_name'],
            (string)$checklist['target']['name'],
            partnerMigrationElmEditUrl($course['elm_course_id']) ?? '',
            $action,
        ]), ',', '"', '');
    }
}

/** @param array<string, mixed> $checklist */
function downloadPartnerMigrationChecklist(array $checklist, ?int $reportId = null): never
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="partner-migration-' . ($reportId ?? 'preview') . '-elm-checklist.csv"');
    header('Cache-Control: no-store');
    $stream = fopen('php://output', 'w');
    if ($stream === false) {
        throw new RuntimeException('Could not open the checklist download.');
    }
    writePartnerMigrationChecklistCsv($stream, $checklist);
    fclose($stream);
    exit;
}
