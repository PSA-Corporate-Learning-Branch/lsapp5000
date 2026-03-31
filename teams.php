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
    FROM people p
    INNER JOIN teams t ON p.Role = t.id
    WHERE p.Status = 'Active'
    ORDER BY p.Role, p.Director DESC, p.Name ASC
");
$allPeople = $peopleStmt->fetchAll(PDO::FETCH_ASSOC);

// Group people by team
$teamMembers = [];
foreach ($teams as $team) {
    $teamMembers[$team['id']] = [];
}
foreach ($allPeople as $person) {
    if (isset($teamMembers[$person['Role']])) {
        $teamMembers[$person['Role']][] = $person;
    }
}

// Get functions associated with teams
$teamFunctionsStmt = $db->query("
    SELECT ft.team_id, f.id, f.name, f.category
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

// Get ED for the header card
$edMembers = $teamMembers['ExecutiveDirector'] ?? [];

// Count branch teams (excluding ED)
$branchTeams = array_filter($teams, fn($t) => $t['is_branch'] && $t['id'] !== 'ExecutiveDirector');

$page_title = 'CLB Teams';
include 'includes/header.php';
?>

<style>
.insights-bar-container {
    border-radius: 10px;
    border: 1px solid var(--bs-border-color-translucent);
    overflow: hidden;
}
.insights-bar {
    height: 10px;
}
.person-card {
    min-height: 90px;
}
</style>

    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Teams</h2>

                <form method="get" action="">
                    <?php foreach ($branchTeams as $team) : ?>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="team[]"
                                   value="<?= htmlspecialchars($team['id']) ?>" id="team_<?= htmlspecialchars($team['id']) ?>"
                                   <?= in_array($team['id'], $selectedTeams) ? 'checked' : '' ?>>
                            <label class="form-check-label d-flex justify-content-between align-items-center" for="team_<?= htmlspecialchars($team['id']) ?>">
                                <?= htmlspecialchars($team['name']) ?>
                                <span class="badge text-bg-secondary"><?= count($teamMembers[$team['id']]) ?></span>
                            </label>
                        </div>
                    <?php endforeach; ?>

                    <div class="d-grid gap-2 mt-3">
                        <button type="submit" class="btn btn-primary btn-sm">Expand Selected</button>
                        <a href="<?= $base ?>/teams.php?expand" class="btn btn-outline-primary btn-sm">Expand All</a>
                        <a href="<?= $base ?>/teams.php" class="btn btn-outline-secondary btn-sm">Collapse All</a>
                    </div>
                </form>
            </div>

            <!-- Main Content -->
            <div class="col p-4">
                <!-- Header -->
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h1 class="mb-2">Corporate Learning Branch</h1>
                            <p class="text-body-secondary mb-0">Teams and people in the Corporate Learning Branch</p>
                        </div>
                        <div class="text-body-emphasis text-end">
                            <div><strong><?= count($allPeople) ?></strong> active members</div>
                            <div class="text-body-secondary small"><?= count($branchTeams) ?> teams</div>
                        </div>
                    </div>

                    <?php if (!empty($edMembers)) : ?>
                        <?php $ed = $edMembers[0]; ?>
                        <div class="mt-3 pt-3 border-top">
                            <div class="d-flex align-items-center gap-3">
                                <?php if (!empty($ed['profile_image'])) : ?>
                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($ed['IDIR']) ?>"
                                         alt="<?= htmlspecialchars(displayName($ed)) ?>"
                                         class="rounded-circle" width="48" height="48" style="object-fit: cover;">
                                <?php else : ?>
                                    <?= profilePlaceholder(displayName($ed), 48) ?>
                                <?php endif; ?>
                                <div>
                                    <strong><a href="<?= $base ?>/person.php?id=<?= urlencode($ed['IDIR']) ?>" class="text-decoration-none"><?= htmlspecialchars(displayName($ed)) ?></a></strong>
                                    <?php if ($ed['Director']) : ?>
                                        <span class="badge text-bg-success ms-1"><?= htmlspecialchars($ed['Director']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($ed['Title']) : ?>
                                        <div class="text-body-secondary small"><?= htmlspecialchars($ed['Title']) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Teams -->
                <?php foreach ($branchTeams as $team) :
                    $members = $teamMembers[$team['id']];
                    $functions = $teamFunctions[$team['id']] ?? [];
                    $isOpen = $expandAll || in_array($team['id'], $selectedTeams);
                    ?>
                    <details class="mb-3" id="team-<?= htmlspecialchars($team['id']) ?>" <?= $isOpen ? 'open' : '' ?>>
                        <summary class="p-3 bg-body-tertiary-subtle rounded">
                            <span class="fs-5 text-primary-emphasis fw-semibold"><?= htmlspecialchars($team['name']) ?></span>
                            <span class="badge text-bg-secondary ms-2"><?= count($members) ?></span>
                            <?php if (!empty($functions)) : ?>
                                <span class="badge text-bg-primary-subtle text-primary-emphasis ms-1"><?= count($functions) ?> <?= count($functions) === 1 ? 'function' : 'functions' ?></span>
                            <?php endif; ?>
                        </summary>

                        <?php if (!empty($functions)) : ?>
                            <?php
                            $fnsByCategory = [];
                            foreach ($functions as $fn) {
                                $fnsByCategory[$fn['category']][] = $fn;
                            }
                            ?>
                            <div class="mt-3 px-2">
                                <?php foreach ($fnsByCategory as $cat => $fns) : ?>
                                <div class="mb-2">
                                    <span class="small fw-semibold text-body-secondary"><?= htmlspecialchars($cat) ?></span>
                                    <?php foreach ($fns as $fn) : ?>
                                        <a href="<?= $base ?>/function-map.php?id=<?= urlencode($fn['id']) ?>" class="badge bg-primary-subtle text-primary-emphasis text-decoration-none ms-1"><?= htmlspecialchars($fn['name']) ?></a>
                                    <?php endforeach; ?>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <?php if (empty($members)) : ?>
                            <p class="text-body-secondary mt-3 mb-0 ps-3">No active members in this team.</p>
                        <?php else : ?>
                            <div class="row g-2 mt-2 px-2">
                                <?php foreach ($members as $person) : ?>
                                    <div class="col-xxl-4 col-xl-6 col-md-6">
                                        <div class="p-3 bg-body-tertiary rounded-3 person-card d-flex gap-3 align-items-start">
                                            <div class="flex-shrink-0">
                                                <?php if (!empty($person['profile_image'])) : ?>
                                                    <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($person['IDIR']) ?>"
                                                         alt="<?= htmlspecialchars(displayName($person)) ?>"
                                                         class="rounded-circle" width="40" height="40" style="object-fit: cover;">
                                                <?php else : ?>
                                                    <?= profilePlaceholder(displayName($person), 40) ?>
                                                <?php endif; ?>
                                            </div>
                                            <div class="flex-grow-1 min-width-0">
                                                <?php if ($person['Director']) : ?>
                                                    <span class="badge text-bg-success float-end"><?= htmlspecialchars($person['Director']) ?></span>
                                                <?php endif; ?>

                                                <div>
                                                    <strong><a href="<?= $base ?>/person.php?id=<?= urlencode($person['IDIR']) ?>" class="text-decoration-none"><?= htmlspecialchars(displayName($person)) ?></a></strong>
                                                    <?php if ($person['Pronouns'] && $person['Pronouns'] !== 'Unspecified') : ?>
                                                        <span class="text-body-secondary fst-italic small">(<?= htmlspecialchars(strtolower($person['Pronouns'])) ?>)</span>
                                                    <?php endif; ?>
                                                </div>

                                                <?php if ($person['Title']) : ?>
                                                    <div class="text-body-secondary small"><?= htmlspecialchars($person['Title']) ?></div>
                                                <?php endif; ?>

                                                <?php renderInsightsBar($person['Colors'] ?? ''); ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </details>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

<?php include 'includes/footer.php'; ?>

<?php
/**
 * Render Insights Discovery color bar for a person.
 * Colors format: "enabled|blue|green|yellow|red" e.g. "1|75|68|58|38"
 */
function renderInsightsBar(string $colorsStr): void
{
    if (!$colorsStr) {
        return;
    }
    $colors = explode('|', $colorsStr);
    if (count($colors) < 5 || $colors[0] <= 0) {
        return;
    }
    ?>
    <div class="insights-bar-container mt-2" role="img" aria-label="Insights Discovery: Blue <?= (int)$colors[1] ?>%, Green <?= (int)$colors[2] ?>%, Yellow <?= (int)$colors[3] ?>%, Red <?= (int)$colors[4] ?>%">
        <div class="insights-bar" style="background-color: DodgerBlue; width: <?= (int)$colors[1] ?>%" aria-hidden="true"></div>
        <div class="insights-bar" style="background-color: MediumSeaGreen; width: <?= (int)$colors[2] ?>%" aria-hidden="true"></div>
        <div class="insights-bar" style="background-color: Gold; width: <?= (int)$colors[3] ?>%" aria-hidden="true"></div>
        <div class="insights-bar" style="background-color: Crimson; width: <?= (int)$colors[4] ?>%" aria-hidden="true"></div>
    </div>
    <?php
}
?>
