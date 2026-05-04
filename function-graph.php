<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;

// Load categories and functions with people counts
$functions = $db->query("
    SELECT f.id, f.category, f.name, f.description,
           COUNT(fp.person_id) as people_count
    FROM functions f
    LEFT JOIN functions_people fp ON f.id = fp.function_id
    GROUP BY f.id
    ORDER BY f.category, f.name
")->fetchAll(PDO::FETCH_ASSOC);

// Group by category
$categories = [];
foreach ($functions as $f) {
    $categories[$f['category']][] = $f;
}

// Load function-team links
$teamLinks = $db->query("
    SELECT ft.function_id, t.name as team_name, t.id as team_id
    FROM functions_teams ft
    JOIN teams t ON ft.team_id = t.id
    ORDER BY ft.function_id
")->fetchAll(PDO::FETCH_ASSOC);

$teamsByFunction = [];
foreach ($teamLinks as $tl) {
    $teamsByFunction[$tl['function_id']][] = $tl;
}

// Assign colors to categories
$catColors = [
    'Strategy and Planning' => '#0d6efd',
    'Corporate Learning Evaluation and Assessment' => '#6f42c1',
    'Learner Journey Management' => '#d63384',
    'Learning Development and Delivery' => '#fd7e14',
    'Learning Centre Operations' => '#198754',
    'Technology Support' => '#0dcaf0',
    'Coaching Services Operations' => '#dc3545',
];

// Layout: place category hubs in a circle, functions radiate outward
$catList = array_keys($categories);
$catCount = count($catList);
$centerX = 600;
$centerY = 500;
$hubRadius = 280;
$funcRadius = 160;
$svgW = 1200;
$svgH = 1000;

// Calculate hub positions
$hubs = [];
foreach ($catList as $i => $cat) {
    $angle = (2 * M_PI * $i / $catCount) - M_PI / 2;
    $hubs[$cat] = [
        'x' => $centerX + $hubRadius * cos($angle),
        'y' => $centerY + $hubRadius * sin($angle),
        'angle' => $angle,
        'color' => $catColors[$cat] ?? '#6c757d',
    ];
}

// Calculate function node positions
$funcNodes = [];
foreach ($categories as $cat => $funcs) {
    $hub = $hubs[$cat];
    $fCount = count($funcs);
    $spread = min(M_PI * 0.6, M_PI * 0.15 * $fCount);
    $baseAngle = $hub['angle'];

    foreach ($funcs as $j => $f) {
        $fAngle = $baseAngle - $spread / 2 + ($fCount > 1 ? $spread * $j / ($fCount - 1) : 0);
        $funcNodes[$f['id']] = [
            'x' => $hub['x'] + $funcRadius * cos($fAngle),
            'y' => $hub['y'] + $funcRadius * sin($fAngle),
            'name' => $f['name'],
            'category' => $cat,
            'people_count' => (int)$f['people_count'],
            'description' => $f['description'] ?? '',
            'color' => $hub['color'],
        ];
    }
}

$page_title = 'Function Graph';
include 'includes/header.php';
?>

<div class="container-fluid p-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb mb-0">
            <li class="breadcrumb-item"><a href="<?= $base ?>/function-map.php" class="text-decoration-none">Functions</a></li>
            <li class="breadcrumb-item active" aria-current="page">Graph View</li>
        </ol>
    </nav>

    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h4 mb-0">Function Graph<?= docInfoIcon('docs/guides/people-and-teams.md', 'About People and Teams') ?></h1>
        <a href="<?= $base ?>/function-map.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-list me-1" aria-hidden="true"></i>List View</a>
    </div>

    <p class="text-body-secondary mb-3">Each circle is a function, grouped by category. The larger the circle, the more people are assigned. Dashed lines connect functions that are handled by the same team &mdash; hover a function to see its connections across categories.</p>

    <!-- Legend -->
    <div class="d-flex flex-wrap gap-3 mb-3">
        <?php foreach ($catList as $cat) : ?>
        <div class="d-flex align-items-center gap-1">
            <span class="d-inline-block rounded-circle" style="width: 12px; height: 12px; background: <?= $hubs[$cat]['color'] ?>;" aria-hidden="true"></span>
            <span class="small text-body-secondary"><?= htmlspecialchars($cat) ?></span>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="border rounded bg-body-tertiary position-relative">
        <svg viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" class="w-100" style="min-height: 600px;"
             role="img" aria-label="Graph showing <?= count($functions) ?> organizational functions grouped by <?= $catCount ?> categories">

            <!-- Connections: hub to function nodes -->
            <?php foreach ($funcNodes as $fId => $fn) :
                $hub = $hubs[$fn['category']]; ?>
            <line x1="<?= round($hub['x']) ?>" y1="<?= round($hub['y']) ?>"
                  x2="<?= round($fn['x']) ?>" y2="<?= round($fn['y']) ?>"
                  stroke="<?= $fn['color'] ?>" stroke-opacity="0.25" stroke-width="1.5"
                  data-hub-link="<?= $fId ?>" />
            <?php endforeach; ?>

            <!-- Cross-links: functions sharing teams -->
            <?php
            $funcTeamSets = [];
            foreach ($teamsByFunction as $fId => $teams) {
                foreach ($teams as $t) {
                    $funcTeamSets[$t['team_id']][] = $fId;
                }
            }
            // Build adjacency map for JS
            $adjacency = [];
            $drawnLinks = [];
            foreach ($funcTeamSets as $teamId => $fIds) {
                if (count($fIds) < 2) {
                    continue;
                }
                for ($a = 0; $a < count($fIds); $a++) {
                    for ($b = $a + 1; $b < count($fIds); $b++) {
                        if (!isset($funcNodes[$fIds[$a]]) || !isset($funcNodes[$fIds[$b]])) {
                            continue;
                        }
                        $adjacency[$fIds[$a]][] = $fIds[$b];
                        $adjacency[$fIds[$b]][] = $fIds[$a];
                        // Only draw cross-category links
                        if ($funcNodes[$fIds[$a]]['category'] === $funcNodes[$fIds[$b]]['category']) {
                            continue;
                        }
                        $key = min($fIds[$a], $fIds[$b]) . '-' . max($fIds[$a], $fIds[$b]);
                        if (isset($drawnLinks[$key])) {
                            continue;
                        }
                        $drawnLinks[$key] = true;
                        $na = $funcNodes[$fIds[$a]];
                        $nb = $funcNodes[$fIds[$b]];
                        ?>
            <line x1="<?= round($na['x']) ?>" y1="<?= round($na['y']) ?>"
                  x2="<?= round($nb['x']) ?>" y2="<?= round($nb['y']) ?>"
                  stroke="currentColor" stroke-opacity="0.12" stroke-width="1" stroke-dasharray="4 4"
                  data-cross-link="<?= min($fIds[$a], $fIds[$b]) ?>-<?= max($fIds[$a], $fIds[$b]) ?>" />
                        <?php
                    }
                }
            }
            // Deduplicate adjacency
            foreach ($adjacency as &$arr) {
                $arr = array_values(array_unique($arr));
            }
            unset($arr);
            ?>

            <!-- Category hub nodes -->
            <?php foreach ($hubs as $cat => $hub) :
                $fCount = count($categories[$cat]);
                $hubR = 36 + $fCount * 2;
                // Short label for the hub
                $shortCat = match ($cat) {
                    'Strategy and Planning' => "Strategy\n& Planning",
                    'Corporate Learning Evaluation and Assessment' => "Evaluation\n& Assessment",
                    'Learner Journey Management' => "Learner\nJourney",
                    'Learning Development and Delivery' => "Development\n& Delivery",
                    'Learning Centre Operations' => "Centre\nOperations",
                    'Technology Support' => "Technology\nSupport",
                    'Coaching Services Operations' => "Coaching\nServices",
                    default => $cat,
                };
                $lines = explode("\n", $shortCat);
    ?>
            <g data-hub="<?= htmlspecialchars($cat) ?>">
                <circle cx="<?= round($hub['x']) ?>" cy="<?= round($hub['y']) ?>" r="<?= $hubR ?>"
                        fill="<?= $hub['color'] ?>" fill-opacity="0.15" stroke="<?= $hub['color'] ?>" stroke-width="2" />
                <?php foreach ($lines as $li => $line) : ?>
                <text x="<?= round($hub['x']) ?>" y="<?= round($hub['y']) + ($li - (count($lines) - 1) / 2) * 13 ?>"
                      text-anchor="middle" dominant-baseline="central"
                      fill="<?= $hub['color'] ?>" font-size="11" font-weight="600"><?= htmlspecialchars($line) ?></text>
                <?php endforeach; ?>
                <text x="<?= round($hub['x']) ?>" y="<?= round($hub['y']) + (count($lines) - 1) / 2 * 13 + 15 ?>"
                      text-anchor="middle" fill="<?= $hub['color'] ?>" font-size="9" opacity="0.7"><?= $fCount ?> functions</text>
            </g>
            <?php endforeach; ?>

            <!-- Function nodes -->
            <?php foreach ($funcNodes as $fId => $fn) :
                $nodeR = 12 + $fn['people_count'];
                $teams = $teamsByFunction[$fId] ?? [];
                $teamNames = array_map(fn($t) => $t['team_name'], $teams);
                $tooltip = $fn['name'];
                if ($fn['people_count'] > 0) {
                    $tooltip .= ' (' . $fn['people_count'] . ' people)';
                }
                if (!empty($teamNames)) {
                    $tooltip .= ' — ' . implode(', ', $teamNames);
                }
                ?>
            <g data-func-id="<?= $fId ?>" data-category="<?= htmlspecialchars($fn['category']) ?>">
                <a href="<?= $base ?>/function-map.php?id=<?= $fId ?>" aria-label="<?= htmlspecialchars($tooltip) ?>">
                    <circle cx="<?= round($fn['x']) ?>" cy="<?= round($fn['y']) ?>" r="<?= $nodeR ?>"
                            fill="<?= $fn['color'] ?>" fill-opacity="0.3" stroke="<?= $fn['color'] ?>" stroke-width="1.5">
                        <title><?= htmlspecialchars($tooltip) ?></title>
                    </circle>
                    <?php
                    // Label: position outward from hub
                    $hub = $hubs[$fn['category']];
                    $dx = $fn['x'] - $hub['x'];
                    $dy = $fn['y'] - $hub['y'];
                    $dist = sqrt($dx * $dx + $dy * $dy) ?: 1;
                    $labelX = $fn['x'] + ($dx / $dist) * ($nodeR + 4);
                    $labelY = $fn['y'] + ($dy / $dist) * ($nodeR + 4);
                    $anchor = $dx >= 0 ? 'start' : 'end';
                    ?>
                    <text x="<?= round($labelX) ?>" y="<?= round($labelY) ?>"
                          text-anchor="<?= $anchor ?>" dominant-baseline="central"
                          fill="currentColor" font-size="9" opacity="0.8"><?= htmlspecialchars($fn['name']) ?></text>
                </a>
                <?php if ($fn['people_count'] > 0) : ?>
                <text x="<?= round($fn['x']) ?>" y="<?= round($fn['y']) + 1 ?>"
                      text-anchor="middle" dominant-baseline="central"
                      fill="<?= $fn['color'] ?>" font-size="8" font-weight="bold"><?= $fn['people_count'] ?></text>
                <?php endif; ?>
            </g>
            <?php endforeach; ?>
        </svg>
        <div class="position-absolute top-0 end-0 m-2 btn-group-vertical" role="group" aria-label="Zoom controls">
            <button type="button" class="btn btn-sm btn-outline-secondary" id="zoom-in" aria-label="Zoom in"><i class="bi bi-zoom-in" aria-hidden="true"></i></button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="zoom-reset" aria-label="Reset zoom">1:1</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="zoom-out" aria-label="Zoom out"><i class="bi bi-zoom-out" aria-hidden="true"></i></button>
        </div>
    </div>

    <div class="mt-3 small text-body-secondary">
        <strong><?= count($functions) ?></strong> functions across <strong><?= $catCount ?></strong> categories. Click a function to view it in the list.
    </div>
</div>

<script>
// Progressive enhancement: zoom/pan and hover highlighting
(function() {
    const svg = document.querySelector('svg[role="img"]');
    if (!svg) return;

    // Zoom with scroll wheel
    let scale = 1, panX = 0, panY = 0, dragging = false, startX, startY;
    const vb = svg.viewBox.baseVal;
    const origVB = { x: vb.x, y: vb.y, w: vb.width, h: vb.height };

    function updateViewBox() {
        vb.x = origVB.x - panX;
        vb.y = origVB.y - panY;
        vb.width = origVB.w / scale;
        vb.height = origVB.h / scale;
    }

    document.getElementById('zoom-in').addEventListener('click', function() {
        scale = Math.min(4, scale * 1.3);
        updateViewBox();
    });
    document.getElementById('zoom-out').addEventListener('click', function() {
        scale = Math.max(0.5, scale / 1.3);
        updateViewBox();
    });
    document.getElementById('zoom-reset').addEventListener('click', function() {
        scale = 1; panX = 0; panY = 0;
        updateViewBox();
    });

    let moved = false;
    svg.addEventListener('mousedown', function(e) {
        if (e.button !== 0) return;
        dragging = true;
        moved = false;
        startX = e.clientX;
        startY = e.clientY;
        svg.style.cursor = 'grabbing';
    });

    window.addEventListener('mousemove', function(e) {
        if (!dragging) return;
        const rect = svg.getBoundingClientRect();
        const dx = (e.clientX - startX) * (origVB.w / scale) / rect.width;
        const dy = (e.clientY - startY) * (origVB.h / scale) / rect.height;
        if (Math.abs(e.clientX - startX) > 3 || Math.abs(e.clientY - startY) > 3) moved = true;
        panX += dx;
        panY += dy;
        startX = e.clientX;
        startY = e.clientY;
        updateViewBox();
    });

    window.addEventListener('mouseup', function() {
        dragging = false;
        svg.style.cursor = '';
    });

    // Prevent drag from triggering link clicks
    svg.addEventListener('click', function(e) {
        if (moved) { e.preventDefault(); moved = false; }
    }, true);

    // Connection map: which functions are linked via shared teams
    const adj = <?= json_encode(array_map('array_values', $adjacency)) ?>;

    const funcGroups = svg.querySelectorAll('g[data-func-id]');
    const hubGroups = svg.querySelectorAll('g[data-hub]');
    const hubLinks = svg.querySelectorAll('line[data-hub-link]');
    const crossLinks = svg.querySelectorAll('line[data-cross-link]');
    const allFadeable = [...funcGroups, ...hubGroups, ...hubLinks, ...crossLinks];

    let highlighted = false;

    svg.addEventListener('mouseover', function(e) {
        const g = e.target.closest('g[data-func-id]');
        if (!g) { const hub = e.target.closest('g[data-hub]'); if (hub) { highlightHub(hub.dataset.hub); return; } if (highlighted) resetHighlight(); return; }

        const fId = g.dataset.funcId;
        const connected = new Set([fId, ...(adj[fId] || []).map(String)]);
        highlighted = true;

        // Dim everything first
        allFadeable.forEach(el => el.style.opacity = '0.08');

        // Highlight connected function nodes and collect their categories
        const activeCats = new Set();
        funcGroups.forEach(fg => {
            if (connected.has(fg.dataset.funcId)) {
                fg.style.opacity = '1';
                activeCats.add(fg.dataset.category);
            }
        });

        // Highlight hubs for all categories that have a connected node
        hubGroups.forEach(hg => {
            if (activeCats.has(hg.dataset.hub)) hg.style.opacity = '1';
        });

        // Highlight hub-to-function lines for connected nodes
        hubLinks.forEach(l => {
            if (connected.has(l.dataset.hubLink)) { l.style.opacity = '0.5'; l.style.strokeWidth = '2.5'; }
        });

        // Highlight cross-links involving this node
        crossLinks.forEach(l => {
            const parts = l.dataset.crossLink.split('-');
            if (parts[0] === fId || parts[1] === fId) { l.style.opacity = '0.7'; l.style.strokeWidth = '2.5'; }
        });
    });

    function highlightHub(cat) {
        highlighted = true;
        allFadeable.forEach(el => el.style.opacity = '0.1');
        hubGroups.forEach(hg => { if (hg.dataset.hub === cat) hg.style.opacity = '1'; });
        funcGroups.forEach(fg => { if (fg.dataset.category === cat) fg.style.opacity = '1'; });
        hubLinks.forEach(l => {
            const fg = svg.querySelector('g[data-func-id="' + l.dataset.hubLink + '"]');
            if (fg && fg.dataset.category === cat) { l.style.opacity = '0.5'; l.style.strokeWidth = '2'; }
        });
    }

    function resetHighlight() {
        highlighted = false;
        allFadeable.forEach(el => { el.style.opacity = ''; el.style.strokeWidth = ''; });
    }

    svg.addEventListener('mouseleave', resetHighlight);

    // Keyboard: highlight on focus, clear on blur
    svg.addEventListener('focusin', function(e) {
        const g = e.target.closest('g[data-func-id]');
        if (!g) return;
        svg.dispatchEvent(new MouseEvent('mouseover', { bubbles: true, relatedTarget: g.querySelector('circle') }));
        // Trigger the same highlight by calling mouseover handler directly
        const fId = g.dataset.funcId;
        const connected = new Set([fId, ...(adj[fId] || []).map(String)]);
        highlighted = true;
        allFadeable.forEach(el => el.style.opacity = '0.08');
        const activeCats = new Set();
        funcGroups.forEach(fg => {
            if (connected.has(fg.dataset.funcId)) { fg.style.opacity = '1'; activeCats.add(fg.dataset.category); }
        });
        hubGroups.forEach(hg => { if (activeCats.has(hg.dataset.hub)) hg.style.opacity = '1'; });
        hubLinks.forEach(l => { if (connected.has(l.dataset.hubLink)) { l.style.opacity = '0.5'; l.style.strokeWidth = '2.5'; } });
        crossLinks.forEach(l => {
            const parts = l.dataset.crossLink.split('-');
            if (parts[0] === fId || parts[1] === fId) { l.style.opacity = '0.7'; l.style.strokeWidth = '2.5'; }
        });
    });
    svg.addEventListener('focusout', function(e) {
        if (!e.relatedTarget || !svg.contains(e.relatedTarget)) resetHighlight();
    });
})();
</script>

<?php include 'includes/footer.php'; ?>
