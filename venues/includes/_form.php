<?php

/**
 * Shared venue form for venues/create.php and venues/edit.php.
 *
 * A function rather than a bare include so its inputs are explicit and typed
 * instead of leaking in from the including page's scope.
 * City suggestions use a native <datalist> — no JavaScript.
 *
 * @param array<string, mixed>  $form          Field values, keyed by venue column
 * @param list<string>          $formErrors    Validation errors to show above the form
 * @param array<string, string> $regionChoices code => label, from venueRegionOptions()
 * @param list<string>          $cityChoices   Existing cities, offered as suggestions
 */
function renderVenueForm(
    array $form,
    array $formErrors,
    array $regionChoices,
    array $cityChoices,
    string $submitLabel,
    string $cancelUrl
): void {
    $fv = static fn (string $key): string => htmlspecialchars((string)($form[$key] ?? ''));
    $hasLegacyRegion = array_diff_key($regionChoices, VENUE_REGIONS) !== [];
    ?>
    <?php if (!empty($formErrors)) : ?>
    <div class="alert alert-danger" role="alert">
        <p class="fw-semibold mb-1">The venue was not saved:</p>
        <ul class="mb-0">
            <?php foreach ($formErrors as $error) : ?>
                <li><?= htmlspecialchars($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="post">
            <?= csrfField() ?>

            <fieldset class="mb-2">
                <legend class="h6 text-body-secondary mb-3">Location</legend>

                <div class="mb-3">
                    <label for="venue_name" class="form-label">Venue name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="venue_name" name="venue_name"
                           value="<?= $fv('venue_name') ?>" required maxlength="200">
                </div>

                <div class="mb-3">
                    <label for="address" class="form-label">Street address</label>
                    <input type="text" class="form-control" id="address" name="address"
                           value="<?= $fv('address') ?>" autocomplete="street-address">
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-5">
                        <label for="city" class="form-label">City <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="city" name="city" list="venue-city-options"
                               value="<?= $fv('city') ?>" required autocomplete="address-level2">
                        <datalist id="venue-city-options">
                            <?php foreach ($cityChoices as $cityChoice) : ?>
                                <option value="<?= htmlspecialchars($cityChoice) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    </div>
                    <div class="col-md-3">
                        <label for="state_province" class="form-label">Province</label>
                        <input type="text" class="form-control" id="state_province" name="state_province"
                               value="<?= $fv('state_province') ?>" maxlength="2" autocomplete="address-level1">
                    </div>
                    <div class="col-md-4">
                        <label for="zip_postal" class="form-label">Postal code</label>
                        <input type="text" class="form-control" id="zip_postal" name="zip_postal"
                               value="<?= $fv('zip_postal') ?>" maxlength="10" autocomplete="postal-code">
                    </div>
                </div>

                <div class="mb-3">
                    <label for="region" class="form-label">Region</label>
                    <select class="form-select" id="region" name="region"<?= $hasLegacyRegion ? ' aria-describedby="region-help"' : '' ?>>
                        <option value="">— Not set —</option>
                        <?php foreach ($regionChoices as $code => $label) : ?>
                            <option value="<?= htmlspecialchars($code) ?>" <?= (string)($form['region'] ?? '') === (string)$code ? 'selected' : '' ?>>
                                <?= htmlspecialchars($label) ?><?= isset(VENUE_REGIONS[$code]) ? ' (' . htmlspecialchars($code) . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($hasLegacyRegion) : ?>
                        <div id="region-help" class="form-text">
                            This venue has a legacy region code. You can keep it, or choose a current region.
                        </div>
                    <?php endif; ?>
                </div>
            </fieldset>

            <hr>

            <fieldset class="mb-2">
                <legend class="h6 text-body-secondary mb-3">Contact</legend>

                <div class="mb-3">
                    <label for="contact_name" class="form-label">Contact name</label>
                    <input type="text" class="form-control" id="contact_name" name="contact_name"
                           value="<?= $fv('contact_name') ?>">
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label for="business_phone" class="form-label">Phone</label>
                        <input type="tel" class="form-control" id="business_phone" name="business_phone"
                               value="<?= $fv('business_phone') ?>" autocomplete="tel">
                    </div>
                    <div class="col-md-6">
                        <label for="email" class="form-label">Email</label>
                        <input type="email" class="form-control" id="email" name="email"
                               value="<?= $fv('email') ?>" autocomplete="email">
                    </div>
                </div>
            </fieldset>

            <hr>

            <fieldset class="mb-3">
                <legend class="h6 text-body-secondary mb-3">Booking details</legend>

                <div class="mb-3">
                    <label for="cancellation_policy" class="form-label">Cancellation policy</label>
                    <textarea class="form-control" id="cancellation_policy" name="cancellation_policy" rows="3"><?= $fv('cancellation_policy') ?></textarea>
                </div>

                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="union_status" name="union_status" value="1"
                           <?= strtoupper((string)($form['union_status'] ?? '')) === 'TRUE' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="union_status">Unionized venue</label>
                </div>

                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="active" name="active" value="1"
                           aria-describedby="active-help"
                           <?= (int)($form['active'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <label class="form-check-label" for="active">Active</label>
                    <div id="active-help" class="form-text">Only active venues can be assigned to new classes.</div>
                </div>
            </fieldset>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary"><?= htmlspecialchars($submitLabel) ?></button>
                <a href="<?= htmlspecialchars($cancelUrl) ?>" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>
    <?php
}
