<?php

/**
 * Saved Query Helper Functions
 *
 * Provides read-only database connections, SQL validation, parameter
 * extraction, and query execution for the saved query interface.
 */

require_once __DIR__ . '/../../includes/config.php';

/**
 * Get the database schema — tables and their columns.
 *
 * Returns an associative array: table_name => [columns].
 * Excludes internal SQLite tables, FTS tables, and audit_log.
 *
 * @param PDO $db Database connection
 * @return array Table name => array of column info arrays
 */
function getDatabaseSchema(PDO $db): array
{
    $tables = $db->query("
        SELECT name FROM sqlite_master
        WHERE type='table'
          AND name NOT LIKE 'sqlite%'
          AND name NOT LIKE '%_fts%'
          AND name NOT LIKE '%fts_%'
          AND name <> 'audit_log'
        ORDER BY name
    ")->fetchAll(PDO::FETCH_COLUMN);

    $schema = [];
    foreach ($tables as $table) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
            continue;
        }
        $columns = $db->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);
        $schema[$table] = $columns;
    }
    return $schema;
}

/**
 * Get the schemas of all attached (non-main) databases.
 *
 * Enumerates attached databases via PRAGMA database_list and returns their
 * tables and columns using the same exclusion rules as getDatabaseSchema.
 *
 * @param PDO $db Connection with attached databases (see getReadOnlyDb)
 * @return array Schema alias => (table name => array of column info arrays)
 */
function getAttachedSchemas(PDO $db): array
{
    $schemas = [];
    $databases = $db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);

    foreach ($databases as $database) {
        $alias = $database['name'];
        if ($alias === 'main' || $alias === 'temp' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
            continue;
        }

        $tables = $db->query("
            SELECT name FROM \"$alias\".sqlite_master
            WHERE type='table'
              AND name NOT LIKE 'sqlite%'
              AND name NOT LIKE '%_fts%'
              AND name NOT LIKE '%fts_%'
            ORDER BY name
        ")->fetchAll(PDO::FETCH_COLUMN);

        $tableSchemas = [];
        foreach ($tables as $table) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
                continue;
            }
            $tableSchemas[$table] = $db->query(
                'PRAGMA "' . $alias . '".table_info("' . $table . '")'
            )->fetchAll(PDO::FETCH_ASSOC);
        }

        if ($tableSchemas) {
            $schemas[$alias] = $tableSchemas;
        }
    }

    return $schemas;
}

/**
 * Flatten main + attached schemas into the editor autocomplete shape.
 *
 * Returns table name => array of column names, with attached tables keyed
 * by their qualified name (e.g. "surveys.responses"). Identifiers are
 * already validated to plain word characters by getDatabaseSchema /
 * getAttachedSchemas.
 *
 * @param array $schema Main DB schema (from getDatabaseSchema)
 * @param array $attachedSchemas Attached schemas (from getAttachedSchemas)
 * @return array Table name => list of column names
 */
function buildEditorSchema(array $schema, array $attachedSchemas): array
{
    $editorSchema = [];
    foreach ($schema as $table => $columns) {
        $editorSchema[$table] = array_column($columns, 'name');
    }
    foreach ($attachedSchemas as $alias => $tables) {
        foreach ($tables as $table => $columns) {
            $editorSchema[$alias . '.' . $table] = array_column($columns, 'name');
        }
    }
    return $editorSchema;
}

/**
 * Get a read-only PDO connection to the main database.
 *
 * Uses SQLite's URI filename with ?mode=ro to enforce read-only at the engine level.
 * Also sets PRAGMA query_only as a second read-only guard.
 *
 * When present, secondary databases are attached read-only as schemas
 * `surveys`, `ci`, and `newsletters`, so saved queries can join across
 * them. Unqualified table names always
 * resolve to the main database first.
 *
 * @return PDO
 */
function getReadOnlyDb(): PDO
{
    static $roDb = null;

    if ($roDb === null) {
        $dbPath = (defined('TEST_MODE') && TEST_MODE && defined('TEST_DB_PATH'))
            ? TEST_DB_PATH
            : DATABASE_PATH;

        $attachable = [
            'surveys' => SURVEYS_DB_PATH,
            'ci' => CONTENT_INVENTORY_DB_PATH,
            'newsletters' => NEWSLETTER_DB_PATH,
        ];
        if (defined('TEST_MODE') && TEST_MODE) {
            $testPaths = [
                'surveys' => 'LSAPP_TEST_SURVEYS_DB_PATH',
                'ci' => 'LSAPP_TEST_CONTENT_INVENTORY_DB_PATH',
                'newsletters' => 'LSAPP_TEST_NEWSLETTER_DB_PATH',
            ];
            foreach ($testPaths as $alias => $envName) {
                // Tests must never attach a configured production database.
                $attachable[$alias] = getenv($envName) ?: '';
            }
        }
        $roDb = openReadOnlyQueryDb($dbPath, $attachable);
    }

    return $roDb;
}

/** Open all query databases read-only; attachment errors must not silently hide schemas. */
function openReadOnlyQueryDb(string $dbPath, array $attachable): PDO
{
    // Escape URI delimiters while preserving path separators (including Windows drives).
    $uri = static fn(string $file): string => 'file:' . str_replace(
        ['%2F', '%3A'],
        ['/', ':'],
        rawurlencode(str_replace('\\', '/', $file))
    ) . '?mode=ro';
    $db = new PDO('sqlite:' . $uri($dbPath), null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    foreach ($attachable as $alias => $attachPath) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
            throw new InvalidArgumentException('Invalid database alias.');
        }
        if (is_file($attachPath)) {
            $db->prepare('ATTACH DATABASE ? AS "' . $alias . '"')->execute([$uri($attachPath)]);
        }
    }
    $db->exec('PRAGMA query_only = ON');
    return $db;
}

