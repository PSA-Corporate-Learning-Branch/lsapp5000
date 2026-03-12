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

// Which team to expand (from query param)
$expandTeam = $_GET['team'] ?? '';
$expandAll = isset($_GET['expand']);

// Get ED for the header card
$edMembers = $teamMembers['ExecutiveDirector'] ?? [];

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
    <div class="row justify-content-center mb-4">
        <div class="col-12">
            <h1 class="text-center text-primary-emphasis mt-4 mb-3">Corporate Learning Branch</h1>
        </div>

        <?php if (!empty($edMembers)) : ?>
            <?php $ed = $edMembers[0]; ?>
            <div class="col-auto">
                <div class="card mb-3 mx-auto" style="min-width: 375px; max-width: 420px;">
                    <div class="card-body">
                        <?php if ($ed['Director']) : ?>
                            <span class="badge text-bg-success float-end"><?= htmlspecialchars($ed['Director']) ?></span>
                        <?php endif; ?>
                        <div>
                            <strong><a href="<?= $base ?>/person_view.php?id=<?= urlencode($ed['IDIR']) ?>" class="text-decoration-none"><?= htmlspecialchars($ed['Name']) ?></a></strong>
                        </div>
                        <?php if ($ed['Title']) : ?>
                            <div class="text-body-secondary"><?= htmlspecialchars($ed['Title']) ?></div>
                        <?php endif; ?>
                        <?php renderInsightsBar($ed['Colors'] ?? ''); ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="row justify-content-center mx-lg-5">
        <!-- Sidebar -->
        <div class="col-lg-2">
            <div class="card sticky-top z-0 overflow-hidden" style="top: 65px; max-width: 310px;">
                <h2 class="h5 card-header">Teams</h2>
                <ul class="list-group list-group-flush">
                    <?php foreach ($teams as $team) : ?>
                        <?php if (!$team['is_branch'] || $team['id'] === 'ExecutiveDirector') {
                            continue;
                        } ?>
                        <li class="list-group-item">
                            <a href="#team-<?= htmlspecialchars($team['id']) ?>" class="text-decoration-none"><?= htmlspecialchars($team['name']) ?></a>
                            <span class="badge text-bg-secondary float-end"><?= count($teamMembers[$team['id']]) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <div class="card-footer small">
                    <a href="<?= $base ?>/teams.php?expand" class="text-decoration-none">Expand all</a>
                    &middot;
                    <a href="<?= $base ?>/teams.php" class="text-decoration-none">Collapse all</a>
                </div>
            </div>
        </div>

        <!-- Teams -->
        <div class="col" style="max-width: 1250px;">
            <?php foreach ($teams as $team) : ?>
                <?php
                // Skip non-branch teams and ED (shown separately above)
                if (!$team['is_branch'] || $team['id'] === 'ExecutiveDirector') {
                    continue;
                }
                $members = $teamMembers[$team['id']];
                $isOpen = $expandAll || $expandTeam === $team['id'];
                ?>

                <details class="mb-3 p-3 bg-secondary-subtle rounded" id="team-<?= $team['id'] ?>" <?= $isOpen ? 'open' : '' ?>>
                    <summary>
                        <span class="fs-4 text-primary-emphasis fw-semibold"><?= htmlspecialchars($team['name']) ?></span>
                        <span class="badge text-bg-secondary ms-2"><?= count($members) ?></span>
                    </summary>

                    <?php if (empty($members)) : ?>
                        <p class="text-body-secondary mt-3 mb-0">No active members in this team.</p>
                    <?php else : ?>
                        <div class="row g-2 mt-2">
                            <?php foreach ($members as $person) : ?>
                                <div class="col-xxl-4 col-xl-6 col-md-6">
                                    <div class="p-3 bg-body-tertiary rounded-3 person-card">
                                        <?php if ($person['Director']) : ?>
                                            <span class="badge text-bg-success float-end"><?= htmlspecialchars($person['Director']) ?></span>
                                        <?php endif; ?>

                                        <div>
                                            <strong><a href="<?= $base ?>/person_view.php?id=<?= urlencode($person['IDIR']) ?>" class="text-decoration-none"><?= htmlspecialchars($person['Name']) ?></a></strong>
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
