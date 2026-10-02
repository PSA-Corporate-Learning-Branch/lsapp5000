<?php

/**
 * Course links section of the course.php sidebar (#509).
 *
 * Same split as the notes section: a loader that owns the queries and a
 * renderer that only presents supplied data, shared by the full page and the
 * htmx links fragment. The link actions live in includes/course_service.php.
 *
 * Deliberate changes from the original inline section:
 *   - The section shows its result message. It never did, so on the htmx path
 *     a rejected link ("Invalid URL or path") vanished without a word.
 *   - A rejected add or edit stays open with what was typed (htmx path), so
 *     nothing has to be retyped.
 *   - Edit opens in a native <details> instead of an inline onclick toggle.
 */

require_once __DIR__ . '/../actor.php';
require_once __DIR__ . '/../helpers.php'; // isSafeExternalUrl()

/**
 * @return array{
 *     links: list<array{id: int, url: string, link_type_id: int, link_type_name: string, url_type: string, description: string, can_manage: bool}>,
 *     linkTypes: list<array{id: int, name: string, url_type: string}>
 * }
 */
function courseLinksLoad(PDO $db, string $courseId, Actor $actor): array
{
    $stmt = $db->prepare("
        SELECT cl.id, cl.url, cl.link_type_id, cl.description, cl.created_by_id,
               lt.name AS link_type_name, lt.url_type
        FROM courses_links cl
        LEFT JOIN link_types lt ON lt.id = cl.link_type_id
        WHERE cl.course_id = ?
        ORDER BY cl.sort_order, lt.display_order, lt.name
    ");
    $stmt->execute([$courseId]);

    $links = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $links[] = [
            'id' => (int)$row['id'],
            'url' => (string)$row['url'],
            'link_type_id' => (int)$row['link_type_id'],
            'link_type_name' => (string)($row['link_type_name'] ?? ''),
            'url_type' => (string)($row['url_type'] ?? 'url'),
            'description' => (string)($row['description'] ?? ''),
            // Display only — editCourseLink()/deleteCourseLink() enforce it.
            'can_manage' => ($row['created_by_id'] !== null && (int)$row['created_by_id'] === $actor->personId)
                || $actor->isAdmin(),
        ];
    }

    $types = [];
    $typeRows = $db->query("SELECT id, name, url_type FROM link_types ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($typeRows as $type) {
        $types[] = ['id' => (int)$type['id'], 'name' => (string)$type['name'], 'url_type' => (string)$type['url_type']];
    }

    return ['links' => $links, 'linkTypes' => $types];
}

/**
 * @param array{
 *     links: list<array{id: int, url: string, link_type_id: int, link_type_name: string, url_type: string, description: string, can_manage: bool}>,
 *     linkTypes: list<array{id: int, name: string, url_type: string}>
 * } $data
 * @param array{
 *     base: string, courseId: string, csrfToken: string, message: string, messageType: string,
 *     draft: ?array{link_id: int, link_type_id: int, url: string, description: string}
 * } $ctx
 */
