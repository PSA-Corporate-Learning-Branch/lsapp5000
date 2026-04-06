<?php

/**
 * Shared review form partial — wizard layout.
 *
 * Expects these variables to be set before including:
 *   $review      - array of current field values (empty array for create)
 *   $formAction  - 'create' or 'update'
 *   $courses     - array of active courses from DB
 *   $topics      - array of topic names
 *   $audiences   - array of audience names
 *   $partners    - array of partner names
 *   $reviewBase  - RESOURCE_REVIEW_BASE_PATH
 */

$resourceTypes = [
    'Corporate catalog course',
    'Course outside of corporate catalog',
    'Learn @ Work Week',
    'Webinar Recording',
    'Video',
    'Podcast',
    'Job Aid',
    'Resource website',
    'Curated Learning Pathway',
];

$deliveryMethods = ['Classroom', 'eLearning', 'Blended', 'Webinar', 'Curated Pathway'];

// Helper to get current value
$val = function (string $key, string $default = '') use ($review): string {
    return htmlspecialchars($review[$key] ?? $default);
};

$selected = function (string $key, string $option) use ($review): string {
    return ($review[$key] ?? '') === $option ? 'selected' : '';
};

$checked = function (string $key, string $option) use ($review): string {
    return ($review[$key] ?? '') === $option ? 'checked' : '';
};

$principles = [
    ['key' => 'principle_learner_centre', 'label' => '1. Place learners at the centre in the design and experience of learning'],
    ['key' => 'principle_business_priority', 'label' => '2. Be aligned with business priorities and goals'],
    ['key' => 'principle_available_jit', 'label' => '3. Be available and just-in-time for learners'],
    ['key' => 'principle_empower_growth', 'label' => '4. Empower our people to grow their career within the BCPS'],
    ['key' => 'principle_promote_connectedness', 'label' => '5. Promote connectedness to others and the BCPS desired culture'],
    ['key' => 'principle_anchor_content', 'label' => '6. Anchor on established content and frameworks'],
    ['key' => 'principle_encourage_reflection', 'label' => '7. Encourage active reflection and application to role for learners'],
];

$wizardSteps = [
    1 => 'Overview',
    2 => 'Priorities',
    3 => 'Alignment',
    4 => 'Improvement',
];

// On edit, start at step 1; JS will handle navigation
$currentStep = 1;
?>

<link href="<?= APP_BASE_PATH ?>/assets/css/stepper.css" rel="stylesheet">

