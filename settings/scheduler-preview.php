<?php

/**
 * htmx preview endpoint for the scheduled-tasks editor.
 *
 * Renders a small fragment summarising a cron expression: validation status,
 * a human description, frequency badge, and the next few firing times.
 * Used by settings/scheduler.php to give live feedback as admins type.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/scheduler.php';

requireAuth(true);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

$schedule = trim((string)($_GET['schedule'] ?? ''));

?>
<div id="schedule-preview" class="border rounded p-3 bg-body-tertiary">
<?php if ($schedule === '') : ?>
    <div class="text-body-secondary small mb-0">
        Enter a 5-field cron expression to preview when this task will run.
    </div>
<?php else :
    $error = validateCronSchedule($schedule);
    if ($error) : ?>
    <div class="d-flex align-items-start gap-2 mb-0">
        <i class="bi bi-exclamation-triangle-fill text-warning fs-5"></i>
        <div>
            <div class="fw-semibold">Won't save</div>
            <div class="small text-body-secondary"><?= htmlspecialchars($error) ?></div>
        </div>
    </div>
        <?php
    else :
        $description = describeCronSchedule($schedule);
        $runsPerDay = cronRunsPerDay($schedule);
        $warning = warnCronSchedule($schedule);
        $nextRuns = nextRunTimes($schedule, new DateTimeImmutable(), 5);
        ?>
    <div class="d-flex align-items-center gap-2 mb-2">
        <i class="bi bi-check-circle-fill text-success"></i>
        <strong class="me-2"><?= htmlspecialchars($description) ?></strong>
        <?php if ($runsPerDay >= 1) : ?>
            <span class="badge <?= $runsPerDay > 24 ? 'bg-warning-subtle text-warning-emphasis' : 'bg-secondary-subtle text-body-emphasis' ?>">
                <?= (int)$runsPerDay ?>x/day
            </span>
        <?php else : ?>
            <span class="badge bg-secondary-subtle text-body-emphasis">Less than daily</span>
        <?php endif; ?>
        <code class="ms-auto small text-body-secondary"><?= htmlspecialchars($schedule) ?></code>
    </div>
        <?php if ($warning) : ?>
        <div class="alert alert-warning small py-2 mb-2">
            <i class="bi bi-exclamation-triangle"></i>
            <?= htmlspecialchars($warning) ?>
        </div>
        <?php endif; ?>
    <div class="small text-body-secondary mb-1">Next runs:</div>
    <ul class="list-unstyled small mb-0 font-monospace">
        <?php foreach ($nextRuns as $i => $run) :
            $formatted = $run->format('D, M j — H:i');
            $iso = $run->format('Y-m-d H:i');
            ?>
        <li class="d-flex gap-2">
            <span class="text-body-secondary"><?= $i === 0 ? '→' : '·' ?></span>
            <span><?= htmlspecialchars($formatted) ?></span>
            <span class="text-body-secondary ms-auto"><?= htmlspecialchars($iso) ?></span>
        </li>
        <?php endforeach; ?>
    </ul>
        <?php
    endif;
endif;
?>
</div>
