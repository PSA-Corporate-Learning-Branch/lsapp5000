<?php

/**
 * Descriptions for the courses.php filter terms that have no database source (#450).
 *
 * Every other filter group is a taxonomy whose rows already carry a
 * `description` column — topics, delivery methods, completion models and
 * audiences all render straight from the database. The Status and Publishing
 * groups are the exception: their terms are literal values and column flags,
 * not taxonomy rows, so their descriptions are written here.
 *
 * These are deliberately written from the query predicates rather than from the
 * labels, because two of them do not mean what their label suggests.
 */

/**
 * Course status values offered as filters, keyed by the value submitted in
 * `status[]`. These are values of `courses.status` and combine as OR — ticking
 * two shows courses in either state.
 *
 * Covers all four values `courses.status` permits. Active is ticked by default
 * on a first visit; untick everything to see all statuses at once.
 *
 * @return array<string, string>
 */
function courseStatusFilterHelp(): array
{
    return [
        'Active' => 'The course is currently offered and appears in the catalogue. '
            . 'Ticked by default — untick every status to see them all at once.',
        'Inactive' => 'The course is no longer offered. The record is kept so its history — '
            . 'past classes, change requests and team — stays intact.',
        'Draft' => 'The course is still being built and is not offered yet.',
        'Requested' => 'Somebody has asked for this course through the course request form, '
            . 'but it has not been built yet.',
    ];
}

/**
 * The four independent flags that sit alongside Status.
 *
 * These are NOT statuses, and the difference matters: each one is a separate
 * query parameter that narrows the results (AND), where the statuses above
 * widen them (OR). Ticking "Open Access" does not add open-access courses to
 * what you are looking at — it removes everything that is not open access.
 *
 * Keyed by the filter's query parameter.
 *
 * @return array<string, array{label: string, text: string, doc: string}>
 */
function coursePublishingFilterHelp(): array
{
    return [
        'hub_include' => [
            'label' => 'LearningHUB',
            'text' => 'The course is currently published to the LearningHUB, the catalogue '
                . 'learners browse. Narrows the results rather than adding to them.',
            'doc' => 'docs/guides/data-sync.md',
        ],
        'open_access' => [
            'label' => 'Open Access',
            'text' => 'The course has opted in to Open Access, so its content can be opened '
                . 'with a shared access code instead of an ELM enrolment.',
            'doc' => 'docs/guides/open-access.md',
        ],
        'persistent' => [
            'label' => 'Persistent',
            'text' => 'Marked "Persist on HUB": if ELM stops listing the course it stays on the '
                . 'LearningHUB instead of being swept off. This only shields a course that is '
                . 'already published — it never publishes one.',
            'doc' => 'docs/guides/data-sync.md',
        ],
        'github' => [
            'label' => 'GitHub',
            'text' => 'The course has a linked GitHub repository holding its source content.',
            'doc' => 'docs/guides/course-repo-publishing.md',
        ],
    ];
}
