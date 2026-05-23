<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;

// Get all teams ordered by sort_order
$teamsStmt = $db->query("SELECT * FROM teams ORDER BY sort_order");
$teams = $teamsStmt->fetchAll(PDO::FETCH_ASSOC);

// Index teams by id for quick lookup
$teamsById = [];
foreach ($teams as $team) {
    $teamsById[$team['id']] = $team;
}

// Get all active people with a team role, directors first then alphabetical
$peopleStmt = $db->query("
    SELECT p.*, t.name AS team_name
    FROM _people p
    INNER JOIN teams t ON p.role = t.id
    WHERE p.status = 'Active'
    AND t.is_branch = 1
    ORDER BY p.role, p.director DESC, p.name ASC
");
$allPeople = $peopleStmt->fetchAll(PDO::FETCH_ASSOC);

// Group people by team
$teamMembers = [];
foreach ($teams as $team) {
    $teamMembers[$team['id']] = [];
}
foreach ($allPeople as $person) {
    if (isset($teamMembers[$person['role']])) {
        $teamMembers[$person['role']][] = $person;
    }
}

// Get functions associated with teams
$teamFunctionsStmt = $db->query("
    SELECT ft.team_id, f.id, f.name, f.category, f.description
    FROM functions_teams ft
    JOIN functions f ON ft.function_id = f.id
    ORDER BY f.category, f.name
");
$teamFunctions = [];
foreach ($teamFunctionsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $teamFunctions[$row['team_id']][] = $row;
}

// Which teams to expand (from query params)
$selectedTeams = $_GET['team'] ?? [];
if (!is_array($selectedTeams)) {
    $selectedTeams = [$selectedTeams];
}
$expandAll = isset($_GET['expand']);

// Find the Executive Director across all teams (by Director field, not team assignment)
$executiveDirector = null;
foreach ($allPeople as $p) {
    if (($p['director'] ?? '') === 'Executive Director') {
        $executiveDirector = $p;
        break;
    }
}

// Remove ED from their team's member list so they don't appear twice
if ($executiveDirector) {
    $edTeam = $executiveDirector['role'];
    if (isset($teamMembers[$edTeam])) {
        $teamMembers[$edTeam] = array_filter($teamMembers[$edTeam], fn($p) => $p['idir'] !== $executiveDirector['idir']);
    }
}

// Count branch teams (excluding ED)
$branchTeams = array_filter($teams, fn($t) => $t['is_branch'] && $t['id'] !== 'ExecutiveDirector');

$page_title = 'CLB Teams';
include 'includes/header.php';
?>

<style>
.team-summary { cursor: pointer; list-style: none; }
.team-summary::-webkit-details-marker { display: none; }
.team-section[open] .team-summary .chevron { transform: rotate(90deg); }
.chevron { transition: transform 0.15s ease; display: inline-block; }
.person-card { transition: box-shadow 0.15s ease; }
.person-card:hover { box-shadow: 0 0 0 1px var(--bs-border-color); }
.fn-pill { font-size: 0.75rem; padding: 0.2rem 0.55rem; }
</style>

    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-3">Teams</h2>
                <p class="text-body-secondary small mb-3"><?= count($allPeople) ?> active members across <?= count($branchTeams) ?> teams</p>

                <form method="get" action="">
                    <div class="list-group list-group-flush mb-3">
                        <?php foreach ($branchTeams as $team) : ?>
                        <label class="list-group-item list-group-item-action d-flex justify-content-between align-items-center px-2 py-2" for="team_<?= htmlspecialchars($team['id']) ?>">
                            <div class="d-flex align-items-center gap-2">
                                <input class="form-check-input mt-0" type="checkbox" name="team[]"
                                       value="<?= htmlspecialchars($team['id']) ?>" id="team_<?= htmlspecialchars($team['id']) ?>"
                                       <?= in_array($team['id'], $selectedTeams) ? 'checked' : '' ?>>
                                <span class="small"><?= htmlspecialchars($team['name']) ?></span>
                            </div>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($teamMembers[$team['id']]) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary btn-sm">Expand Selected</button>
                        <a href="<?= $base ?>/teams.php?expand" class="btn btn-outline-primary btn-sm">Expand All</a>
                        <a href="<?= $base ?>/teams.php" class="btn btn-outline-secondary btn-sm">Collapse All</a>
                    </div>
                </form>
            </div>

            <!-- Main Content -->
            <div class="col p-4">
                <h1 class="mb-1">Corporate Learning Branch Teams<?= docInfoIcon('docs/guides/people-and-teams.md', 'About People and Teams') ?></h1>
                <h2 class="h4 text-uppercase text-body-secondary mb-4"><strong><?= count($allPeople) ?></strong> people on <strong><?= count($branchTeams) ?></strong> teams</h2>

                <?php if ($executiveDirector) : ?>
                <div class="card mb-4 border-primary-subtle">
                    <div class="card-body p-4">
                        <div class="d-flex align-items-center gap-4">
                            <a href="<?= $base ?>/person.php?id=<?= urlencode($executiveDirector['idir']) ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
                                <?php if (!empty($executiveDirector['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($executiveDirector['idir']) ?>"
                                         alt="<?= htmlspecialchars(displayName($executiveDirector)) ?>"
                                         class="rounded-circle border border-2 border-primary-subtle" width="96" height="96" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($executiveDirector), 96) ?>
                                <?php endif; ?>
                            </a>
                            <div>
                                <span class="badge bg-primary-subtle text-primary-emphasis mb-1">Executive Director</span>
                                <h2 class="h4 mb-0">
                                    <a href="<?= $base ?>/person.php?id=<?= urlencode($executiveDirector['idir']) ?>" class="text-decoration-none"><?= htmlspecialchars(displayName($executiveDirector)) ?></a>
                                </h2>
                                <?php if ($executiveDirector['title']) : ?>
                                    <div class="text-body-secondary"><?= htmlspecialchars($executiveDirector['title']) ?></div>
                                <?php endif; ?>
                                <?php if ($executiveDirector['email'] ?? '') : ?>
                                    <div class="small mt-1"><a href="mailto:<?= htmlspecialchars($executiveDirector['email']) ?>" class="text-body-secondary"><?= htmlspecialchars($executiveDirector['email']) ?></a></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Teams -->
                <?php foreach ($branchTeams as $team) :
                    $members = $teamMembers[$team['id']];
                    $functions = $teamFunctions[$team['id']] ?? [];
                    $isOpen = $expandAll || in_array($team['id'], $selectedTeams);

                    // Separate director(s) from other members
                    $directors = array_filter($members, fn($p) => !empty($p['director']));
                    $staff = array_filter($members, fn($p) => empty($p['director']));
                    ?>
                    <details class="card mb-3 team-section" id="team-<?= htmlspecialchars($team['id']) ?>" <?= $isOpen ? 'open' : '' ?>>
                        <summary class="team-summary card-header d-flex justify-content-between align-items-center">
                            <div class="d-flex align-items-center gap-2">
                                <span class="chevron text-body-secondary"><i class="bi bi-chevron-right" aria-hidden="true"></i></span>
                                <h2 class="h5 mb-0"><?= htmlspecialchars($team['name']) ?></h2>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($members) ?> people</span>
                                <?php if (!empty($functions)) : ?>
                                <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill"><?= count($functions) ?> functions</span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($directors)) :
                                $dir = $directors[array_key_first($directors)];
                                ?>
                            <div class="d-flex align-items-center gap-2">
                                <span class="text-body-secondary small d-none d-lg-inline"><?= htmlspecialchars(displayName($dir)) ?></span>
                                <?php if (!empty($dir['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($dir['idir']) ?>"
                                         alt="" class="rounded-circle" width="28" height="28" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($dir), 28) ?>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </summary>

                        <div class="card-body">
                            <?php if (!empty($directors)) : ?>
                                <div class="mb-3 pb-3 border-bottom">
                                    <?php foreach ($directors as $dir) : ?>
                                    <div class="d-flex align-items-center gap-3">
                                        <?php if (!empty($dir['profile_image'])) : ?>
                                            <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($dir['idir']) ?>"
                                                 alt="" class="rounded-circle" width="64" height="64" style="object-fit: cover;">
                                        <?php else : ?>
                                            <?= profilePlaceholder(displayName($dir), 64) ?>
                                        <?php endif; ?>
                                        <div>
                                            <div class="d-flex align-items-center gap-2">
                                                <a href="<?= $base ?>/person.php?id=<?= urlencode($dir['idir']) ?>" class="text-decoration-none fw-semibold fs-6"><?= htmlspecialchars(displayName($dir)) ?></a>
                                                <span class="badge bg-success-subtle text-success-emphasis"><?= htmlspecialchars($dir['director']) ?></span>
                                                <?php if (!empty($dir['contractor_org'])) : ?>
                                                    <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($dir['contractor_org']) ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($dir['title']) : ?>
                                                <div class="text-body-secondary"><?= htmlspecialchars($dir['title']) ?></div>
                                            <?php endif; ?>
                                            <?php if ($dir['email']) : ?>
                                                <div class="small"><a href="mailto:<?= htmlspecialchars($dir['email']) ?>" class="text-body-secondary"><?= htmlspecialchars($dir['email']) ?></a></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>

                            <div class="row">
                                <!-- People column -->
                                <div class="col-md-6">
                                    <?php if (empty($staff) && empty($directors)) : ?>
                                        <p class="text-body-secondary mb-0">No active members in this team.</p>
                                    <?php elseif (!empty($staff)) : ?>
                                        <h3 class="h6 text-body-secondary mb-2">Members <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($staff) ?></span></h3>
                                        <div class="d-flex flex-column gap-2">
                                            <?php foreach ($staff as $person) : ?>
                                            <a href="<?= $base ?>/person.php?id=<?= urlencode($person['idir']) ?>" class="text-decoration-none">
                                                <div class="p-2 rounded-3 border person-card d-flex gap-3 align-items-center">
                                                    <div class="flex-shrink-0">
                                                        <?php if (!empty($person['profile_image'])) : ?>
                                                            <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($person['idir']) ?>"
                                                                 alt="" class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                                        <?php else : ?>
                                                            <?= profilePlaceholder(displayName($person), 40) ?>
                                                        <?php endif; ?>
                                                    </div>
                                                    <div class="flex-grow-1 min-width-0">
                                                        <strong class="text-body"><?= htmlspecialchars(displayName($person)) ?></strong>
                                                        <?php if (!empty($person['contractor_org'])) : ?>
                                                            <span class="badge bg-info-subtle text-info-emphasis ms-1"><?= htmlspecialchars($person['contractor_org']) ?></span>
                                                        <?php endif; ?>
                                                        <?php if ($person['title']) : ?>
                                                            <div class="text-body-secondary small text-truncate"><?= htmlspecialchars($person['title']) ?></div>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            </a>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <!-- Functions column -->
                                <div class="col-md-6">
                                    <?php if (!empty($functions)) : ?>
                                        <?php
                                        $fnsByCategory = [];
                                        foreach ($functions as $fn) {
                                            $fnsByCategory[$fn['category']][] = $fn;
                                        }
                                        ?>
                                        <h3 class="h6 text-body-secondary mb-2">Functions <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($functions) ?></span></h3>
                                        <?php foreach ($fnsByCategory as $cat => $fns) : ?>
                                        <div class="mb-3">
                                            <div class="small text-body-secondary fw-semibold mb-1"><?= htmlspecialchars($cat) ?></div>
                                            <div class="list-group list-group-flush">
                                                <?php foreach ($fns as $fn) : ?>
                                                <a href="<?= $base ?>/function-map.php?id=<?= urlencode($fn['id']) ?>" class="list-group-item list-group-item-action px-2 py-2">
                                                    <div class="fw-semibold small"><?= htmlspecialchars($fn['name']) ?></div>
                                                    <?php if (!empty($fn['description'])) : ?>
                                                        <div class="text-body-secondary small"><?= htmlspecialchars($fn['description']) ?></div>
                                                    <?php endif; ?>
                                                </a>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                        <?php endforeach; ?>
                                    <?php else : ?>
                                        <p class="text-body-secondary small">No functions assigned to this team.</p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </details>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

<script>
document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
    new bootstrap.Tooltip(el);
});
</script>
<?php include 'includes/footer.php'; ?>
