<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/validation.php';
require_once __DIR__ . '/../../includes/people_picker_service.php';

/**
 * Issue #108: peoplePickerField() renders a native <select> of scoped people
 * (value = people.id) wrapped in a <people-picker> custom element, which JS
 * progressively enhances into a searchable combobox. These tests lock the
 * server-rendered (no-JS) contract — the JS enhancement degrades to exactly this.
 */
class PeoplePickerFieldTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testRendersNativeSelectWithPeopleIds(): void
    {
        $html = peoplePickerField($this->db, ['name' => 'member_person', 'scope' => 'active', 'label' => 'New team member']);
        $this->assertStringContainsString('<select name="member_person"', $html);
        $this->assertStringContainsString('<option value="">Choose a person', $html);
        // option values are numeric people.id, not idir
        $this->assertStringContainsString('<option value="1">Test User 1', $html);
        $this->assertStringNotContainsString('value="TEST001"', $html);
    }

    public function testWrappedInPeoplePickerElementWithAddButton(): void
    {
        $html = peoplePickerField($this->db, ['name' => 'member_person']);
        $this->assertStringContainsString('<people-picker', $html);
        $this->assertStringContainsString('data-placeholder=', $html);
        $this->assertStringContainsString('data-pp-add', $html);
    }

    public function testNoNativeDatalist(): void
    {
        // The old double-dropdown bug: no <datalist>/list= anywhere.
        $html = peoplePickerField($this->db, ['name' => 'member_person']);
        $this->assertStringNotContainsString('<datalist', $html);
        $this->assertStringNotContainsString(' list="', $html);
    }

    public function testRequiredMarksSelectAndLabel(): void
    {
        $html = peoplePickerField($this->db, ['name' => 'member_person', 'required' => true]);
        $this->assertMatchesRegularExpression('/<select name="member_person"[^>]*\srequired/', $html);
        $this->assertStringContainsString('text-danger', $html);
    }

    public function testExternalAllowedNotRequiredAndExposesExternalFields(): void
    {
        // External-capable pickers must not require the select (external is an
        // alternative path); they expose the disclosure fields + their own submit.
        $html = peoplePickerField($this->db, [
            'name' => 'facilitator_person',
            'scope' => 'active',
            'allow_external' => true,
            'required' => true,
        ]);
        $this->assertDoesNotMatchRegularExpression('/<select name="facilitator_person"[^>]*\srequired/', $html);
        $this->assertStringContainsString('facilitator_person_ext_name', $html);
        $this->assertStringContainsString('facilitator_person_ext_email', $html);
        $this->assertStringContainsString('Add external person', $html);
    }

    public function testActiveScopeExcludesExternalsFromSelect(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status, email, is_external) VALUES ('ext-z', 'Zed External', 'Active', 'z@p.org', 1)");

        $without = peoplePickerField($this->db, ['name' => 'f', 'scope' => 'active']);
        $this->assertStringNotContainsString('Zed External', $without);

        $with = peoplePickerField($this->db, ['name' => 'f', 'scope' => 'active', 'allow_external' => true]);
        $this->assertStringContainsString('Zed External', $with);
    }

    public function testThrowsWithoutName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        peoplePickerField($this->db, []);
    }

    /**
     * Embedded mode (wizard step / edit form): the picker must NOT auto-submit on
     * selection and must NOT render its own Add button — the surrounding form owns
     * the submit. (#108)
     */
    public function testEmbeddedModeDisablesAutoSubmitAndOwnButton(): void
    {
        $html = peoplePickerField($this->db, [
            'name' => 'assign_to',
            'scope' => 'active',
            'auto_submit' => false,
            'show_submit' => false,
        ]);
        $this->assertStringContainsString('data-autosubmit="off"', $html);
        $this->assertStringNotContainsString('data-pp-add', $html);
    }

    public function testSelectedPreSelectsThatPersonsOption(): void
    {
        // Pre-selecting people.id 2 marks that option selected (current assignee
        // on an edit form), without affecting the others.
        $html = peoplePickerField($this->db, [
            'name' => 'assign_to',
            'scope' => 'active',
            'selected' => 2,
        ]);
        $this->assertMatchesRegularExpression('/<option value="2"[^>]*\sselected/', $html);
        $this->assertDoesNotMatchRegularExpression('/<option value="1"[^>]*\sselected/', $html);
    }

    public function testSelectedKeepsOutOfScopePersonInList(): void
    {
        // The current assignee on an edit form may fall OUTSIDE the picker scope —
        // e.g. they went Inactive after being assigned. The out-of-scope branch
        // must fetch and prepend them so the <select> still shows and pre-selects
        // them; otherwise opening the edit form silently drops the assignee on save.
        // (#108 review gap — the array_unshift branch was previously untested.)
        $this->db->exec("INSERT INTO people (idir, name, status) VALUES ('gonequiet', 'Gone Quiet', 'Inactive')");
        $inactiveId = (int)$this->db->query("SELECT id FROM people WHERE idir = 'gonequiet'")->fetchColumn();

        // Sanity: with no selection, an Inactive person is not in the active scope.
        $plain = peoplePickerField($this->db, ['name' => 'assign_to', 'scope' => 'active']);
        $this->assertStringNotContainsString('Gone Quiet', $plain);

        // With selected=<their id>, they must appear AND be the selected option —
        // 'Gone Quiet' can only be present via the out-of-scope fetch+prepend.
        $html = peoplePickerField($this->db, ['name' => 'assign_to', 'scope' => 'active', 'selected' => $inactiveId]);
        $this->assertStringContainsString('Gone Quiet', $html);
        $this->assertMatchesRegularExpression('/<option value="' . $inactiveId . '"[^>]*\sselected/', $html);
    }

    public function testNotRequiredPickerIsClearable(): void
    {
        // #293: a not-required single picker advertises data-clearable so the JS
        // combobox exposes a clear affordance and resets the <select> to empty —
        // restoring the "unassign" the native <option value=""> already allows.
        $html = peoplePickerField($this->db, ['name' => 'assign_to', 'scope' => 'active', 'selected' => 2]);
        $this->assertStringContainsString('data-clearable="1"', $html);
    }

    public function testRequiredPickerIsNotClearable(): void
    {
        $html = peoplePickerField($this->db, ['name' => 'assign_to', 'scope' => 'active', 'required' => true]);
        $this->assertStringNotContainsString('data-clearable', $html);
    }

    public function testExternalCapableRequiredPickerIsNotClearable(): void
    {
        // required=true means a value is mandatory even though the native select
        // isn't marked required (external is the alternative), so it must not be
        // clearable — the gate is the field's required intent, not the <select> attr.
        $html = peoplePickerField($this->db, ['name' => 'f', 'allow_external' => true, 'required' => true]);
        $this->assertStringNotContainsString('data-clearable', $html);
    }

    public function testDefaultModeKeepsAutoSubmitAndButton(): void
    {
        // The course.php/class.php add-and-swap pattern is unchanged by the new opts.
        $html = peoplePickerField($this->db, ['name' => 'member_person']);
        $this->assertStringNotContainsString('data-autosubmit="off"', $html);
        $this->assertStringContainsString('data-pp-add', $html);
    }

    public function testMultiPickerRendersRowsTemplateAndControls(): void
    {
        $html = peopleMultiPickerField($this->db, [
            'name' => 'facilitating',
            'scope' => 'active',
            'selected_ids' => [2],
            'blank_rows' => 1,
        ]);
        $this->assertStringContainsString('<people-multi', $html);
        $this->assertStringContainsString('name="facilitating[]"', $html);
        // The pre-filled row marks person 2 selected.
        $this->assertMatchesRegularExpression('/<option value="2"[^>]*\sselected/', $html);
        // Add control + a pristine row template + per-row remove buttons.
        $this->assertStringContainsString('data-pm-add', $html);
        $this->assertStringContainsString('pm-template', $html);
        $this->assertStringContainsString('data-pm-remove', $html);
        // Embedded rows: no auto-submit, no per-row Add button.
        $this->assertStringContainsString('data-autosubmit="off"', $html);
        $this->assertStringNotContainsString('data-pp-add', $html);
        // Rows carry their own remove button, so the single-picker clear (×) is
        // suppressed to avoid two remove affordances per row (#293).
        $this->assertStringNotContainsString('data-clearable', $html);
    }

    public function testMultiPickerThrowsWithoutName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        peopleMultiPickerField($this->db, []);
    }
}
