<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/flash.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../sync/includes/sync_warnings.php';

requireAuth();
if (!isSuperUser()) {
    showAccessDenied('Access Denied', 'Only super users can manage partner aliases.');
    exit;
}

$base = APP_BASE_PATH;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $alias = trim((string)($_POST['alias'] ?? ''));
        $partnerId = (int)($_POST['partner_id'] ?? 0);
        $notes = trim((string)($_POST['notes'] ?? ''));

        if ($alias === '' || $partnerId <= 0) {
            redirectWithFlash('aliases.php', 'Alias text and partner are both required.', 'danger');
        }

        $partnerCheck = $db->prepare("SELECT id, name FROM partners WHERE id = ?");
        $partnerCheck->execute([$partnerId]);
        $partner = $partnerCheck->fetch();
        if (!$partner) {
            redirectWithFlash('aliases.php', 'Selected partner not found.', 'danger');
        }

        $stmt = $db->prepare("
            INSERT OR IGNORE INTO partner_aliases (alias, partner_id, source, notes)
            VALUES (:alias, :partner_id, 'manual', :notes)
        ");
        $stmt->execute([
            ':alias' => $alias,
            ':partner_id' => $partnerId,
            ':notes' => $notes !== '' ? $notes : null,
        ]);

        if ($stmt->rowCount() === 0) {
            redirectWithFlash('aliases.php', 'Alias "' . $alias . '" already exists. Delete the existing row first to remap it.', 'warning');
        }
        redirectWithFlash('aliases.php', 'Alias "' . $alias . '" → ' . $partner['name'] . ' added.', 'success');
    }

    if ($action === 'delete') {
        $alias = trim((string)($_POST['alias'] ?? ''));
        if ($alias === '') {
            redirectWithFlash('aliases.php', 'Alias is required for delete.', 'danger');
        }
        $stmt = $db->prepare("DELETE FROM partner_aliases WHERE alias = :alias");
        $stmt->execute([':alias' => $alias]);
        redirectWithFlash('aliases.php', 'Alias "' . $alias . '" removed.', 'success');
    }
}

