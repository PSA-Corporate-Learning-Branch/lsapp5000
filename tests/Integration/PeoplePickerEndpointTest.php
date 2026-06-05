<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';

/**
 * Issue #108: the people picker search endpoint (components/people-search.php)
 * and the peoplePickerField() render helper.
 */
class PeoplePickerEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function htmxGet(array $get): string
    {
        return $this->renderPage(
            'components/people-search.php',
            $get,
            [],
            ['HTTP_HX_REQUEST' => 'true'],
            ['authenticated' => true, 'user_idir' => 'TEST001']
        );
    }

    public function testSearchReturnsMatchingChooseButtons(): void
    {
        $html = $this->htmxGet(['field' => 'member_person', 'scope' => 'active', 'member_person_q' => 'Test User 1']);
        $this->assertStringContainsString('action=choose', $html);
        $this->assertStringContainsString('Test User 1', $html);
        $this->assertStringContainsString('&id=1', $html);
    }

    public function testEmptyQueryReturnsNoResults(): void
    {
        $html = $this->htmxGet(['field' => 'member_person', 'scope' => 'active', 'member_person_q' => '']);
        $this->assertStringNotContainsString('action=choose', $html);
    }

    public function testEmptyQueryEmitsNoAnnouncement(): void
    {
        // Tabbing into the box (empty query) must not announce "0 people found".
        $html = $this->htmxGet(['field' => 'member_person', 'scope' => 'active', 'member_person_q' => '']);
        $this->assertStringNotContainsString('people found', $html);
        $this->assertStringNotContainsString('a11y-live', $html);
    }

    public function testChooseClearsStaleSearchInput(): void
    {
        // After a pick the search box is OOB-cleared so it doesn't compete with the chip.
        $html = $this->htmxGet(['field' => 'member_person', 'action' => 'choose', 'id' => '1']);
        $this->assertStringContainsString('id="pp-member_person-q"', $html);
        // the re-emitted input is value-cleared and OOB-swapped
        $this->assertMatchesRegularExpression('/id="pp-member_person-q"[^>]*hx-swap-oob="true"/', $html);
    }

    public function testChooseChipChangeButtonTakesFocus(): void
    {
        $html = $this->htmxGet(['field' => 'member_person', 'action' => 'choose', 'id' => '1']);
        $this->assertStringContainsString('autofocus', $html);
        $this->assertStringContainsString('Change person', $html);
    }

    public function testChooseSetsHiddenPersonId(): void
    {
        $html = $this->htmxGet(['field' => 'member_person', 'action' => 'choose', 'id' => '1']);
        $this->assertStringContainsString('name="member_person"', $html);
        $this->assertStringContainsString('id="pp-member_person-value"', $html);
        $this->assertStringContainsString('value="1"', $html);
        $this->assertStringContainsString('hx-swap-oob="true"', $html);
        // chip shows the name
        $this->assertStringContainsString('Test User 1', $html);
    }

    public function testClearResetsSelection(): void
    {
        $html = $this->htmxGet(['field' => 'member_person', 'action' => 'clear']);
        $this->assertStringContainsString('id="pp-member_person-value"', $html);
        $this->assertStringContainsString('value=""', $html);
    }

    public function testExternalPersonHiddenUnlessAllowed(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status, email, is_external) VALUES ('ext-abc', 'Ext Person', 'Active', 'ext@p.org', 1)");

        $without = $this->htmxGet(['field' => 'f', 'scope' => 'active', 'allow_external' => '0', 'f_q' => 'Ext Person']);
        $this->assertStringNotContainsString('Ext Person', $without);

        $with = $this->htmxGet(['field' => 'f', 'scope' => 'active', 'allow_external' => '1', 'f_q' => 'Ext Person']);
        $this->assertStringContainsString('Ext Person', $with);
        $this->assertStringContainsString('external', $with);
    }

    // ── peoplePickerField() render (the double-dropdown regression) ──────────

    public function testFieldRendersNoNativeDatalist(): void
    {
        $html = peoplePickerField($this->db, ['name' => 'member_person', 'scope' => 'active', 'label' => 'New team member']);
        // The native datalist (cause of the double dropdown) must be gone.
        $this->assertStringNotContainsString('<datalist', $html);
        $this->assertStringNotContainsString(' list="', $html);
        // The htmx results container survives.
        $this->assertStringContainsString('id="pp-member_person-results"', $html);
    }

    public function testFieldRendersNoscriptSelectWithPeopleIds(): void
    {
        $html = peoplePickerField($this->db, ['name' => 'member_person', 'scope' => 'active', 'label' => 'New team member', 'required' => true]);
        $this->assertStringContainsString('<noscript>', $html);
        $this->assertStringContainsString('<select name="member_person"', $html);
        // empty placeholder option so a no-JS user can't silently submit the first person
        $this->assertStringContainsString('<option value="">Choose a person', $html);
        // option values are numeric people.id, not idir
        $this->assertStringContainsString('<option value="1">Test User 1', $html);
        $this->assertStringNotContainsString('value="TEST001"', $html);
        // required is enforceable no-JS (placeholder + required) for a non-external picker
        $this->assertMatchesRegularExpression('/<select name="member_person"[^>]*\srequired/', $html);
    }

    public function testFieldNoscriptSelectNotRequiredWhenExternalAllowed(): void
    {
        // External-capable pickers must not require the select (external is an
        // alternative path); a required select at the placeholder would block it.
        $html = peoplePickerField($this->db, ['name' => 'facilitator_person', 'scope' => 'active', 'allow_external' => true, 'required' => true]);
        $this->assertDoesNotMatchRegularExpression('/<select name="facilitator_person"[^>]*\srequired/', $html);
        $this->assertStringContainsString('facilitator_person_ext_email', $html);
    }

    public function testFieldTextInputHasNoNativeRequired(): void
    {
        $html = peoplePickerField($this->db, ['name' => 'member_person', 'required' => true]);
        // the search box is not the value — it must never carry native required
        $this->assertDoesNotMatchRegularExpression('/id="pp-member_person-q"[^>]*\srequired(?!=)/', $html);
        // requiredness is signalled visually on the label instead
        $this->assertStringContainsString('text-danger', $html);
    }
}
