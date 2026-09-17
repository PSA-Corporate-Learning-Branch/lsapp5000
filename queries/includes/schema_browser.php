<?php

/**
 * Schema Browser Partial
 *
 * Each database renders as a collapsible section (main open by default,
 * attached databases collapsed) containing tables with expandable column
 * lists. The table name labels the disclosure; expanding it reveals insert
 * buttons (the bare table name and a SELECT * starter) plus the column list.
 * With JS, clicking a table or column button inserts that identifier at the
 * editor cursor (assets/js/query-editor.js); without JS the insert buttons are
 * hidden and the browser is a read-only schema reference.
 *
 * Insert controls live in the disclosure *body*, never inside <summary>: a
 * <summary> is itself an interactive toggle, so nesting a <button> in it is a
 * nested-interactive accessibility violation (and shrinks the summary's own
 * click target).
 *
 * Expects: $schema (from getDatabaseSchema).
 * Optional: $attachedSchemas (from getAttachedSchemas).
 */

$attachedSchemas = $attachedSchemas ?? [];

$attachedDbLabels = [
    'surveys' => 'Surveys',
    'ci' => 'Content inventory',
    'newsletters' => 'Newsletters',
];

$tableCategories = [
    'Core' => ['people', 'courses', 'classes', 'venues'],
    'Taxonomies' => ['topics', 'audiences', 'delivery_methods'],
    'Partners' => ['partners', 'partner_contacts', 'platforms', 'development_partners', 'courses_development_partners'],
    'Teams & Functions' => ['teams', 'functions', 'functions_people'],
    'Junctions' => ['courses_people'],
    'Change Requests' => ['classes_changes', 'classes_notes', 'courses_changes', 'courses_changes_categories', 'courses_changes_comments', 'courses_changes_timeline', 'courses_changes_links', 'courses_changes_files'],
    'Access & Settings' => ['access_requests', 'app_settings', 'saved_queries'],
    'Sync' => ['sync_runs', 'course_changes'],
    'Email' => ['email_templates', 'email_log'],
    'Reviews' => ['resource_reviews'],
];

/**
 * Render one table as a <details> block. $qualifiedName carries the schema
 * prefix for attached databases (e.g. surveys.responses); main-DB tables
 * pass the bare name twice.
 */
$renderTable = function (string $tableName, string $qualifiedName, array $columns): void {
    ?>
    <details class="px-2">
        <summary>
            <span class="table-name"><?= htmlspecialchars($tableName) ?></span>
            <span class="text-body-secondary small">(<?= count($columns) ?>)</span>
        </summary>
        <div class="insert-actions mb-1 px-1">
            <button type="button" class="table-insert" data-insert="<?= htmlspecialchars($qualifiedName) ?>"
                    title="Insert <?= htmlspecialchars($qualifiedName) ?> at the cursor">
                <i class="bi bi-box-arrow-in-down-left me-1" aria-hidden="true"></i><?= htmlspecialchars($tableName) ?>
            </button>
            <button type="button" class="statement-insert"
                    data-insert-statement="SELECT * FROM <?= htmlspecialchars($qualifiedName) ?>"
                    title="Insert a starter query for <?= htmlspecialchars($qualifiedName) ?>">
                <i class="bi bi-plus-circle me-1" aria-hidden="true"></i>SELECT * FROM <?= htmlspecialchars($qualifiedName) ?>
            </button>
        </div>
        <table class="col-list w-100 mb-2">
            <?php foreach ($columns as $col) :
                $isPk = (int)$col['pk'] === 1;
                ?>
            <tr>
                <td class="<?= $isPk ? 'col-pk' : '' ?>">
                    <?= $isPk ? '<i class="bi bi-key-fill text-warning-emphasis" aria-hidden="true"></i> ' : '' ?><button
                        type="button" data-insert="<?= htmlspecialchars($col['name']) ?>"
                        title="Insert <?= htmlspecialchars($col['name']) ?> at the cursor"><?= htmlspecialchars($col['name']) ?></button>
                </td>
                <td class="col-type"><?= htmlspecialchars($col['type'] ?: 'TEXT') ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </details>
    <?php
};
?>
<h2 class="h5 mb-3"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i> Schema Browser</h2>
<div class="schema-browser">
    <details class="db-section" open>
        <summary>
            <i class="bi bi-database me-1" aria-hidden="true"></i>Course management
            <span class="text-body-secondary small fw-normal">(<?= count($schema) ?> tables)</span>
        </summary>
        <?php foreach ($tableCategories as $category => $tableNames) :
            $categoryTables = array_filter($tableNames, fn($t) => isset($schema[$t]));
            if (empty($categoryTables)) {
                continue;
            }
            ?>
        <div class="mb-2">
            <h3 class="h6 px-2 pt-1 mb-1 text-body-secondary"><?= htmlspecialchars($category) ?></h3>
            <?php foreach ($categoryTables as $tableName) {
                $renderTable($tableName, $tableName, $schema[$tableName]);
            } ?>
        </div>
        <?php endforeach; ?>

        <?php
        // Show any uncategorized tables
        $allCategorized = array_merge(...array_values($tableCategories));
        $uncategorized = array_diff(array_keys($schema), $allCategorized);
        if (!empty($uncategorized)) :
            ?>
        <div class="mb-2">
            <h3 class="h6 px-2 pt-1 mb-1 text-body-secondary">Other</h3>
            <?php foreach ($uncategorized as $tableName) {
                $renderTable($tableName, $tableName, $schema[$tableName]);
            } ?>
        </div>
        <?php endif; ?>
    </details>

    <?php foreach ($attachedSchemas as $alias => $tables) : ?>
    <details class="db-section">
        <summary>
            <i class="bi bi-database me-1" aria-hidden="true"></i><?= htmlspecialchars($attachedDbLabels[$alias] ?? ucfirst($alias)) ?>
            <code class="small"><?= htmlspecialchars($alias) ?>.</code>
            <span class="text-body-secondary small fw-normal">(<?= count($tables) ?> tables)</span>
        </summary>
        <div class="mb-2 pt-1">
            <?php foreach ($tables as $tableName => $columns) {
                $renderTable($tableName, $alias . '.' . $tableName, $columns);
            } ?>
        </div>
    </details>
    <?php endforeach; ?>
</div>
