<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create resource_reviews table and import legacy JSON data.
 *
 * Run once:  php tools/migrate_resource_reviews.php
 *
 * This creates the resource_reviews table and imports any JSON review files
 * found in legacy-data/reviews/.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register custom SQLite functions required by audit triggers
$db->sqliteCreateFunction('audit_actor', fn () => 'cli:migrate', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    return empty($diff) ? null : json_encode($diff);
}, 2);

// Check if table already exists
$exists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='resource_reviews'")->fetchColumn();
if ($exists) {
    echo "Table resource_reviews already exists.\n";
} else {
    echo "Creating resource_reviews table...\n";

    $db->exec("
        CREATE TABLE resource_reviews (
            review_id TEXT PRIMARY KEY,
            status TEXT NOT NULL DEFAULT 'Draft' CHECK(status IN ('Draft', 'Completed')),
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            created_by TEXT NOT NULL,
            updated_at TEXT,
            updated_by TEXT,
            resource_type TEXT NOT NULL,
            course_id TEXT,
            resource_name TEXT NOT NULL,
            resource_owner TEXT,
            delivery_method TEXT,
            duration TEXT,
            audience TEXT,
            topic TEXT,
            learning_outcomes TEXT,
            notes TEXT,
            measurable_outcomes TEXT,
            organizational_baseline TEXT,
            learning_metric TEXT,
            support_changing_skills TEXT,
            principle_learner_centre TEXT CHECK(principle_learner_centre IN ('Yes', 'No', 'Yes & No')),
            principle_learner_centre_support TEXT,
            principle_business_priority TEXT CHECK(principle_business_priority IN ('Yes', 'No', 'Yes & No')),
            principle_business_priority_support TEXT,
            principle_available_jit TEXT CHECK(principle_available_jit IN ('Yes', 'No', 'Yes & No')),
            principle_available_jit_support TEXT,
            principle_empower_growth TEXT CHECK(principle_empower_growth IN ('Yes', 'No', 'Yes & No')),
            principle_empower_growth_support TEXT,
            principle_promote_connectedness TEXT CHECK(principle_promote_connectedness IN ('Yes', 'No', 'Yes & No')),
            principle_promote_connectedness_support TEXT,
            principle_anchor_content TEXT CHECK(principle_anchor_content IN ('Yes', 'No', 'Yes & No')),
            principle_anchor_content_support TEXT,
            principle_encourage_reflection TEXT CHECK(principle_encourage_reflection IN ('Yes', 'No', 'Yes & No')),
            principle_encourage_reflection_support TEXT,
            principle_overall_percent INTEGER CHECK(principle_overall_percent IN (25, 50, 75, 100)),
            meets_accessibility TEXT CHECK(meets_accessibility IN ('Yes', 'No')),
            meets_accessibility_detail TEXT,
            missing_content TEXT CHECK(missing_content IN ('Yes', 'No')),
            missing_content_detail TEXT,
            reduces_risk TEXT CHECK(reduces_risk IN ('Yes', 'No')),
            reduces_risk_detail TEXT,
            significant_reach TEXT CHECK(significant_reach IN ('Yes', 'No')),
            significant_reach_detail TEXT,
            recommended_updates TEXT CHECK(recommended_updates IN ('Critical Updates', 'If Time Allows')),
            recommended_updates_detail TEXT,
            uncompleted_update_risk TEXT,
            resource_redirect TEXT CHECK(resource_redirect IN ('Yes', 'No')),
            resource_redirect_detail TEXT,
            FOREIGN KEY (course_id) REFERENCES courses(CourseID)
        )
    ");

    $db->exec("CREATE INDEX idx_reviews_status ON resource_reviews(status)");
    $db->exec("CREATE INDEX idx_reviews_created_by ON resource_reviews(created_by)");
    $db->exec("CREATE INDEX idx_reviews_course_id ON resource_reviews(course_id)");
    $db->exec("CREATE INDEX idx_reviews_resource_type ON resource_reviews(resource_type)");

    // Audit triggers
    $db->exec("
        CREATE TRIGGER audit_resource_reviews_ins AFTER INSERT ON resource_reviews BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('resource_reviews.inserted', 'resource_reviews', NEW.review_id, 'insert',
                audit_actor(), audit_ip(),
                json_object('review_id', NEW.review_id, 'status', NEW.status, 'resource_type', NEW.resource_type,
                    'course_id', NEW.course_id, 'resource_name', NEW.resource_name, 'resource_owner', NEW.resource_owner,
                    'created_by', NEW.created_by, 'principle_overall_percent', NEW.principle_overall_percent));
        END
    ");
    $db->exec("
        CREATE TRIGGER audit_resource_reviews_upd AFTER UPDATE ON resource_reviews BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('resource_reviews.updated', 'resource_reviews', NEW.review_id, 'update',
                audit_actor(), audit_ip(),
                audit_diff(
                    json_object('review_id', OLD.review_id, 'status', OLD.status, 'resource_type', OLD.resource_type,
                        'course_id', OLD.course_id, 'resource_name', OLD.resource_name, 'resource_owner', OLD.resource_owner,
                        'updated_by', OLD.updated_by, 'principle_overall_percent', OLD.principle_overall_percent),
                    json_object('review_id', NEW.review_id, 'status', NEW.status, 'resource_type', NEW.resource_type,
                        'course_id', NEW.course_id, 'resource_name', NEW.resource_name, 'resource_owner', NEW.resource_owner,
                        'updated_by', NEW.updated_by, 'principle_overall_percent', NEW.principle_overall_percent)));
        END
    ");
    $db->exec("
        CREATE TRIGGER audit_resource_reviews_del AFTER DELETE ON resource_reviews BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('resource_reviews.deleted', 'resource_reviews', OLD.review_id, 'delete',
                audit_actor(), audit_ip(),
                json_object('review_id', OLD.review_id, 'status', OLD.status, 'resource_type', OLD.resource_type,
                    'course_id', OLD.course_id, 'resource_name', OLD.resource_name, 'created_by', OLD.created_by));
        END
    ");

    echo "Table and triggers created.\n";
}

// Import legacy JSON files
$reviewDir = IMPORT_DATA_DIR . 'reviews';
if (!is_dir($reviewDir)) {
    echo "No legacy-data/reviews/ directory found — skipping import.\n";
    exit(0);
}

$allJsonFiles = glob($reviewDir . '/*.json');
// Sort so that base files (non-modified) come last — they contain the latest data.
// The backup process renames old → -modified-YYYYMMDDHHMMSS, writes new to base name.
usort($allJsonFiles, function (string $a, string $b): int {
    $aHasMod = strpos(basename($a), '-modified-') !== false;
    $bHasMod = strpos(basename($b), '-modified-') !== false;
    if ($aHasMod !== $bHasMod) {
        return $aHasMod ? -1 : 1; // modified files first so base files overwrite
    }
    return strcmp($a, $b);
});
$jsonFiles = $allJsonFiles;
if (empty($jsonFiles)) {
    echo "No JSON files found in $reviewDir.\n";
    exit(0);
}

echo "Found " . count($jsonFiles) . " JSON files to import...\n";

$insertStmt = $db->prepare("
    INSERT OR REPLACE INTO resource_reviews (
        review_id, status, created_at, created_by, updated_at, updated_by,
        resource_type, course_id, resource_name, resource_owner,
        delivery_method, duration, audience, topic, learning_outcomes, notes,
        measurable_outcomes, organizational_baseline, learning_metric, support_changing_skills,
        principle_learner_centre, principle_learner_centre_support,
        principle_business_priority, principle_business_priority_support,
        principle_available_jit, principle_available_jit_support,
        principle_empower_growth, principle_empower_growth_support,
        principle_promote_connectedness, principle_promote_connectedness_support,
        principle_anchor_content, principle_anchor_content_support,
        principle_encourage_reflection, principle_encourage_reflection_support,
        principle_overall_percent,
        meets_accessibility, meets_accessibility_detail,
        missing_content, missing_content_detail,
        reduces_risk, reduces_risk_detail,
        significant_reach, significant_reach_detail,
        recommended_updates, recommended_updates_detail, uncompleted_update_risk,
        resource_redirect, resource_redirect_detail
    ) VALUES (
        :review_id, :status, :created_at, :created_by, :updated_at, :updated_by,
        :resource_type, :course_id, :resource_name, :resource_owner,
        :delivery_method, :duration, :audience, :topic, :learning_outcomes, :notes,
        :measurable_outcomes, :organizational_baseline, :learning_metric, :support_changing_skills,
        :principle_learner_centre, :principle_learner_centre_support,
        :principle_business_priority, :principle_business_priority_support,
        :principle_available_jit, :principle_available_jit_support,
        :principle_empower_growth, :principle_empower_growth_support,
        :principle_promote_connectedness, :principle_promote_connectedness_support,
        :principle_anchor_content, :principle_anchor_content_support,
        :principle_encourage_reflection, :principle_encourage_reflection_support,
        :principle_overall_percent,
        :meets_accessibility, :meets_accessibility_detail,
        :missing_content, :missing_content_detail,
        :reduces_risk, :reduces_risk_detail,
        :significant_reach, :significant_reach_detail,
        :recommended_updates, :recommended_updates_detail, :uncompleted_update_risk,
        :resource_redirect, :resource_redirect_detail
    )
");

/**
 * Extract a principle alignment value from legacy JSON.
 * Legacy stores as array (["Yes"], ["No"], []) or sometimes as a string.
 * Both "Yes" and "No" checked = "Yes & No".
 */
function extractPrinciple(mixed $value): ?string
{
    if (is_array($value)) {
        if (in_array('Yes', $value, true) && in_array('No', $value, true)) {
            return 'Yes & No';
        }
        if (in_array('Yes', $value, true)) {
            return 'Yes';
        }
        if (in_array('No', $value, true)) {
            return 'No';
        }
        return null;
    }
    if (is_string($value) && in_array($value, ['Yes', 'No'], true)) {
        return $value;
    }
    return null;
}

/**
 * Combine separate SupportYes/SupportNo fields into one support text.
 * Also handles legacy single "Support" field.
 */
function combineSupportText(object $data, string $prefix): ?string
{
    $parts = [];

    // Try new-style separate Yes/No fields
    $yesKey = $prefix . 'SupportYes';
    $noKey = $prefix . 'SupportNo';
    $singleKey = $prefix . 'Support';

    if (!empty($data->$yesKey)) {
        $parts[] = html_entity_decode($data->$yesKey, ENT_QUOTES, 'UTF-8');
    }
    if (!empty($data->$noKey)) {
        $parts[] = html_entity_decode($data->$noKey, ENT_QUOTES, 'UTF-8');
    }
    // Legacy single support field
    if (empty($parts) && !empty($data->$singleKey)) {
        $parts[] = html_entity_decode($data->$singleKey, ENT_QUOTES, 'UTF-8');
    }

    $text = trim(implode("\n\n", $parts));
    return $text !== '' ? $text : null;
}

/**
 * Clean a Yes/No field: return only valid values or null.
 */
function cleanYesNo(?string $value): ?string
{
    if ($value === 'Yes' || $value === 'No') {
        return $value;
    }
    return null;
}

/**
 * Clean a status field: only Draft or Completed.
 */
function cleanStatus(?string $value): string
{
    if ($value === 'Completed') {
        return 'Completed';
    }
    return 'Draft';
}

/**
 * Clean a recommended_updates field.
 */
function cleanUpdates(?string $value): ?string
{
    if ($value === 'Critical Updates' || $value === 'If Time Allows') {
        return $value;
    }
    return null;
}

function cleanText(?string $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    return trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
}

$imported = 0;
$skipped = 0;
$errors = 0;

$db->beginTransaction();

foreach ($jsonFiles as $file) {
    $json = file_get_contents($file);
    $data = json_decode($json);

    if (!$data || empty($data->AuditID)) {
        echo "  SKIP (invalid JSON): " . basename($file) . "\n";
        $skipped++;
        continue;
    }

    // Normalize resource type
    $resourceType = $data->resourceType ?? 'Course';
    if ($resourceType === 'Course') {
        $resourceType = 'Corporate catalog course';
    }

    // Parse edited timestamp: format is "YYYY-MM-DD:HHMMSS" or "YYYY-MM-DD HH:MM:SS"
    $updatedAt = null;
    $editedBy = null;
    if (!empty($data->edited)) {
        $edited = str_replace(':', '-', $data->edited);
        // Try to parse YYYYMMDD-HHMMSS style
        $ts = $data->edited;
        if (preg_match('/^(\d{4}-\d{2}-\d{2}):?(\d{6})$/', $ts, $m)) {
            $time = substr($m[2], 0, 2) . ':' . substr($m[2], 2, 2) . ':' . substr($m[2], 4, 2);
            $updatedAt = $m[1] . ' ' . $time;
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $ts)) {
            $updatedAt = $ts;
        }
        $editedBy = $data->editedby ?? null;
    }

    // Course ID: skip empty strings
    $courseId = !empty($data->LSAppCourseid) ? $data->LSAppCourseid : null;

    $overallPercent = !empty($data->BCPSPrincipleOverallPercent)
        ? (int)$data->BCPSPrincipleOverallPercent : null;
    if ($overallPercent !== null && !in_array($overallPercent, [25, 50, 75, 100], true)) {
        $overallPercent = null;
    }

    try {
        $insertStmt->execute([
            ':review_id' => $data->AuditID,
            ':status' => cleanStatus($data->Status ?? null),
            ':created_at' => $data->created ?? date('Y-m-d H:i:s'),
            ':created_by' => $data->createdby ?? 'unknown',
            ':updated_at' => $updatedAt,
            ':updated_by' => $editedBy,
            ':resource_type' => $resourceType,
            ':course_id' => $courseId,
            ':resource_name' => cleanText($data->ResourceName ?? null) ?: 'Untitled',
            ':resource_owner' => cleanText($data->ResourceOwner ?? null),
            ':delivery_method' => cleanText($data->DeliveryMethod ?? null),
            ':duration' => cleanText($data->Duration ?? null),
            ':audience' => cleanText($data->Audience ?? null),
            ':topic' => cleanText($data->Topic ?? null),
            ':learning_outcomes' => cleanText($data->OverallCourseOutcomes ?? null),
            ':notes' => cleanText($data->Notes ?? null),
            ':measurable_outcomes' => cleanText($data->MeasurableOutcomesForOrganization ?? null),
            ':organizational_baseline' => cleanText($data->CurrentOrganizationalMeasureBaseline ?? null),
            ':learning_metric' => cleanText($data->LearningMetric ?? null),
            ':support_changing_skills' => cleanText($data->SupportChangingSkills ?? null),
            ':principle_learner_centre' => extractPrinciple($data->BCPSPrincipleLearnerCentre ?? null),
            ':principle_learner_centre_support' => combineSupportText($data, 'BCPSPrincipleLearnerCentre'),
            ':principle_business_priority' => extractPrinciple($data->BCPSPrincipleAlignedBusinessPriority ?? null),
            ':principle_business_priority_support' => combineSupportText($data, 'BCPSPrincipleAlignedBusinessPriority'),
            ':principle_available_jit' => extractPrinciple($data->BCPSPrincipleAvailableJIT ?? null),
            ':principle_available_jit_support' => combineSupportText($data, 'BCPSPrincipleAvailableJIT'),
            ':principle_empower_growth' => extractPrinciple($data->BCPSPrincipleEmpowerGrowth ?? null),
            ':principle_empower_growth_support' => combineSupportText($data, 'BCPSPrincipleEmpowerGrowth'),
            ':principle_promote_connectedness' => extractPrinciple($data->BCPSPrinciplePromoteConnectness ?? null),
            ':principle_promote_connectedness_support' => combineSupportText($data, 'BCPSPrinciplePromoteConnectness'),
            ':principle_anchor_content' => extractPrinciple($data->BCPSPrincipleAnchorEstablishedContent ?? null),
            ':principle_anchor_content_support' => combineSupportText($data, 'BCPSPrincipleAnchorEstablishedContent'),
            ':principle_encourage_reflection' => extractPrinciple($data->BCPSPrincipleEncourageReflection ?? null),
            ':principle_encourage_reflection_support' => combineSupportText($data, 'BCPSPrincipleEncourageReflection'),
            ':principle_overall_percent' => $overallPercent,
            ':meets_accessibility' => cleanYesNo($data->MeetAccessibilityStandards ?? null),
            ':meets_accessibility_detail' => cleanText($data->MeetAccessibilityStandardsElaborate ?? null),
            ':missing_content' => cleanYesNo($data->MissingKeyContent ?? null),
            ':missing_content_detail' => cleanText($data->MissingKeyContentElaborate ?? null),
            ':reduces_risk' => cleanYesNo($data->ReduceRisk ?? null),
            ':reduces_risk_detail' => cleanText($data->ReduceRiskElaborate ?? null),
            ':significant_reach' => cleanYesNo($data->SignificantReach ?? null),
            ':significant_reach_detail' => cleanText($data->SignificantReachElaborate ?? null),
            ':recommended_updates' => cleanUpdates($data->WhatUpdates ?? null),
            ':recommended_updates_detail' => cleanText($data->WhatUpdatesElaborate ?? null),
            ':uncompleted_update_risk' => cleanText($data->UncompletedUpdateRisk ?? null),
            ':resource_redirect' => cleanYesNo($data->ResourceRedirect ?? null),
            ':resource_redirect_detail' => cleanText($data->ResourceRedirectElaborate ?? null),
        ]);
        $imported++;
    } catch (PDOException $e) {
        echo "  ERROR importing " . basename($file) . ": " . $e->getMessage() . "\n";
        $errors++;
    }
}

$db->commit();

echo "\nImport complete: $imported imported, $skipped skipped, $errors errors.\n";
