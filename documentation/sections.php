<?php

/**
 * Documentation sections admin (#344) — create/order sections, assign pages,
 * and scope each to teams. Scoping is surfacing on the landing, not access
 * control. Admin-only; thin dispatcher over documentation_section_service.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_section_service.php';
require_once __DIR__ . '/../includes/helpers.php';

requireAuth(1);

$base = APP_BASE_PATH;
$self = $base . '/documentation/sections.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = (string)($_POST['action'] ?? '');
    $sectionId = (int)($_POST['section_id'] ?? 0);
    $redirect = $self;
    $message = 'Unknown action.';
    $type = 'danger';

    if ($action === 'create_section') {
        $result = createDocumentationSection($db, (string)($_POST['name'] ?? ''), (string)($_POST['description'] ?? ''));
        $redirect = $result['ok'] ? ($self . '?section=' . $result['id']) : $self;
        $message = $result['ok'] ? 'Section created.' : (string)($result['message'] ?? 'Could not create the section.');
        $type = $result['ok'] ? 'success' : 'danger';
    } elseif ($action === 'update_section') {
        $result = updateDocumentationSection($db, $sectionId, (string)($_POST['name'] ?? ''), (string)($_POST['description'] ?? ''));
        $redirect = $self . '?section=' . $sectionId;
        $message = $result['ok'] ? 'Section updated.' : (string)($result['message'] ?? 'Could not update the section.');
        $type = $result['ok'] ? 'success' : 'danger';
    } elseif ($action === 'delete_section') {
        deleteDocumentationSection($db, $sectionId);
        $message = 'Section deleted.';
        $type = 'success';
    } elseif ($action === 'move_section') {
        $ids = array_map('intval', array_column(listDocumentationSections($db), 'id'));
        $pos = array_search($sectionId, $ids, true);
        $swap = ($_POST['dir'] ?? '') === 'up' ? $pos - 1 : $pos + 1;
        if ($pos !== false && $swap >= 0 && $swap < count($ids)) {
            [$ids[$pos], $ids[$swap]] = [$ids[$swap], $ids[$pos]];
            reorderDocumentationSections($db, $ids);
        }
        $message = 'Order updated.';
        $type = 'success';
    } elseif ($action === 'add_page') {
        addDocumentationSectionPage($db, $sectionId, (string)($_POST['doc_path'] ?? ''));
        $redirect = $self . '?section=' . $sectionId;
        $message = 'Page added to section.';
        $type = 'success';
    } elseif ($action === 'remove_page') {
        removeDocumentationSectionPage($db, $sectionId, (string)($_POST['doc_path'] ?? ''));
        $redirect = $self . '?section=' . $sectionId;
        $message = 'Page removed from section.';
        $type = 'success';
    } elseif ($action === 'set_teams') {
        setDocumentationSectionTeams($db, $sectionId, array_map('strval', (array)($_POST['team_ids'] ?? [])));
        $redirect = $self . '?section=' . $sectionId;
        $message = 'Team scope updated.';
        $type = 'success';
    }

    redirectWithFlash($redirect, $message, $type);
}

$flash = getFlash();
$sections = listDocumentationSections($db);
$selectedId = (int)($_GET['section'] ?? 0);
$selected = null;
foreach ($sections as $section) {
    if ((int)$section['id'] === $selectedId) {
        $selected = $section;
        break;
    }
}

$teams = $db->query('SELECT id, name, parent_team_id FROM teams ORDER BY sort_order, name')->fetchAll(PDO::FETCH_ASSOC);
$selectedPages = $selected ? getDocumentationSectionPages($db, $selectedId) : [];
$selectedTeamIds = $selected ? getDocumentationSectionTeams($db, $selectedId) : [];
$selectedTeamSet = array_flip($selectedTeamIds);

$sidebarActive = 'sections';
$page_title = 'Documentation Sections';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row gx-0">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <div class="col p-3 p-md-4">
            <button class="btn btn-outline-secondary app-sidebar-toggle mb-3" type="button"
                    data-sidebar-target="#docsSidebar" aria-expanded="true" aria-controls="docsSidebar"
                    aria-label="Toggle sidebar">
                <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
            </button>
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/documentation/">Documentation</a></li>
            <li class="breadcrumb-item active">Sections</li>
        </ol>
    </nav>

    <?php if ($flash) : ?>
        <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>"><?= htmlspecialchars($flash['message']) ?></div>
    <?php endif; ?>

    <div class="d-flex justify-content-between align-items-start mb-3">
        <div>
            <h1 class="h4 mb-1">Documentation sections</h1>
            <p class="text-body-secondary mb-0">
                Group pages into sections and scope them to teams. Sections are <strong>surfaced</strong> on the
                documentation landing by the viewer's team — nothing is hidden from search or direct links.
            </p>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Sections</h2></div>
                <?php if ($sections === []) : ?>
                    <div class="card-body text-body-secondary">No sections yet. Create one below.</div>
                <?php else : ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($sections as $i => $section) : ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center gap-2
                                       <?= (int)$section['id'] === $selectedId ? 'active' : '' ?>">
                                <a class="flex-grow-1 text-decoration-none <?= (int)$section['id'] === $selectedId ? 'text-white' : '' ?>"
                                   href="<?= $self ?>?section=<?= (int)$section['id'] ?>">
                                    <strong><?= htmlspecialchars($section['name']) ?></strong>
                                    <span class="small">· <?= (int)$section['page_count'] ?> page<?= (int)$section['page_count'] === 1 ? '' : 's' ?></span>
                                    <br>
                                    <?php if ($section['teams'] === []) : ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle">Everyone</span>
                                    <?php else : ?>
                                        <?php foreach ($section['teams'] as $teamName) : ?>
                                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle"><?= htmlspecialchars($teamName) ?></span>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </a>
                                <span class="d-flex gap-1">
                                    <form method="post" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="move_section">
                                        <input type="hidden" name="section_id" value="<?= (int)$section['id'] ?>">
                                        <input type="hidden" name="dir" value="up">
                                        <button class="btn btn-sm btn-outline-secondary" <?= $i === 0 ? 'disabled' : '' ?> aria-label="Move up">↑</button>
                                    </form>
                                    <form method="post" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="move_section">
                                        <input type="hidden" name="section_id" value="<?= (int)$section['id'] ?>">
                                        <input type="hidden" name="dir" value="down">
                                        <button class="btn btn-sm btn-outline-secondary" <?= $i === count($sections) - 1 ? 'disabled' : '' ?> aria-label="Move down">↓</button>
                                    </form>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <div class="card">
                <div class="card-header"><h2 class="h6 mb-0">New section</h2></div>
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="create_section">
                        <div class="mb-2">
                            <label for="new_name" class="form-label">Name</label>
                            <input type="text" class="form-control" id="new_name" name="name" required>
                        </div>
                        <div class="mb-2">
                            <label for="new_desc" class="form-label">Description <span class="text-body-secondary">(optional)</span></label>
                            <input type="text" class="form-control" id="new_desc" name="description">
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">Create section</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-7">
            <?php if (!$selected) : ?>
                <div class="card"><div class="card-body text-body-secondary">
                    Select a section to assign pages and scope it to teams.
                </div></div>
            <?php else : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0">Edit “<?= htmlspecialchars($selected['name']) ?>”</h2>
                        <form method="post" onsubmit="return confirm('Delete this section? Pages are not affected.');">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete_section">
                            <input type="hidden" name="section_id" value="<?= $selectedId ?>">
                            <button class="btn btn-sm btn-outline-danger">Delete</button>
                        </form>
                    </div>
                    <div class="card-body">
                        <form method="post" class="row g-2 align-items-end">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="update_section">
                            <input type="hidden" name="section_id" value="<?= $selectedId ?>">
                            <div class="col-md-5">
                                <label for="edit_name" class="form-label">Name</label>
                                <input type="text" class="form-control" id="edit_name" name="name"
                                       value="<?= htmlspecialchars($selected['name']) ?>" required>
                            </div>
                            <div class="col-md-5">
                                <label for="edit_desc" class="form-label">Description</label>
                                <input type="text" class="form-control" id="edit_desc" name="description"
                                       value="<?= htmlspecialchars((string)($selected['description'] ?? '')) ?>">
                            </div>
                            <div class="col-md-2">
                                <button class="btn btn-primary w-100">Save</button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-header"><h2 class="h6 mb-0">Pages in this section</h2></div>
                    <?php if ($selectedPages === []) : ?>
                        <div class="card-body text-body-secondary">No pages yet.</div>
                    <?php else : ?>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($selectedPages as $page) : ?>
                                <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                    <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($page['path']) ?>">
                                        <?= htmlspecialchars($page['title']) ?>
                                    </a>
                                    <form method="post" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="remove_page">
                                        <input type="hidden" name="section_id" value="<?= $selectedId ?>">
                                        <input type="hidden" name="doc_path" value="<?= htmlspecialchars($page['path']) ?>">
                                        <button class="btn btn-sm btn-outline-danger" aria-label="Remove page">Remove</button>
                                    </form>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <div class="card-body">
                        <form method="post" class="d-flex gap-2 align-items-end">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="add_page">
                            <input type="hidden" name="section_id" value="<?= $selectedId ?>">
                            <div class="flex-grow-1">
                                <?= docPickerField($db, [
                                    'name' => 'doc_path',
                                    'label' => 'Add a page',
                                    'submit_label' => 'Add page',
                                    'exclude' => array_column($selectedPages, 'path'),
                                ]) ?>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header"><h2 class="h6 mb-0">Team scope</h2></div>
                    <div class="card-body">
                        <p class="text-body-secondary small">
                            Leave all unchecked for <strong>Everyone</strong>. A checked team (and its sub-teams)
                            sees this section featured on their landing.
                        </p>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="set_teams">
                            <input type="hidden" name="section_id" value="<?= $selectedId ?>">
                            <div class="row">
                                <?php foreach ($teams as $team) : ?>
                                    <div class="col-md-6">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox"
                                                   name="team_ids[]" value="<?= htmlspecialchars($team['id']) ?>"
                                                   id="team_<?= htmlspecialchars($team['id']) ?>"
                                                   <?= isset($selectedTeamSet[$team['id']]) ? 'checked' : '' ?>>
                                            <label class="form-check-label" for="team_<?= htmlspecialchars($team['id']) ?>">
                                                <?= htmlspecialchars($team['name']) ?>
                                                <?php if ($team['parent_team_id']) : ?>
                                                    <span class="text-body-secondary small">(sub-team)</span>
                                                <?php endif; ?>
                                            </label>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <button type="submit" class="btn btn-primary btn-sm mt-2">Save team scope</button>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
        </div><!-- /.col -->
    </div><!-- /.row -->
</div><!-- /.container-fluid -->

<?php include __DIR__ . '/../includes/footer.php'; ?>
