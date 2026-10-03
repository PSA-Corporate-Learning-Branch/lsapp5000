<?php

/**
 * Course Info "Key Details" grid (#509).
 *
 * A responsive grid of the course's classification, one card per taxonomy
 * term showing its name AND description (no badges). Blank terms — and the
 * "undefined" completion model — get a warning treatment. Topic and Audience
 * sit at the end; Hosting Platform lives in the sidebar Publishing group.
 *
 * courseKeyDetailsCards() is a pure function from the course row (plus its
 * completion model and technologies) to a card model; courseKeyDetailsLoad()
 * does the two lookups; one renderer draws every card. The six cards used to
 * be six hand-copied blocks of markup with a flag computed for each in
 * course.php.
 */

require_once __DIR__ . '/../helpers.php'; // docInfoIcon()
require_once __DIR__ . '/../completion_model_service.php';
require_once __DIR__ . '/../course_technology_service.php';
require_once __DIR__ . '/_offerings.php';

/**
 * @param array<string, mixed> $course The course row as course.php loads it (taxonomy names/descriptions joined in).
 * @return list<array<string, mixed>>
 */
function courseKeyDetailsLoad(PDO $db, array $course): array
{
    $model = !empty($course['completion_model'])
        ? getCompletionModelBySlug($db, (string)$course['completion_model'])
        : null;
    return courseKeyDetailsCards($course, $model ?: null, getCourseTechnologiesForCourse($db, (string)$course['course_id']));
}

/**
 * Card shape: key, label, icon, doc (?array{path, label}), warn (bool),
 * layout ('registration'|'link'|'plain'|'list'), values (list of
 * {name, href: ?string, description, tone: ''|'warning'}), codes (registration
 * identifiers: {label: ?string, value: ?string, copyLabel}), and empty
 * (?{title, text, tone: 'warning'|'muted'}) when there is nothing to show.
 *
 * @param array<string, mixed> $course
 * @param array<string, mixed>|null $model
 * @param list<array<string, mixed>> $technologies
 * @return list<array<string, mixed>>
 */
function courseKeyDetailsCards(array $course, ?array $model, array $technologies): array
{
    $notSet = static fn (string $what): array => ['title' => 'Not set', 'text' => "No {$what} recorded.", 'tone' => 'warning'];
    $value = static fn (string $name, ?string $href, mixed $description, string $tone = ''): array => [
        'name' => $name, 'href' => $href, 'description' => (string)($description ?? ''), 'tone' => $tone,
    ];
    $term = static function (string $key, string $label, string $icon, mixed $name, mixed $description, string $filter, string $what) use ($notSet, $value): array {
        $name = (string)($name ?? '');
        return [
            'key' => $key, 'label' => $label, 'icon' => $icon, 'doc' => null, 'warn' => $name === '', 'layout' => 'link',
            'values' => $name === '' ? [] : [$value($name, 'courses.php?' . $filter . '[]=' . urlencode($name), $description)],
            'codes' => [], 'empty' => $name === '' ? $notSet($what) : null,
        ];
    };

    // Registration: the platform, plus PSA Learning System identifiers.
    $platform = (string)($course['platform_name'] ?? $course['platform'] ?? '');
    $codes = [];
    if (($course['platform'] ?? '') === 'PSA Learning System') {
        $codes = [
            ['label' => null, 'value' => ($course['item_code'] ?? '') !== '' ? (string)$course['item_code'] : null, 'copyLabel' => 'Copy item code'],
            ['label' => 'Course ID', 'value' => ($course['elm_course_id'] ?? '') !== '' ? (string)$course['elm_course_id'] : null, 'copyLabel' => 'Copy course ID'],
        ];
    }
    $registration = $term('registration', 'Registration', 'bi-hdd-network', $platform, $course['platform_description'] ?? '', 'platforms', 'registration platform');
    $registration['layout'] = 'registration';
    $registration['codes'] = $platform === '' ? [] : $codes;

    // Completion: 'undefined' counts as unset but still shows its name.
    $completionUndefined = $model === null || ($model['slug'] ?? '') === 'undefined';
    $completion = [
        'key' => 'completion', 'label' => 'Completion', 'icon' => 'bi-mortarboard',
        'doc' => ['path' => 'docs/guides/completion-models.md', 'label' => 'About completion models'],
        'warn' => $completionUndefined, 'layout' => 'plain',
        'values' => $model === null ? [] : [$value((string)$model['name'], null, $model['description'] ?? '', $completionUndefined ? 'warning' : '')],
        'codes' => [], 'empty' => $model === null ? $notSet('completion model') : null,
    ];

    // Technologies: only "missing" for non-classroom delivery.
    $isClassroom = ($course['delivery_method_slug'] ?? '') === 'classroom';
    $techMissing = $technologies === [] && !$isClassroom;
    $techValues = array_map(static fn (array $t): array => $value((string)$t['name'], null, $t['description'] ?? ''), $technologies);
    $technologyCard = [
        'key' => 'technologies', 'label' => 'Technologies', 'icon' => 'bi-tools', 'doc' => null,
        'warn' => $techMissing, 'layout' => 'list', 'values' => $techValues, 'codes' => [],
        'empty' => $technologies !== [] ? null : ($techMissing
            ? $notSet('course technologies')
            : ['title' => '—', 'text' => 'Not typically used for classroom delivery.', 'tone' => 'muted']),
    ];

    return [
        $registration,
        $term('delivery', 'Delivery', 'bi-easel', $course['delivery_method_name'] ?? '', $course['delivery_method_description'] ?? '', 'delivery', 'delivery method'),
        $completion,
        $technologyCard,
        $term('topic', 'Topic', 'bi-bookmark', $course['topic'] ?? '', $course['topic_description'] ?? '', 'topics', 'topic'),
        $term('audience', 'Audience', 'bi-people', $course['audience'] ?? '', $course['audience_description'] ?? '', 'audiences', 'audience'),
    ];
}

