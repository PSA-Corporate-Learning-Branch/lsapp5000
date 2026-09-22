<?php

/**
 * Shared by the class detail page and the Service Requests class picker.
 * @param array<string, mixed> $class
 */
function renderClassServiceRequestForm(array $class): void
{
    $base = APP_BASE_PATH;
    $isActive = $class['status'] === 'Active';
    $requestTypes = [
        'Cancel' => ['Cancellation', 'calendar-x'],
        'Date' => ['Date change', 'calendar-event'],
        'Venue' => ['Venue change', 'geo-alt-fill'],
        'Other' => ['Other', 'chat-square-text'],
    ];
    // if we're on class.php, add the htmx attributes for added functionality
    $currentPage = basename($_SERVER['SCRIPT_NAME']);
    $htmxAttributes = '';
    if ($currentPage == 'class.php') {
        $htmxAttributes = "hx-post=\"$base/class.php?id=" . urlencode($class['class_id']) . "\" hx-target=\"#class-requests-section\" hx-swap=\"outerHTML\"";
    }
    ?>
    <link rel="stylesheet" href="<?= $base ?>/assets/css/class-service-request.css">
    <form method="post" action="<?= $base ?>/class.php?id=<?= urlencode($class['class_id']) ?>"
        id="sr-form" class="class-sr-form" data-active="<?= $isActive ? 'true' : 'false' ?>"
        <?= $htmxAttributes ?>>
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_sr">

        <fieldset class="mb-3">
            <legend class="form-label small fw-semibold">What would you like to change?</legend>
            <div class="sr-type-options">
                <?php foreach ($requestTypes as $value => [$label, $icon]) : ?>
                    <label class="sr-type-option" for="sr-<?= strtolower($value) ?>">
                        <i class="bi bi-<?= $icon ?>" aria-hidden="true"></i>
                        <span class="small fw-semibold"><?= $label ?></span>
                        <input class="form-check-input" type="radio" name="RequestType" id="sr-<?= strtolower($value) ?>" value="<?= $value ?>" required>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <div class="sr-guidance alert alert-primary small py-2 mb-2" id="sr-guidance-cancel">
            Please state the reason for the cancellation.
        </div>
        <div class="sr-guidance alert alert-primary small py-2 mb-2" id="sr-guidance-date">
            <?php if ($isActive) : ?>
                After a class has been processed into ELM (is Active with an ITEM code), changing a start date requires cancelling the class and submitting a new service request for the new date.
            <?php else : ?>
                Please provide the new preferred date. If the class is already Active, a cancellation and new request will be needed instead.
            <?php endif; ?>
        </div>
        <div class="sr-guidance alert alert-primary small py-2 mb-2" id="sr-guidance-venue">
            We can change a venue within a city. If you need to change the city, please submit a cancellation request along with a new service request.
        </div>

        <div id="sr-fields">
            <div class="mb-2">
                <label for="sr-request" class="form-label small">Details</label>
                <textarea name="Request" id="sr-request" class="form-control form-control-sm" rows="3" required placeholder="Describe the change needed"></textarea>
            </div>
            <div class="mb-2">
                <label for="sr-scheduled" class="form-label small">Do not action until</label>
                <input type="date" name="Scheduled" id="sr-scheduled" class="form-control form-control-sm" aria-describedby="sr-scheduled-help">
                <div id="sr-scheduled-help" class="form-text small">Leave blank for ASAP</div>
            </div>
            <button type="submit" class="btn btn-sm btn-success w-100" id="sr-submit">Submit Request</button>
        </div>
    </form>
    <?php
}