function courseLinksRender(array $data, array $ctx): void
{
    $links = $data['links'];
    $postUrl = $ctx['base'] . '/course.php?id=' . urlencode($ctx['courseId']);
    $csrf = '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($ctx['csrfToken']) . '">';
    $draft = $ctx['draft'];
    $draftFor = static fn (int $linkId): ?array => ($draft !== null && $draft['link_id'] === $linkId) ? $draft : null;
    $typeOptions = static function (array $types, int $selected): string {
        $html = '';
        foreach ($types as $type) {
            $html .= '<option value="' . $type['id'] . '"' . ($type['id'] === $selected ? ' selected' : '') . '>'
                . htmlspecialchars($type['name']) . '</option>';
        }
        return $html;
    };
    ?>
<div id="course-links-section">
    <h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Links
        <?php if (count($links) > 0) : ?>
            <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($links) ?></span>
        <?php endif; ?>
    </h2>

    <?php if ($ctx['message'] !== '') : ?>
        <div class="alert alert-<?= htmlspecialchars($ctx['messageType']) ?> py-1 px-2 small mb-2" role="alert"><?= htmlspecialchars($ctx['message']) ?></div>
    <?php endif; ?>

    <?php foreach ($links as $link) :
        $typeName = $link['link_type_name'];
        $edit = $draftFor($link['id']) ?? [
            'link_type_id' => $link['link_type_id'], 'url' => $link['url'], 'description' => $link['description'],
        ];
        ?>
    <div class="mb-2 p-2 bg-body-secondary rounded">
        <div class="d-flex justify-content-between align-items-start">
            <div class="text-truncate">
                <?php if ($link['url_type'] === 'path') : ?>
                    <div class="fw-semibold small"><?= htmlspecialchars($typeName ?: 'Path') ?></div>
                    <code class="small text-break"><?= htmlspecialchars($link['url']) ?></code>
                <?php elseif (isSafeExternalUrl($link['url'])) : ?>
                    <a href="<?= htmlspecialchars($link['url']) ?>" target="_blank" rel="noopener" class="text-decoration-none fw-semibold small"><?= htmlspecialchars($typeName ?: 'Link') ?></a>
                <?php else : ?>
                    <span class="fw-semibold small"><?= htmlspecialchars($typeName ?: 'Link') ?></span>
                    <code class="small text-break"><?= htmlspecialchars($link['url']) ?></code>
                <?php endif; ?>
                <?php if ($link['description'] !== '') : ?>
                    <div class="text-body-secondary" style="font-size: 0.75rem;"><?= htmlspecialchars($link['description']) ?></div>
                <?php endif; ?>
            </div>
            <?php if ($link['can_manage']) : ?>
                <form method="post" action="<?= htmlspecialchars($postUrl) ?>" class="d-inline flex-shrink-0"
                      hx-post="<?= htmlspecialchars($postUrl) ?>" hx-target="#course-links-section" hx-swap="outerHTML">
                    <?= $csrf ?>
                    <input type="hidden" name="action" value="delete_link">
                    <input type="hidden" name="link_id" value="<?= $link['id'] ?>">
                    <button type="submit" class="btn btn-sm py-0 px-1 border-0 text-danger" aria-label="Delete link"><i class="bi bi-trash"></i></button>
                </form>
            <?php endif; ?>
        </div>
        <?php if ($link['can_manage']) : ?>
            <details class="mt-1"<?= $draftFor($link['id']) !== null ? ' open' : '' ?>>
                <summary class="small text-body-secondary"><i class="bi bi-pencil" aria-hidden="true"></i> Edit link</summary>
                <form method="post" action="<?= htmlspecialchars($postUrl) ?>" class="mt-1"
                      hx-post="<?= htmlspecialchars($postUrl) ?>" hx-target="#course-links-section" hx-swap="outerHTML">
                    <?= $csrf ?>
                    <input type="hidden" name="action" value="edit_link">
                    <input type="hidden" name="link_id" value="<?= $link['id'] ?>">
                    <select name="link_type_id" class="form-select form-select-sm mb-1" required aria-label="Link type">
                        <?= $typeOptions($data['linkTypes'], $edit['link_type_id']) ?>
                    </select>
                    <input type="text" name="url" class="form-control form-control-sm mb-1" value="<?= htmlspecialchars($edit['url']) ?>" placeholder="https://... or \\server\path" required aria-label="Link URL">
                    <input type="text" name="description" class="form-control form-control-sm mb-1" value="<?= htmlspecialchars($edit['description']) ?>" placeholder="Description (optional)" aria-label="Link description">
                    <button type="submit" class="btn btn-sm btn-primary">Save</button>
                </form>
            </details>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>

    <?php if (empty($links)) : ?>
        <p class="text-body-secondary small">No links yet.</p>
    <?php endif; ?>

    <?php $add = $draftFor(0); ?>
    <details<?= $add !== null ? ' open' : '' ?>>
        <summary class="btn btn-sm btn-outline-success w-100">Add a link</summary>
        <div class="p-2 mt-2 border rounded">
            <form method="post" action="<?= htmlspecialchars($postUrl) ?>"
                  hx-post="<?= htmlspecialchars($postUrl) ?>" hx-target="#course-links-section" hx-swap="outerHTML">
                <?= $csrf ?>
                <input type="hidden" name="action" value="add_link">
                <select name="link_type_id" class="form-select form-select-sm mb-1" required aria-label="Link type">
                    <option value="">-- Select Type --</option>
                    <?= $typeOptions($data['linkTypes'], $add['link_type_id'] ?? 0) ?>
                </select>
                <input type="text" name="url" class="form-control form-control-sm mb-1" value="<?= htmlspecialchars($add['url'] ?? '') ?>" placeholder="https://... or \\server\path" required aria-label="Link URL">
                <input type="text" name="description" class="form-control form-control-sm mb-1" value="<?= htmlspecialchars($add['description'] ?? '') ?>" placeholder="Description (optional)" aria-label="Link description">
                <button type="submit" class="btn btn-sm btn-success w-100">Add Link</button>
            </form>
        </div>
    </details>
</div><!-- /#course-links-section -->
    <?php
}