/**
 * $ctx['offering'] is an optional slot: a self-paced course's current offering
 * (#441), drawn inside the Registration card beside the ELM codes it extends.
 *
 * @param list<array<string, mixed>> $cards
 * @param array{base: string, offering?: ?array{data: array<string, mixed>, courseId: string, csrfToken: string}} $ctx
 */
function courseKeyDetailsRender(array $cards, array $ctx): void
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $href = static fn (string $path): string => $e($ctx['base'] . '/' . $path);
    ?>
<div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-2 mb-3" data-pf-anchor="course-key-details">
    <?php foreach ($cards as $card) :
        $warn = $card['warn']; ?>
    <div class="col">
        <div class="card h-100 <?= $warn ? 'border-warning-subtle bg-warning-subtle' : '' ?>">
            <div class="card-body p-3">
                <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                    <span class="d-inline-flex align-items-center gap-2 text-uppercase small fw-semibold <?= $warn ? 'text-warning-emphasis' : 'text-body-secondary' ?>" style="letter-spacing:.03em;">
                        <i class="bi <?= $card['icon'] ?>" aria-hidden="true"></i><?= $e($card['label']) ?><?= $card['doc'] !== null ? docInfoIcon($card['doc']['path'], $card['doc']['label']) : '' ?>
                    </span>
                    <?php if ($warn) : ?>
                        <i class="bi bi-exclamation-triangle-fill text-warning-emphasis flex-shrink-0" title="Needs attention" aria-hidden="true"></i>
                    <?php endif; ?>
                </div>
                <?php if ($card['empty'] !== null) :
                    $muted = $card['empty']['tone'] === 'muted'; ?>
                    <div class="fw-semibold <?= $muted ? 'text-body-tertiary' : 'text-warning-emphasis' ?> mb-1"><?= $e($card['empty']['title']) ?></div>
                    <div class="small <?= $muted ? 'text-body-secondary' : 'text-warning-emphasis' ?> mb-0"><?= $e($card['empty']['text']) ?></div>
                <?php elseif ($card['layout'] === 'list') :
                    $lastIndex = array_key_last($card['values']);
                    foreach ($card['values'] as $index => $item) : ?>
                    <div class="<?= $index === $lastIndex ? 'mb-0' : 'mb-2' ?>">
                        <div class="fw-semibold"><?= $e($item['name']) ?></div>
                        <?php if ($item['description'] !== '') : ?>
                            <div class="text-body-secondary small"><?= $e($item['description']) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                <?php else :
                    $item = $card['values'][0];
                    $tone = $item['tone'] === 'warning' ? 'text-warning-emphasis' : 'text-body-secondary'; ?>
                    <?php if ($card['layout'] === 'registration') : ?>
                    <div class="mb-1 d-flex flex-wrap align-items-baseline gap-2">
                        <a href="<?= $href((string)$item['href']) ?>" class="fw-semibold text-body text-decoration-none"><?= $e($item['name']) ?></a>
                        <?php if ($card['codes']) : ?>
                            <span class="small text-body-secondary d-inline-flex flex-wrap align-items-baseline gap-1">
                                <?php foreach ($card['codes'] as $code) : ?>
                                    <?php if ($code['label'] !== null) : ?>
                                        <span class="ms-2"><?= $e($code['label']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($code['value'] !== null) : ?>
                                        <code class="text-body-emphasis"><?= $e($code['value']) ?></code>
                                        <copy-text copy-value="<?= $e($code['value']) ?>" aria-label="<?= $e($code['copyLabel']) ?>"></copy-text>
                                    <?php else : ?>
                                        <span class="text-warning-emphasis">not set</span>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </span>
                        <?php endif; ?>
                        <?php if ($item['description'] !== '') : ?>
                            <div class="text-body-secondary small mb-0"><?= $e($item['description']) ?></div>
                        <?php endif; ?>
                    </div>
                        <?php if (($ctx['offering'] ?? null) !== null) {
                            courseOfferingsRender($ctx['offering']['data'], [
                                'base' => $ctx['base'],
                                'courseId' => $ctx['offering']['courseId'],
                                'csrfToken' => $ctx['offering']['csrfToken'],
                            ]);
                        } ?>
                    <?php elseif ($item['href'] !== null) : ?>
                    <div class="fw-semibold mb-1"><a href="<?= $href($item['href']) ?>" class="text-body text-decoration-none"><?= $e($item['name']) ?></a></div>
                    <?php else : ?>
                    <div class="fw-semibold mb-1 <?= $item['tone'] === 'warning' ? 'text-warning-emphasis' : '' ?>"><?= $e($item['name']) ?></div>
                    <?php endif; ?>
                    <?php // Registration draws its description beside the platform, above. ?>
                    <?php if ($card['layout'] !== 'registration' && $item['description'] !== '') : ?>
                    <div class="<?= $card['layout'] === 'plain' ? 'small mb-0 ' . $tone : 'text-body-secondary small mb-0' ?>"><?= $e($item['description']) ?></div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
    <?php
}
