<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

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
}
