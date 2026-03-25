<?php

/**
 * Schema Browser Partial
 *
 * Displays database tables grouped by category with expandable column lists.
 * Clicking table names inserts "SELECT * FROM table" snippets, clicking
 * column names inserts the column name.
 *
 * Expects: $schema (from getDatabaseSchema), $snippetUrlFn (callable that
 * builds a URL for snippet insertion).
 */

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
?>
<div class="card sticky-top" style="top: 1rem;">
    <div class="card-header">
        <h2 class="h6 mb-0"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i> Schema Browser</h2>
    </div>
    <div class="card-body p-2 schema-browser">
        <?php foreach ($tableCategories as $category => $tableNames) :
            $categoryTables = array_filter($tableNames, fn($t) => isset($schema[$t]));
            if (empty($categoryTables)) {
                continue;
            }
            ?>
        <div class="mb-2">
            <h3 class="h6 px-2 pt-1 mb-1 text-body-secondary"><?= htmlspecialchars($category) ?></h3>
            <?php foreach ($categoryTables as $tableName) :
                $columns = $schema[$tableName];
                ?>
            <details class="px-2">
                <summary class="d-flex justify-content-between align-items-center">
                    <span>
                        <code class="text-primary"><?= htmlspecialchars($tableName) ?></code>
                        <span class="text-body-secondary small">(<?= count($columns) ?>)</span>
                    </span>
                    <span>
                        <a href="<?= htmlspecialchars($snippetUrlFn('select_all', ['table' => $tableName])) ?>"
                           class="snippet-link text-success-emphasis" title="Insert SELECT * FROM <?= htmlspecialchars($tableName) ?>">
                            SELECT *
                        </a>
                    </span>
                </summary>
                <table class="col-list w-100 mb-2">
                    <?php foreach ($columns as $col) :
                        $isPk = (int)$col['pk'] === 1;
                        ?>
                    <tr>
                        <td class="<?= $isPk ? 'col-pk' : '' ?>">
                            <a href="<?= htmlspecialchars($snippetUrlFn('column', ['col' => $col['name']])) ?>"
                               class="text-decoration-none" title="Insert <?= htmlspecialchars($col['name']) ?>">
                                <?= $isPk ? '<i class="bi bi-key-fill text-warning-emphasis" aria-hidden="true"></i> ' : '' ?><?= htmlspecialchars($col['name']) ?>
                            </a>
                        </td>
                        <td class="col-type"><?= htmlspecialchars($col['type'] ?: 'TEXT') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </details>
            <?php endforeach; ?>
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
            <?php foreach ($uncategorized as $tableName) :
                $columns = $schema[$tableName];
                ?>
            <details class="px-2">
                <summary class="d-flex justify-content-between align-items-center">
                    <span>
                        <code class="text-primary"><?= htmlspecialchars($tableName) ?></code>
                        <span class="text-body-secondary small">(<?= count($columns) ?>)</span>
                    </span>
                    <span>
                        <a href="<?= htmlspecialchars($snippetUrlFn('select_all', ['table' => $tableName])) ?>"
                           class="snippet-link text-success-emphasis" title="Insert SELECT *">
                            SELECT *
                        </a>
                    </span>
                </summary>
                <table class="col-list w-100 mb-2">
                    <?php foreach ($columns as $col) :
                        $isPk = (int)$col['pk'] === 1;
                        ?>
                    <tr>
                        <td class="<?= $isPk ? 'col-pk' : '' ?>">
                            <a href="<?= htmlspecialchars($snippetUrlFn('column', ['col' => $col['name']])) ?>"
                               class="text-decoration-none" title="Insert <?= htmlspecialchars($col['name']) ?>">
                                <?= $isPk ? '<i class="bi bi-key-fill text-warning-emphasis" aria-hidden="true"></i> ' : '' ?><?= htmlspecialchars($col['name']) ?>
                            </a>
                        </td>
                        <td class="col-type"><?= htmlspecialchars($col['type'] ?: 'TEXT') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </details>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>