/**
 * Validate that a SQL string is SELECT-only.
 *
 * Rejects statements containing write operations, multiple statements,
 * or PRAGMA commands. Allows SELECT and WITH (CTEs).
 *
 * @param string $sql The SQL to validate
 * @return string|null Error message, or null if valid
 */
function validateSelectOnly(string $sql): ?string
{
    $trimmed = trim($sql);

    if ($trimmed === '') {
        return 'SQL query is empty.';
    }

    // Reject multiple statements
    // Remove string literals first to avoid false positives on semicolons in strings
    $noStrings = preg_replace("/'[^']*'/", '', $trimmed);
    $noStrings = preg_replace('/"[^"]*"/', '', $noStrings);
    if (substr_count($noStrings, ';') > 1 || (substr_count($noStrings, ';') === 1 && !str_ends_with(rtrim($noStrings), ';'))) {
        return 'Multiple SQL statements are not allowed.';
    }

    // Must start with SELECT or WITH (for CTEs)
    $upper = strtoupper($trimmed);
    if (!preg_match('/^\s*(SELECT|WITH)\s/i', $trimmed)) {
        return 'Only SELECT queries are allowed. Query must start with SELECT or WITH.';
    }

    // Reject write operations (even inside CTEs or subqueries)
    $writeKeywords = ['INSERT', 'UPDATE', 'DELETE', 'DROP', 'ALTER', 'CREATE', 'REPLACE', 'ATTACH', 'DETACH', 'REINDEX', 'VACUUM', 'PRAGMA'];
    foreach ($writeKeywords as $keyword) {
        if (preg_match('/\b' . $keyword . '\b/i', $noStrings)) {
            return "Write operation '$keyword' is not allowed in saved queries.";
        }
    }

    return null;
}

/**
 * Extract parameter names from a SQL template.
 *
 * Parameters use {name} syntax where name is [a-zA-Z_][a-zA-Z0-9_]*
 *
 * @param string $sql The SQL template
 * @return array Unique parameter names in order of first appearance
 */
function extractParameters(string $sql): array
{
    preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $sql, $matches);
    return array_values(array_unique($matches[1]));
}

/**
 * Build parameter definitions from extracted names and optional existing config.
 *
 * @param array $names Parameter names
 * @param array|null $existing Existing parameter definitions (from saved query)
 * @return array Array of parameter definition objects
 */
function buildParameterDefinitions(array $names, ?array $existing = null): array
{
    $existingByName = [];
    if ($existing) {
        foreach ($existing as $def) {
            $existingByName[$def['name']] = $def;
        }
    }

    $defs = [];
    foreach ($names as $name) {
        if (isset($existingByName[$name])) {
            $defs[] = $existingByName[$name];
        } else {
            $defs[] = [
                'name' => $name,
                'label' => ucfirst(str_replace('_', ' ', $name)),
                'type' => 'text',
                'default' => '',
                'options' => '',
            ];
        }
    }
    return $defs;
}

/**
 * Prepare and execute a parameterized query on a read-only connection.
 *
 * Converts {name} placeholders to :name PDO parameters, binds values, and executes.
 *
 * @param PDO $roDb Read-only database connection
 * @param string $sqlTemplate SQL with {name} placeholders
 * @param array $paramValues Associative array of parameter values
 * @param int $limit Maximum rows to return (0 = unlimited)
 * @return PDOStatement Executed statement
 */
function executeQuery(PDO $roDb, string $sqlTemplate, array $paramValues, int $limit = 0): PDOStatement
{
    // Convert {name} to :name
    $sql = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', function ($m) {
        return ':' . $m[1];
    }, $sqlTemplate);

    // Add LIMIT if requested and not already present
    if ($limit > 0 && !preg_match('/\bLIMIT\s+\d/i', $sql)) {
        $sql = rtrim($sql, " \t\n\r;") . " LIMIT $limit";
    }

    $stmt = $roDb->prepare($sql);

    foreach ($paramValues as $name => $value) {
        $stmt->bindValue(':' . ltrim($name, ':'), $value, PDO::PARAM_STR);
    }

    $stmt->execute();
    return $stmt;
}

/**
 * Stream query results as CSV to the output buffer.
 *
 * @param PDOStatement $stmt Executed statement
 * @param string $filename Filename for the Content-Disposition header
 */
function streamCSV(PDOStatement $stmt, string $filename): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM for Excel
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    $headerWritten = false;
    while ($row = $stmt->fetch()) {
        if (!$headerWritten) {
            fputcsv($out, array_keys($row), ',', '"', '');
            $headerWritten = true;
        }
        fputcsv($out, csvSafeRow($row), ',', '"', '');
    }

    if (!$headerWritten) {
        fputcsv($out, ['No results'], ',', '"', '');
    }

    fclose($out);
}

/**
 * Generate CSV content as a string (for email attachments).
 *
 * @param PDOStatement $stmt Executed statement
 * @return string CSV content
 */
function generateCSVString(PDOStatement $stmt): string
{
    $out = fopen('php://temp', 'w+');
    // UTF-8 BOM
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    $headerWritten = false;
    while ($row = $stmt->fetch()) {
        if (!$headerWritten) {
            fputcsv($out, array_keys($row), ',', '"', '');
            $headerWritten = true;
        }
        fputcsv($out, csvSafeRow($row), ',', '"', '');
    }

    rewind($out);
    $content = stream_get_contents($out);
    fclose($out);
    return $content;
}