<form method="post" action="<?= $reviewBase ?>/controller.php" id="review-wizard-form">
    <input type="hidden" name="action" value="<?= $formAction ?>">
    <?php if ($formAction === 'update') : ?>
        <input type="hidden" name="review_id" value="<?= $val('review_id') ?>">
    <?php endif; ?>
    <?= reviewCSRFField() ?>

    <!-- Stepper -->
    <nav aria-label="Wizard progress" class="stepper mb-4">
        <div class="stepper-mobile-label">Step <span id="step-current">1</span> of <?= count($wizardSteps) ?>: <span id="step-label"><?= htmlspecialchars($wizardSteps[1]) ?></span></div>
        <ol class="stepper-list">
            <?php foreach ($wizardSteps as $num => $label) : ?>
            <li class="stepper-step <?= $num === 1 ? 'active' : '' ?>" data-step="<?= $num ?>">
                <span class="stepper-circle" aria-hidden="true"><?= $num ?></span>
                <span class="stepper-label"><?= htmlspecialchars($label) ?></span>
            </li>
            <?php endforeach; ?>
        </ol>
    </nav>

    <!-- ═══════════════════════════════════════════════════════════ -->
    <!-- STEP 1: OVERVIEW                                           -->
    <!-- ═══════════════════════════════════════════════════════════ -->
    <div class="wizard-step" data-step="1">
        <div class="card">
            <div class="card-header">
                <h2 class="h5 mb-0">Resource Overview</h2>
            </div>
            <div class="card-body">
                <div class="row mb-3">
                    <div class="col-md-4">
                        <label for="resource_type" class="form-label fw-semibold">Resource Type</label>
                        <select name="resource_type" id="resource_type" class="form-select" required>
                            <option value="" disabled <?= empty($review['resource_type']) ? 'selected' : '' ?>>Please select&hellip;</option>
                            <?php foreach ($resourceTypes as $type) : ?>
                            <option value="<?= htmlspecialchars($type) ?>" <?= $selected('resource_type', $type) ?>>
                                <?= htmlspecialchars($type) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-8" id="course_id_wrapper"
                         <?php if (($review['resource_type'] ?? '') !== 'Corporate catalog course') :
                                ?>style="display:none"<?php
                         endif; ?>>
                        <label for="course_id" class="form-label fw-semibold">Link to Catalog Course</label>
                        <select name="course_id" id="course_id" class="form-select"
                                <?= ($review['resource_type'] ?? '') === 'Corporate catalog course' ? 'required' : '' ?>>
                            <option value="">Select a course&hellip;</option>
                            <?php foreach ($courses as $course) : ?>
                            <option value="<?= htmlspecialchars($course['CourseID']) ?>"
                                    data-name="<?= htmlspecialchars($course['CourseName'] ?? '') ?>"
                                    data-topic="<?= htmlspecialchars($course['Topics'] ?? '') ?>"
                                    data-audience="<?= htmlspecialchars($course['Audience'] ?? '') ?>"
                                    data-method="<?= htmlspecialchars($course['Method'] ?? '') ?>"
                                    data-partner="<?= htmlspecialchars($course['PartnerName'] ?? '') ?>"
                                    <?= ($review['course_id'] ?? '') === $course['CourseID'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($course['CourseName']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="resource_name" class="form-label fw-semibold">Resource Name</label>
                    <input type="text" name="resource_name" id="resource_name" class="form-control form-control-lg"
                           value="<?= $val('resource_name') ?>" required>
                </div>

                <div class="row mb-3">
                    <div class="col-md-4">
                        <label for="topic" class="form-label fw-semibold">Topic</label>
                        <select name="topic" id="topic" class="form-select">
                            <option value="">Please select&hellip;</option>
                            <?php foreach ($topics as $t) : ?>
                            <option value="<?= htmlspecialchars($t) ?>" <?= $selected('topic', $t) ?>><?= htmlspecialchars($t) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="delivery_method" class="form-label fw-semibold">Delivery Method</label>
                        <select name="delivery_method" id="delivery_method" class="form-select">
                            <option value="">Please select&hellip;</option>
                            <?php foreach ($deliveryMethods as $dm) : ?>
                            <option value="<?= htmlspecialchars($dm) ?>" <?= $selected('delivery_method', $dm) ?>><?= htmlspecialchars($dm) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="audience" class="form-label fw-semibold">Audience</label>
                        <select name="audience" id="audience" class="form-select">
                            <option value="">Please select&hellip;</option>
                            <?php foreach ($audiences as $a) : ?>
                            <option value="<?= htmlspecialchars($a) ?>" <?= $selected('audience', $a) ?>><?= htmlspecialchars($a) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row mb-3">
                    <div class="col-md-6">
                        <label for="resource_owner" class="form-label fw-semibold">Corporate Partner</label>
                        <select name="resource_owner" id="resource_owner" class="form-select">
                            <option value="">Please select&hellip;</option>
                            <?php foreach ($partners as $p) : ?>
                            <option value="<?= htmlspecialchars($p) ?>" <?= $selected('resource_owner', $p) ?>><?= htmlspecialchars($p) ?></option>
                            <?php endforeach; ?>
                            <option value="Other" <?= $selected('resource_owner', 'Other') ?>>Other</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="duration" class="form-label fw-semibold">Duration</label>
                        <input type="text" name="duration" id="duration" class="form-control"
                               value="<?= $val('duration') ?>" placeholder="e.g. 2 hours, self-paced">
                    </div>
                </div>

                <div class="mb-3">
                    <label for="learning_outcomes" class="form-label fw-semibold">Overall Learning Outcomes</label>
                    <div class="form-text mb-1">Top-level learning outcomes or competencies (max 7). Markdown supported.</div>
                    <textarea name="learning_outcomes" id="learning_outcomes" class="form-control" rows="4" data-easymde><?= $val('learning_outcomes') ?></textarea>
                </div>

                <div class="mb-0">
                    <label for="notes" class="form-label fw-semibold">Notes</label>
                    <div class="form-text mb-1">Expand on the outcomes with objectives learners will meet. Useful for overlap analysis.</div>
                    <textarea name="notes" id="notes" class="form-control" rows="4" data-easymde><?= $val('notes') ?></textarea>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════════ -->
    <!-- STEP 2: PRIORITIES AND IMPACT                              -->
    <!-- ═══════════════════════════════════════════════════════════ -->
    <div class="wizard-step" data-step="2" style="display:none">
        <div class="card">
            <div class="card-header">
                <h2 class="h5 mb-0">Priorities and Impact</h2>
            </div>
            <div class="card-body">
                <div class="mb-3">
                    <label for="learning_metric" class="form-label fw-semibold">What is the learning metric?</label>
                    <div class="form-text mb-1">Specific metrics used to measure success of this learning.</div>
                    <textarea name="learning_metric" id="learning_metric" class="form-control" rows="3" data-easymde><?= $val('learning_metric') ?></textarea>
                </div>

                <div class="mb-3">
                    <label for="measurable_outcomes" class="form-label fw-semibold">Measurable outcomes for the organization</label>
                    <div class="form-text mb-1">Organizational outcomes from the corporate plan or other priorities (not learning outcomes).</div>
                    <textarea name="measurable_outcomes" id="measurable_outcomes" class="form-control" rows="3" data-easymde><?= $val('measurable_outcomes') ?></textarea>
                </div>

                <div class="mb-3">
                    <label for="organizational_baseline" class="form-label fw-semibold">Current organizational measure baseline</label>
                    <textarea name="organizational_baseline" id="organizational_baseline" class="form-control" rows="3"><?= $val('organizational_baseline') ?></textarea>
                </div>

                <div class="mb-0">
                    <label for="support_changing_skills" class="form-label fw-semibold">Does this support changing skills needed of our employees? How?</label>
                    <textarea name="support_changing_skills" id="support_changing_skills" class="form-control" rows="3"><?= $val('support_changing_skills') ?></textarea>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════════ -->
    <!-- STEP 3: BCPS LEARNING PRINCIPLES                           -->
    <!-- ═══════════════════════════════════════════════════════════ -->
    <div class="wizard-step" data-step="3" style="display:none">
        <div class="card">
            <div class="card-header">
                <h2 class="h5 mb-0">BCPS Learning Principle Alignment</h2>
            </div>
            <div class="card-body">
                <p class="text-body-secondary">How does this resource align with the 7 BCPS learning principles? Select Yes or No, then provide supporting context.</p>

                <?php foreach ($principles as $principle) :
                    $key = $principle['key'];
                    $supportKey = $key . '_support';
                    ?>
                <div class="border rounded p-3 mb-3 bg-body-tertiary-subtle">
                    <div class="row">
                        <div class="col-md-5">
                            <div class="fw-semibold mb-2"><?= $principle['label'] ?></div>
                            <div class="d-flex gap-3">
                                <div class="form-check">
                                    <input type="radio" name="<?= $key ?>" id="<?= $key ?>_yes" value="Yes"
                                           class="form-check-input" <?= $checked($key, 'Yes') ?>>
                                    <label class="form-check-label" for="<?= $key ?>_yes">Yes</label>
                                </div>
                                <div class="form-check">
                                    <input type="radio" name="<?= $key ?>" id="<?= $key ?>_no" value="No"
                                           class="form-check-input" <?= $checked($key, 'No') ?>>
                                    <label class="form-check-label" for="<?= $key ?>_no">No</label>
                                </div>
                                <div class="form-check">
                                    <input type="radio" name="<?= $key ?>" id="<?= $key ?>_both" value="Yes &amp; No"
                                           class="form-check-input" <?= $checked($key, 'Yes & No') ?>>
                                    <label class="form-check-label" for="<?= $key ?>_both">Yes &amp; No</label>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-7">
                            <label for="<?= $supportKey ?>" class="form-label small">Supporting context</label>
                            <textarea name="<?= $supportKey ?>" id="<?= $supportKey ?>" class="form-control" rows="3"><?= $val($supportKey) ?></textarea>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>

                <div class="border rounded p-3 bg-body-tertiary-subtle">
                    <div class="fw-semibold mb-3">Overall alignment with BCPS learning principles:</div>
                    <?php
                    $percentOptions = [
                        25 => '25% &mdash; Significant work to align',
                        50 => '50% &mdash; Partially in alignment',
                        75 => '75% &mdash; Mostly in alignment',
                        100 => '100% &mdash; Completely in alignment',
                    ];
                    foreach ($percentOptions as $pctVal => $pctLabel) : ?>
                    <div class="form-check mb-2">
                        <input type="radio" name="principle_overall_percent" id="pct_<?= $pctVal ?>" value="<?= $pctVal ?>"
                               class="form-check-input" <?= $checked('principle_overall_percent', (string)$pctVal) ?>>
                        <label class="form-check-label" for="pct_<?= $pctVal ?>"><?= $pctLabel ?></label>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════════ -->
    <!-- STEP 4: CONTINUOUS IMPROVEMENT                             -->
    <!-- ═══════════════════════════════════════════════════════════ -->
    <div class="wizard-step" data-step="4" style="display:none">
        <div class="card">
            <div class="card-header">
                <h2 class="h5 mb-0">Continuous Improvement</h2>
            </div>
            <div class="card-body">
                <?php
                $yesNoQuestions = [
                    ['key' => 'meets_accessibility', 'label' => 'Is the learning currently meeting our accessibility standards?', 'detail' => 'meets_accessibility_detail'],
                    ['key' => 'missing_content', 'label' => 'Is there any key content or competency missing?', 'detail' => 'missing_content_detail'],
                    ['key' => 'reduces_risk', 'label' => 'Does offering this learning reduce risk to BCPS?', 'detail' => 'reduces_risk_detail'],
                    ['key' => 'significant_reach', 'label' => 'Does this reach a significant number of the intended audience?', 'detail' => 'significant_reach_detail'],
                ];
                foreach ($yesNoQuestions as $q) :
                    ?>
                <div class="row mb-3 border-bottom pb-3">
                    <div class="col-md-5">
                        <div class="fw-semibold mb-2"><?= $q['label'] ?></div>
                        <div class="d-flex gap-3">
                            <div class="form-check">
                                <input type="radio" name="<?= $q['key'] ?>" id="<?= $q['key'] ?>_yes" value="Yes"
                                       class="form-check-input" <?= $checked($q['key'], 'Yes') ?>>
                                <label class="form-check-label" for="<?= $q['key'] ?>_yes">Yes</label>
                            </div>
                            <div class="form-check">
                                <input type="radio" name="<?= $q['key'] ?>" id="<?= $q['key'] ?>_no" value="No"
                                       class="form-check-input" <?= $checked($q['key'], 'No') ?>>
                                <label class="form-check-label" for="<?= $q['key'] ?>_no">No</label>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-7">
                        <label for="<?= $q['detail'] ?>" class="form-label small">Please elaborate</label>
                        <textarea name="<?= $q['detail'] ?>" id="<?= $q['detail'] ?>" class="form-control" rows="3"><?= $val($q['detail']) ?></textarea>
                    </div>
                </div>
                <?php endforeach; ?>

                <!-- Recommended updates -->
                <div class="row mb-3 border-bottom pb-3">
                    <div class="col-md-5">
                        <div class="fw-semibold mb-2">What improvements do you recommend?</div>
                        <div class="d-flex gap-3">
                            <div class="form-check">
                                <input type="radio" name="recommended_updates" id="updates_critical" value="Critical Updates"
                                       class="form-check-input" <?= $checked('recommended_updates', 'Critical Updates') ?>>
                                <label class="form-check-label" for="updates_critical">Critical Updates</label>
                            </div>
                            <div class="form-check">
                                <input type="radio" name="recommended_updates" id="updates_time" value="If Time Allows"
                                       class="form-check-input" <?= $checked('recommended_updates', 'If Time Allows') ?>>
                                <label class="form-check-label" for="updates_time">If Time Allows</label>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-7">
                        <label for="recommended_updates_detail" class="form-label small">Please elaborate</label>
                        <textarea name="recommended_updates_detail" id="recommended_updates_detail" class="form-control" rows="3"><?= $val('recommended_updates_detail') ?></textarea>
                        <label for="uncompleted_update_risk" class="form-label small mt-2">Risk if critical updates are not completed</label>
                        <textarea name="uncompleted_update_risk" id="uncompleted_update_risk" class="form-control" rows="2"><?= $val('uncompleted_update_risk') ?></textarea>
                    </div>
                </div>

                <!-- Resource redirect -->
                <div class="row mb-0">
                    <div class="col-md-5">
                        <div class="fw-semibold mb-2">Is there an alternative resource if we stop offering this learning?</div>
                        <div class="d-flex gap-3">
                            <div class="form-check">
                                <input type="radio" name="resource_redirect" id="redirect_yes" value="Yes"
                                       class="form-check-input" <?= $checked('resource_redirect', 'Yes') ?>>
                                <label class="form-check-label" for="redirect_yes">Yes</label>
                            </div>
                            <div class="form-check">
                                <input type="radio" name="resource_redirect" id="redirect_no" value="No"
                                       class="form-check-input" <?= $checked('resource_redirect', 'No') ?>>
                                <label class="form-check-label" for="redirect_no">No</label>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-7">
                        <label for="resource_redirect_detail" class="form-label small">Please elaborate</label>
                        <textarea name="resource_redirect_detail" id="resource_redirect_detail" class="form-control" rows="3"><?= $val('resource_redirect_detail') ?></textarea>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Navigation -->
    <div class="d-flex gap-2 mt-4 mb-5">
        <button type="button" id="wizard-back" class="btn btn-outline-secondary btn-lg" style="display:none">
            <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back
        </button>
        <button type="button" id="wizard-next" class="btn btn-primary btn-lg">
            Next<i class="bi bi-arrow-right ms-1" aria-hidden="true"></i>
        </button>
        <button type="submit" name="submit_action" value="draft" id="wizard-save-draft" class="btn btn-secondary btn-lg" style="display:none">Save Draft</button>
        <button type="submit" name="submit_action" value="complete" id="wizard-complete" class="btn btn-success btn-lg" style="display:none">Mark Complete</button>
        <a href="<?= $reviewBase ?>/" class="btn btn-outline-secondary btn-lg ms-auto">Cancel</a>
    </div>
</form>

<!--
    Progressive enhancement:
    1. Wizard step navigation (show/hide sections, update stepper).
    2. Show/hide the "Link to Catalog Course" dropdown based on resource type.
    3. When a course is selected, populate overview fields and lock them.
    Gracefully degrades — without JS all steps are visible and the form submits normally.
-->
<script>
document.addEventListener('DOMContentLoaded', function () {
    // ── Wizard navigation ───────────────────────────────────────
    var allSteps = document.querySelectorAll('.wizard-step');
    var stepperItems = document.querySelectorAll('.stepper-step');
    var stepLabels = <?= json_encode($wizardSteps) ?>;
    var totalSteps = allSteps.length;
    var current = 1;

    var btnBack = document.getElementById('wizard-back');
    var btnNext = document.getElementById('wizard-next');
    var btnDraft = document.getElementById('wizard-save-draft');
    var btnComplete = document.getElementById('wizard-complete');
    var lblCurrent = document.getElementById('step-current');
    var lblStep = document.getElementById('step-label');

    // Show all steps on load if JS is working — they start hidden via style=""
    // We control visibility via JS so the no-JS fallback shows everything
    function showStep(n) {
        allSteps.forEach(function (el) {
            el.style.display = parseInt(el.dataset.step) === n ? '' : 'none';
        });
        stepperItems.forEach(function (el) {
            var s = parseInt(el.dataset.step);
            el.classList.toggle('active', s === n);
            el.classList.toggle('completed', s < n);
            // Update circle text
            var circle = el.querySelector('.stepper-circle');
            if (circle) {
                circle.innerHTML = s < n ? '&#10003;' : s;
            }
        });
        btnBack.style.display = n > 1 ? '' : 'none';
        btnNext.style.display = n < totalSteps ? '' : 'none';
        btnDraft.style.display = n === totalSteps ? '' : 'none';
        btnComplete.style.display = n === totalSteps ? '' : 'none';
        lblCurrent.textContent = n;
        lblStep.textContent = stepLabels[n] || '';
        window.scrollTo({top: 0, behavior: 'smooth'});
    }

    btnNext.addEventListener('click', function () {
        if (current < totalSteps) {
            current++;
            showStep(current);
        }
    });
    btnBack.addEventListener('click', function () {
        if (current > 1) {
            current--;
            showStep(current);
        }
    });

    // Allow clicking completed stepper circles to jump back
    stepperItems.forEach(function (el) {
        el.style.cursor = 'pointer';
        el.addEventListener('click', function () {
            var target = parseInt(el.dataset.step);
            if (target <= current) {
                current = target;
                showStep(current);
            }
        });
    });

    showStep(1);

    // ── Course linking (resource type / course selector) ────────
    var courseSelect = document.getElementById('course_id');
    var courseWrapper = document.getElementById('course_id_wrapper');
    var typeSelect = document.getElementById('resource_type');
    if (!courseSelect || !courseWrapper || !typeSelect) return;

    var CCC = 'Corporate catalog course';

    var managedFields = {
        resource_name:    document.getElementById('resource_name'),
        topic:            document.getElementById('topic'),
        delivery_method:  document.getElementById('delivery_method'),
        audience:         document.getElementById('audience'),
        resource_owner:   document.getElementById('resource_owner')
    };

    var savedValues = {};

    function lockField(el) {
        if (!el) return;
        el.setAttribute('readonly', '');
        if (el.tagName === 'SELECT') {
            el.disabled = true;
            var hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = el.name;
            hidden.value = el.value;
            hidden.className = 'course-link-hidden';
            el.parentNode.insertBefore(hidden, el.nextSibling);
        }
        el.classList.add('bg-body-secondary');
    }

    function unlockField(el) {
        if (!el) return;
        el.removeAttribute('readonly');
        if (el.tagName === 'SELECT') {
            el.disabled = false;
            var hidden = el.parentNode.querySelector('.course-link-hidden');
            if (hidden) hidden.remove();
        }
        el.classList.remove('bg-body-secondary');
    }

    function setSelectValue(el, value) {
        if (!el || !value) return;
        for (var i = 0; i < el.options.length; i++) {
            if (el.options[i].value === value) {
                el.selectedIndex = i;
                return;
            }
        }
    }

    function applyResourceType() {
        var isCCC = typeSelect.value === CCC;
        if (isCCC) {
            courseWrapper.style.display = '';
            courseSelect.setAttribute('required', '');
        } else {
            courseWrapper.style.display = 'none';
            courseSelect.removeAttribute('required');
            if (courseSelect.value !== '') {
                courseSelect.value = '';
                applyCourseLinking();
            }
        }
    }

    typeSelect.addEventListener('change', applyResourceType);

    function applyCourseLinking() {
        var opt = courseSelect.options[courseSelect.selectedIndex];
        var isLinked = courseSelect.value !== '';

        if (isLinked) {
            for (var key in managedFields) {
                if (managedFields[key] && !(key in savedValues)) {
                    savedValues[key] = managedFields[key].value;
                }
            }
            if (managedFields.resource_name && opt.dataset.name) {
                managedFields.resource_name.value = opt.dataset.name;
            }
            if (opt.dataset.topic) setSelectValue(managedFields.topic, opt.dataset.topic);
            if (opt.dataset.method) setSelectValue(managedFields.delivery_method, opt.dataset.method);
            if (opt.dataset.audience) setSelectValue(managedFields.audience, opt.dataset.audience);
            if (opt.dataset.partner) setSelectValue(managedFields.resource_owner, opt.dataset.partner);
            for (var k in managedFields) {
                lockField(managedFields[k]);
            }
        } else {
            for (var k2 in managedFields) {
                unlockField(managedFields[k2]);
            }
            for (var k3 in savedValues) {
                if (managedFields[k3]) {
                    if (managedFields[k3].tagName === 'SELECT') {
                        setSelectValue(managedFields[k3], savedValues[k3]);
                    } else {
                        managedFields[k3].value = savedValues[k3];
                    }
                }
            }
            savedValues = {};
        }
    }

    courseSelect.addEventListener('change', applyCourseLinking);
    applyResourceType();
    if (courseSelect.value !== '') {
        applyCourseLinking();
    }
});
</script>
<noscript>
<style>
    .wizard-step { display: block !important; margin-bottom: 2rem; }
    #wizard-back, #wizard-next { display: none !important; }
    #wizard-save-draft, #wizard-complete { display: inline-block !important; }
</style>
</noscript>
