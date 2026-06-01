<?php

/**
 * Audit trigger schema helper.
 *
 * Parses CREATE TRIGGER definitions out of the canonical database/schema.sql so
 * tooling can reinstall or verify them without hand-maintaining a second copy
 * of the trigger bodies (which drifts — see the PascalCase columns still baked
 * into the older per-table migration scripts).
 *
 * The canonical schema is the single source of truth. Triggers are delimited by
 * a line beginning `CREATE TRIGGER <name> ... BEGIN` and a closing line that is
 * exactly `END;`.
 */

/**
 * Extract every CREATE TRIGGER block from a schema SQL string.
 *
 * @return array<string,string> Map of trigger name => full CREATE TRIGGER ... END; statement.
 */
function parseTriggerDefinitions(string $schemaSql): array
{
    $triggers = [];
    $lines = preg_split('/\R/', $schemaSql) ?: [];

    $name = null;
    $buffer = [];

    foreach ($lines as $line) {
        if ($name === null) {
            if (preg_match('/^\s*CREATE\s+TRIGGER\s+(?:IF\s+NOT\s+EXISTS\s+)?["`\[]?(\w+)/i', $line, $m)) {
                $name = $m[1];
                $buffer = [$line];
            }
            continue;
        }

        $buffer[] = $line;

        if (preg_match('/^\s*END\s*;\s*$/i', $line)) {
            $triggers[$name] = implode("\n", $buffer);
            $name = null;
            $buffer = [];
        }
    }

    return $triggers;
}

/**
 * Extract only the audit_* trigger definitions from a schema SQL string.
 *
 * @return array<string,string> Map of trigger name => full CREATE TRIGGER ... END; statement.
 */
function parseAuditTriggerDefinitions(string $schemaSql): array
{
    return array_filter(
        parseTriggerDefinitions($schemaSql),
        static fn (string $name): bool => str_starts_with($name, 'audit_'),
        ARRAY_FILTER_USE_KEY
    );
}

/**
 * Read the canonical schema file and return its audit_* trigger definitions.
 *
 * @return array<string,string> Map of trigger name => full CREATE TRIGGER ... END; statement.
 */
function loadAuditTriggerDefinitions(string $schemaPath): array
{
    $sql = file_get_contents($schemaPath);
    if ($sql === false) {
        throw new RuntimeException("Unable to read schema file: $schemaPath");
    }

    return parseAuditTriggerDefinitions($sql);
}

/**
 * Return the names of audit_* triggers currently installed on a database.
 *
 * @return list<string> Sorted trigger names.
 */
function installedAuditTriggerNames(PDO $db): array
{
    $rows = $db->query(
        "SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'audit\\_%' ESCAPE '\\' ORDER BY name"
    )->fetchAll(PDO::FETCH_COLUMN);

    return array_map('strval', $rows);
}