// Load all aliases joined to partners.
$aliases = $db->query("
    SELECT a.alias, a.partner_id, a.source, a.notes, a.created_at,
           p.name AS partner_name, p.status AS partner_status
    FROM partner_aliases a
    LEFT JOIN partners p ON p.id = a.partner_id
    ORDER BY p.name COLLATE NOCASE, a.alias COLLATE NOCASE
")->fetchAll(PDO::FETCH_ASSOC);

// Load all active partners for the select.
$partners = $db->query("
    SELECT id, name, status
    FROM partners
    WHERE status IN ('active', 'inactive')
    ORDER BY name COLLATE NOCASE
")->fetchAll(PDO::FETCH_ASSOC);

// Load unresolved aliases from the most recent sync run.
$warningsFile = SYNC_DIR . 'intermediate_warnings.json';
$unresolvedAliases = [];
if (is_file($warningsFile)) {
    $warnings = readSyncWarningsFile($warningsFile);
    if (isset($warnings['partner_alias_not_found']) && is_array($warnings['partner_alias_not_found'])) {
        foreach ($warnings['partner_alias_not_found'] as $alias => $entry) {
            $unresolvedAliases[] = [
                'alias' => (string)$alias,
                'count' => (int)($entry['count'] ?? 0),
            ];
        }
        usort($unresolvedAliases, static fn ($a, $b) => $b['count'] <=> $a['count']);
    }
}

// Filter unresolved to only those NOT already mapped (a previous run might
// still have the alias listed even though it was just resolved).
$mappedAliases = array_column($aliases, 'alias');
$mappedAliasesLower = array_map('mb_strtolower', $mappedAliases);
$unresolvedAliases = array_values(array_filter($unresolvedAliases, static function ($entry) use ($mappedAliasesLower) {
    return !in_array(mb_strtolower($entry['alias']), $mappedAliasesLower, true);
}));

// Sidebar search narrows both lists; counts on the cards reflect what is shown.
$search = trim((string)($_GET['search'] ?? ''));
$visibleAliases = $aliases;
$visibleUnresolved = $unresolvedAliases;
if ($search !== '') {
    $rowMatchesSearch = static function (array $row, array $fields) use ($search): bool {
        foreach ($fields as $field) {
            if (mb_stripos((string)($row[$field] ?? ''), $search) !== false) {
                return true;
            }
        }
        return false;
    };
    $visibleAliases = array_filter($aliases, static fn (array $a): bool => $rowMatchesSearch($a, ['alias', 'partner_name', 'notes', 'source']));
    $visibleUnresolved = array_filter($unresolvedAliases, static fn (array $u): bool => $rowMatchesSearch($u, ['alias']));
}

$flash = getFlash();
$page_title = 'Partner Aliases';
include __DIR__ . '/../includes/header.php';
?>
<div class="container-fluid">
    <div class="row">
        <!-- Sidebar Filters -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Filters</h2>

            <form method="get" action="">
                <div class="mb-4">
                    <label for="search" class="form-label">Search</label>
                    <input type="text" class="form-control" id="search" name="search"
                           value="<?= htmlspecialchars($search) ?>"
                           placeholder="Alias, partner, notes...">
                </div>

                <div class="d-grid gap-2">
                    <button type="submit" class="btn btn-primary">Apply Filters</button>
                    <a href="<?= $base ?>/partners/aliases.php" class="btn btn-secondary">Clear All</a>
                </div>
            </form>

            <div class="mt-4 small text-body-secondary">
                Aliases let the ELM sync map raw <code>Course Owner Org</code>
                values (e.g. <code>REDI</code>) onto the canonical partner row.
                Unmapped aliases land in the sync warnings list and the
                affected courses end up without a partner link.
            </div>
        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h1 class="mb-2">Learning Partners<?= docInfoIcon('docs/guides/partners.md', 'About Learning Partners') ?></h1>
                        <p class="text-body-secondary mb-0">Map alternative names from source feeds (ELM, etc.) to the canonical partner record</p>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <span class="text-body-emphasis"><strong><?= count($aliases) ?></strong> alias<?= count($aliases) !== 1 ? 'es' : '' ?></span>
                    </div>
                </div>
            </div>

            <?php
            $activePartnersTab = 'aliases';
            include __DIR__ . '/includes/tabs.php';
            ?>

            <?php if ($flash) : ?>
            <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>"><?= htmlspecialchars($flash['message']) ?></div>
            <?php endif; ?>

            <?php if (!empty($visibleUnresolved)) : ?>
            <div class="card bg-body-tertiary-subtle border-warning-subtle mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Unresolved aliases from last sync <span class="badge bg-warning-subtle text-warning-emphasis"><?= count($visibleUnresolved) ?></span></h2>
                </div>
                <div class="card-body">
                    <p class="small text-body-secondary mb-3">
                        These aliases appeared in the most recent ELM sync but
                        couldn't be matched to any partner. Pick a target partner
                        for each one and submit to register the mapping —
                        affected courses pick up the link on the next sync run.
                    </p>
                    <?php foreach ($visibleUnresolved as $entry) : ?>
                    <form method="post" class="row g-2 align-items-center mb-2">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="create">
                        <input type="hidden" name="alias" value="<?= htmlspecialchars($entry['alias']) ?>">
                        <div class="col-md-3">
                            <code><?= htmlspecialchars($entry['alias']) ?></code>
                            <span class="badge bg-secondary-subtle text-body-emphasis ms-1"><?= (int)$entry['count'] ?> occurrence<?= $entry['count'] === 1 ? '' : 's' ?></span>
                        </div>
                        <div class="col-md-6">
                            <select class="form-select form-select-sm" name="partner_id" required
                                    aria-label="Map alias <?= htmlspecialchars($entry['alias']) ?> to partner">
                                <option value="">Map to&hellip;</option>
                                <?php foreach ($partners as $p) : ?>
                                <option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['name']) ?><?= $p['status'] !== 'active' ? ' (' . htmlspecialchars($p['status']) . ')' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 text-end">
                            <button type="submit" class="btn btn-sm btn-primary">
                                <i class="bi bi-link-45deg me-1" aria-hidden="true"></i>Map alias
                            </button>
                        </div>
                    </form>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Add an alias</h2>
                </div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="create">
                        <div class="col-md-3">
                            <label for="newAlias" class="form-label">Alias</label>
                            <input type="text" class="form-control" id="newAlias" name="alias"
                                   placeholder="e.g. REDI" required>
                        </div>
                        <div class="col-md-5">
                            <label for="newPartner" class="form-label">Partner</label>
                            <select class="form-select" id="newPartner" name="partner_id" required>
                                <option value="">Choose a partner&hellip;</option>
                                <?php foreach ($partners as $p) : ?>
                                <option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['name']) ?><?= $p['status'] !== 'active' ? ' (' . htmlspecialchars($p['status']) . ')' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="newNotes" class="form-label">Notes <span class="text-body-secondary small">(optional)</span></label>
                            <input type="text" class="form-control" id="newNotes" name="notes"
                                   placeholder="Why this mapping?">
                        </div>
                        <div class="col-md-1 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary w-100">Add</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">All aliases <span class="badge bg-secondary-subtle text-body-emphasis"><?= count($visibleAliases) ?></span></h2>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-dark-subtle">
                            <tr>
                                <th scope="col">Alias</th>
                                <th scope="col">Partner</th>
                                <th scope="col">Source</th>
                                <th scope="col">Notes</th>
                                <th scope="col">Added</th>
                                <th scope="col"><span class="visually-hidden">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($visibleAliases)) : ?>
                            <tr>
                                <td colspan="6" class="text-center text-body-secondary py-4">
                                    <?= empty($aliases) ? 'No aliases registered yet.' : 'No aliases match &ldquo;' . htmlspecialchars($search) . '&rdquo;.' ?>
                                </td>
                            </tr>
                            <?php else : ?>
                                <?php foreach ($visibleAliases as $a) : ?>
                                <tr>
                                    <td><code><?= htmlspecialchars((string)$a['alias']) ?></code></td>
                                    <td>
                                        <?php if (!empty($a['partner_id'])) : ?>
                                            <a href="<?= $base ?>/partner_view.php?id=<?= (int)$a['partner_id'] ?>" class="text-decoration-none">
                                                <?= htmlspecialchars((string)($a['partner_name'] ?? 'Unknown')) ?>
                                            </a>
                                            <?php if (($a['partner_status'] ?? '') !== 'active' && !empty($a['partner_status'])) : ?>
                                            <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= htmlspecialchars((string)$a['partner_status']) ?></span>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <span class="text-body-secondary fst-italic">Partner missing (id <?= (int)$a['partner_id'] ?>)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small text-body-secondary"><?= htmlspecialchars((string)($a['source'] ?? '')) ?></td>
                                    <td class="small text-body-secondary"><?= htmlspecialchars((string)($a['notes'] ?? '')) ?></td>
                                    <td class="small text-body-secondary text-nowrap">
                                        <?php
                                        $createdAt = (string)($a['created_at'] ?? '');
                                        if ($createdAt !== '') {
                                            $ts = strtotime($createdAt);
                                            echo $ts ? htmlspecialchars(date('M j, Y', $ts)) : htmlspecialchars(substr($createdAt, 0, 10));
                                        }
                                        ?>
                                    </td>
                                    <td class="text-end">
                                        <form method="post" onsubmit="return confirm('Delete alias &quot;<?= htmlspecialchars((string)$a['alias'], ENT_QUOTES) ?>&quot;?');" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="alias" value="<?= htmlspecialchars((string)$a['alias']) ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Delete alias <?= htmlspecialchars((string)$a['alias']) ?>">
                                                <i class="bi bi-trash" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
