<?php

declare(strict_types=1);

require_once __DIR__ . '/sync_warnings.php';

/**
 * Resolves an external partner alias (typically the LM_KWRD value with
 * Keyword Type ID 1039) to a canonical partner record.
 *
 * Lookup order:
 *   1. Direct match in partner_aliases.alias (case-sensitive)
 *   2. Direct match in partners.name (case-sensitive)
 *   3. Case-insensitive fallback against both
 *
 * Unknown aliases are recorded via recordSyncWarning('partner_alias_not_found',
 * $alias) so they surface in the run log instead of failing silently.
 *
 * Both the alias map and the name map are loaded once per process and cached.
 * Call resetPartnerResolverCache() between tests.
 */

if (!function_exists('loadPartnerMaps')) {

    function partnerResolverCache(): array
    {
        static $cache = ['alias' => null, 'name' => null];
        return $cache;
    }

    function setPartnerResolverCache(?array $aliasMap, ?array $nameMap): void
    {
        static $store;
        $store = ['alias' => $aliasMap, 'name' => $nameMap];
        $GLOBALS['__partner_resolver_cache'] = $store;
    }

    function resetPartnerResolverCache(): void
    {
        unset($GLOBALS['__partner_resolver_cache']);
    }

    function loadPartnerMaps(PDO $db): array
    {
        if (isset($GLOBALS['__partner_resolver_cache'])
            && is_array($GLOBALS['__partner_resolver_cache'])
            && isset($GLOBALS['__partner_resolver_cache']['alias'])
            && isset($GLOBALS['__partner_resolver_cache']['name'])
        ) {
            return [
                $GLOBALS['__partner_resolver_cache']['alias'],
                $GLOBALS['__partner_resolver_cache']['name'],
            ];
        }

        $aliasMap = [];
        $hasAliasTable = (bool)$db->query(
            "SELECT 1 FROM sqlite_master WHERE type='table' AND name='partner_aliases'"
        )->fetchColumn();

        if ($hasAliasTable) {
            $stmt = $db->query("
                SELECT pa.alias, p.id AS partner_id, p.name AS partner_name
                  FROM partner_aliases pa
                  JOIN partners p ON p.id = pa.partner_id
            ");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $aliasMap[$row['alias']] = [
                    'partner_id'   => (int)$row['partner_id'],
                    'partner_name' => $row['partner_name'],
                ];
            }
        }

        $nameMap = [];
        $stmt = $db->query("SELECT id, name FROM partners WHERE name IS NOT NULL");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $nameMap[$row['name']] = [
                'partner_id'   => (int)$row['id'],
                'partner_name' => $row['name'],
            ];
        }

        $GLOBALS['__partner_resolver_cache'] = ['alias' => $aliasMap, 'name' => $nameMap];
        return [$aliasMap, $nameMap];
    }

    /**
     * @return array{0: ?int, 1: ?string} [partner_id, canonical_name] — both null when unknown.
     */
    function resolvePartnerAlias(PDO $db, string $alias): array
    {
        $alias = trim($alias);
        if ($alias === '') {
            return [null, null];
        }

        [$aliasMap, $nameMap] = loadPartnerMaps($db);

        if (isset($aliasMap[$alias])) {
            return [$aliasMap[$alias]['partner_id'], $aliasMap[$alias]['partner_name']];
        }
        if (isset($nameMap[$alias])) {
            return [$nameMap[$alias]['partner_id'], $nameMap[$alias]['partner_name']];
        }

        $lower = mb_strtolower($alias);
        foreach ($aliasMap as $key => $value) {
            if (mb_strtolower($key) === $lower) {
                return [$value['partner_id'], $value['partner_name']];
            }
        }
        foreach ($nameMap as $key => $value) {
            if (mb_strtolower($key) === $lower) {
                return [$value['partner_id'], $value['partner_name']];
            }
        }

        recordSyncWarning('partner_alias_not_found', $alias);
        return [null, null];
    }
}
