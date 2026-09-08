<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

class SurveySyncTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/survey_sync.php';
    }

    /**
     * #476 opened Sync Responses to every authenticated user. surveys/edit.php is
     * still requireAuth(1), so it may only ever be the fallback for someone who
     * can actually open it — otherwise "wait 60 seconds" arrives as a 403.
     */
    public function testReturnUrlFallsBackToAPageTheUserCanOpen(): void
    {
        $this->assertSame('/lsapp/surveys/', surveySyncReturnUrl('/lsapp', '', false, 7));
        $this->assertSame('/lsapp/surveys/edit.php?id=7', surveySyncReturnUrl('/lsapp', '', true, 7));
    }

    public function testCallerSuppliedReturnUrlWins(): void
    {
        $course = '/lsapp/course.php?id=COURSE001&tab=survey';
        $this->assertSame($course, surveySyncReturnUrl('/lsapp', $course, false, 7));
        $this->assertSame($course, surveySyncReturnUrl('/lsapp', $course, true, 7));
        $this->assertSame($course, surveySyncReturnUrl('/lsapp', "  $course  ", false, 7));
    }

    /**
     * The return_url arrives in a POST body, so it is attacker-controllable.
     * Anything not inside the app is discarded rather than followed.
     */
    public function testReturnUrlOutsideTheAppIsIgnored(): void
    {
        foreach (
            [
                'https://evil.example/steal',
                '//evil.example/steal',
                '/evil.example',
                '/lsappevil',
                'javascript:alert(1)',
            ] as $hostile
        ) {
            $this->assertSame(
                '/lsapp/surveys/',
                surveySyncReturnUrl('/lsapp', $hostile, false, 7),
                "Followed an off-app return_url: $hostile"
            );
        }
    }

    public function testFullSyncRequestDefaultsToFalseWhenModeIsMissing(): void
    {
        $this->assertFalse(isFullSurveySyncRequested([]));
        $this->assertFalse(isFullSurveySyncRequested(['sync' => 'responses']));
        $this->assertTrue(isFullSurveySyncRequested(['sync' => 'full']));
    }

    public function testQuestionRefreshRequiresPublishedVersion(): void
    {
        $this->assertFalse(shouldRefreshSurveyQuestions(null, 3, true));
        $this->assertFalse(shouldRefreshSurveyQuestions(['version' => 3], 3, false));
        $this->assertTrue(shouldRefreshSurveyQuestions(['version' => 3], 3, true));
        $this->assertTrue(shouldRefreshSurveyQuestions(['version' => 4], 3, false));
    }

    public function testExtractsChefsInputTypesAndSelectFallback(): void
    {
        $components = [
            [
                'type' => 'simplepanel',
                'key' => 'panel',
                'components' => [
                    [
                        'type' => 'simpletextfield',
                        'inputType' => 'text',
                        'key' => 'comment',
                        'label' => 'Comment',
                    ],
                    [
                        'type' => 'simpleradios',
                        'inputType' => 'radio',
                        'key' => 'rating',
                        'label' => 'Rating',
                        'values' => [
                            ['value' => 'good', 'label' => 'Good'],
                            ['value' => 'poor', 'label' => 'Poor'],
                        ],
                    ],
                    [
                        'type' => 'simplecheckboxes',
                        'inputType' => 'checkbox',
                        'key' => 'topics',
                        'label' => 'Topics',
                        'values' => [
                            ['value' => 'policy', 'label' => 'Policy'],
                            ['value' => 'process', 'label' => 'Process'],
                        ],
                    ],
                    [
                        'type' => 'simplecheckbox',
                        'inputType' => 'checkbox',
                        'key' => 'consent',
                        'label' => 'Consent',
                    ],
                    [
                        'type' => 'simpleselect',
                        'key' => 'delivery',
                        'label' => 'Delivery',
                        'data' => [
                            'values' => [
                                ['value' => 'online', 'label' => 'Online'],
                                ['value' => 'classroom', 'label' => 'Classroom'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $questions = [];
        extractSurveyQuestions($components, $questions);

        $this->assertSame('text', $questions['comment']['inputType']);
        $this->assertSame(['good' => 'Good', 'poor' => 'Poor'], $questions['rating']['values']);
        $this->assertTrue($questions['topics']['multiple']);
        $this->assertSame(['policy' => 'Policy', 'process' => 'Process'], $questions['topics']['values']);
        $this->assertFalse($questions['consent']['multiple']);
        $this->assertSame(
            ['checked' => 'Checked', 'not_checked' => 'Not checked'],
            $questions['consent']['values']
        );
        $this->assertSame('select', $questions['delivery']['inputType']);
        $this->assertSame(['online' => 'Online', 'classroom' => 'Classroom'], $questions['delivery']['values']);
        $this->assertArrayNotHasKey('panel', $questions);
    }

    public function testCompilesCheckboxBooleansGroupsAndMultipleSelects(): void
    {
        $questions = [
            'comment' => ['inputType' => 'text'],
            'rating' => ['inputType' => 'radio'],
            'topics' => ['inputType' => 'checkbox'],
            'consent' => ['inputType' => 'checkbox'],
            'delivery' => ['inputType' => 'select'],
        ];
        $responses = [
            ['response_json' => json_encode([
                'comment' => 'Useful course',
                'rating' => 'good',
                'topics' => ['policy' => true, 'process' => false],
                'consent' => false,
                'delivery' => ['online', 'classroom'],
            ])],
            ['response_json' => json_encode([
                'comment' => 'Clear examples',
                'rating' => 'poor',
                'topics' => ['policy' => true, 'process' => true],
                'consent' => true,
                'delivery' => ['online'],
            ])],
        ];

        $compiled = compileSurveyResponses($responses, $questions);

        $this->assertSame(['Useful course', 'Clear examples'], $compiled['comment']['values']);
        $this->assertSame(['good' => 1, 'poor' => 1], $compiled['rating']['values']);
        $this->assertSame(['policy' => 2, 'process' => 1], $compiled['topics']['values']);
        $this->assertSame(['not_checked' => 1, 'checked' => 1], $compiled['consent']['values']);
        $this->assertSame(['online' => 2, 'classroom' => 1], $compiled['delivery']['values']);
        $this->assertSame(2, $compiled['consent']['total']);
    }
}
