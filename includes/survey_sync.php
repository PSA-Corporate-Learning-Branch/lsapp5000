<?php

/**
 * Pure helpers shared by the survey sync endpoint and report.
 */

/**
 * Determine whether the submitted request asks to rebuild form metadata.
 *
 * @param array<string, mixed> $request
 */
function isFullSurveySyncRequested(array $request): bool
{
    return ($request['sync'] ?? '') === 'full';
}

/**
 * Where sync.php sends the user when it is finished.
 *
 * A caller that says where it came from goes back there — course.php posts a
 * return_url so a facilitator lands on the course they were reading. The
 * fallback has to depend on who is asking: the admin survey pages post no
 * return_url and expect to land back on surveys/edit.php, but that page is
 * requireAuth(1). Handing it to everyone else — which is what the rate-limit and
 * decrypt-failure branches used to do — turns the message they need into a 403
 * (#476).
 *
 * @param string $base      APP_BASE_PATH
 * @param string $returnUrl Caller-supplied return path. Ignored unless it points
 *                          inside the app, so this cannot become an open redirect.
 * @param bool   $isAdmin   Whether this user may open surveys/edit.php
 * @param int    $surveyId  Survey being synced, for the admin fallback
 */
function surveySyncReturnUrl(string $base, string $returnUrl, bool $isAdmin, int $surveyId): string
{
    $returnUrl = trim($returnUrl);
    if ($returnUrl !== '' && str_starts_with($returnUrl, $base . '/')) {
        return $returnUrl;
    }

    return $isAdmin ? "$base/surveys/edit.php?id=$surveyId" : "$base/surveys/";
}

/**
 * A form schema can only be refreshed when CHEFS has a published version.
 *
 * @param array<string, mixed>|null $publishedVersion
 */
function shouldRefreshSurveyQuestions(?array $publishedVersion, mixed $currentVersion, bool $fullSync): bool
{
    if ($publishedVersion === null) {
        return false;
    }

    return $fullSync || ($publishedVersion['version'] ?? 0) !== ($currentVersion ?? 0);
}

/**
 * Recursively extract reportable questions from a CHEFS form schema.
 *
 * @param array<int|string, array<string, mixed>>     $components
 * @param array<int|string, array<string, mixed>>     $map
 * @param-out array<int|string, array<string, mixed>> $map
 */
function extractSurveyQuestions(array $components, array &$map): void
{
    foreach ($components as $component) {
        $inputType = $component['inputType'] ?? '';
        $type = $component['type'] ?? '';
        $key = $component['key'] ?? '';

        if ($key !== '' && in_array($inputType, ['radio', 'text', 'checkbox'], true)) {
            $entry = [
                'label' => $component['label'] ?? $key,
                'inputType' => $inputType,
                'values' => [],
            ];

            if ($inputType === 'radio' || $inputType === 'checkbox') {
                foreach ($component['values'] ?? [] as $value) {
                    if (isset($value['value'], $value['label'])) {
                        $entry['values'][$value['value']] = $value['label'];
                    }
                }
            }

            // CHEFS gives both single booleans and checkbox groups the same
            // inputType. A single checkbox has no option list, so give it
            // explicit report labels and preserve the distinction in metadata.
            if ($inputType === 'checkbox') {
                $entry['multiple'] = !empty($entry['values']);
                if (!$entry['multiple']) {
                    $entry['values'] = [
                        'checked' => 'Checked',
                        'not_checked' => 'Not checked',
                    ];
                }
            }

            $map[$key] = $entry;
        } elseif ($key !== '' && in_array($type, ['simpleselect', 'simpleselectadvanced', 'select'], true)) {
            $entry = [
                'label' => $component['label'] ?? $key,
                'inputType' => 'select',
                'values' => [],
            ];
            $items = $component['data']['values'] ?? $component['values'] ?? [];
            foreach ($items as $value) {
                if (isset($value['value'], $value['label'])) {
                    $entry['values'][$value['value']] = $value['label'];
                }
            }
            $map[$key] = $entry;
        }

        // Recurse into nested components.
        if (!empty($component['components'])) {
            extractSurveyQuestions($component['components'], $map);
        }
        if (!empty($component['columns'])) {
            foreach ($component['columns'] as $column) {
                if (!empty($column['components'])) {
                    extractSurveyQuestions($column['components'], $map);
                }
            }
        }
        if (!empty($component['rows'])) {
            foreach ($component['rows'] as $row) {
                foreach ($row as $cell) {
                    if (!empty($cell['components'])) {
                        extractSurveyQuestions($cell['components'], $map);
                    }
                }
            }
        }
    }
}

/**
 * Compile stored CHEFS responses into the counts and text used by reports.
 *
 * @param array<int, array<string, mixed>>         $responses
 * @param array<string, array<string, mixed>>      $questions
 * @return array<string, array{total: int, values: array<int|string, int|string>}>
 */
function compileSurveyResponses(array $responses, array $questions): array
{
    $compiled = [];

    foreach ($responses as $row) {
        $responseJson = $row['response_json'] ?? '';
        if (!is_string($responseJson)) {
            continue;
        }
        $data = json_decode($responseJson, true);
        if (!is_array($data)) {
            continue;
        }

        foreach ($questions as $key => $question) {
            $value = $data[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            if (!isset($compiled[$key])) {
                $compiled[$key] = ['total' => 0, 'values' => []];
            }
            $compiled[$key]['total']++;

            $inputType = $question['inputType'] ?? '';
            if ($inputType === 'text') {
                if (is_scalar($value)) {
                    $compiled[$key]['values'][] = (string)$value;
                }
                continue;
            }

            if ($inputType === 'checkbox') {
                if (is_array($value)) {
                    foreach ($value as $responseKey => $responseValue) {
                        if (isSurveyCheckboxSelected($responseValue)) {
                            incrementSurveyResponseCount($compiled[$key]['values'], (string)$responseKey);
                        }
                    }
                } else {
                    $responseKey = isSurveyCheckboxSelected($value) ? 'checked' : 'not_checked';
                    incrementSurveyResponseCount($compiled[$key]['values'], $responseKey);
                }
                continue;
            }

            // Multiple selects are arrays even though single selects and radio
            // questions are scalar. Count both shapes without array-key errors.
            if (is_array($value)) {
                foreach ($value as $selectedValue) {
                    if (is_scalar($selectedValue)) {
                        incrementSurveyResponseCount($compiled[$key]['values'], (string)$selectedValue);
                    }
                }
            } elseif (is_scalar($value)) {
                incrementSurveyResponseCount($compiled[$key]['values'], (string)$value);
            }
        }
    }

    return $compiled;
}

function isSurveyCheckboxSelected(mixed $value): bool
{
    return in_array($value, [true, 1, '1', 'true'], true);
}

/**
 * @param array<int|string, int|string> $counts
 */
function incrementSurveyResponseCount(array &$counts, string $key): void
{
    $counts[$key] = (int)($counts[$key] ?? 0) + 1;
}
