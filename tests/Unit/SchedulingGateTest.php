<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class SchedulingGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['db'] = $this->db;
        require_once __DIR__ . '/../../includes/scheduling_gate.php';
    }

    public function testDefaultsToDisabled(): void
    {
        // Unset key => feature hidden. This is the whole point of the toggle.
        $this->assertFalse(schedulingIsEnabled());
    }

    public function testSetEnabledPersists(): void
    {
        schedulingSetEnabled(true);
        $this->assertTrue(schedulingIsEnabled());

        schedulingSetEnabled(false);
        $this->assertFalse(schedulingIsEnabled());
    }

    public function testOnlyExactlyOneEnablesIt(): void
    {
        require_once __DIR__ . '/../../includes/app_settings.php';
        setAppSetting(SCHEDULING_ENABLED_KEY, 'yes');
        $this->assertFalse(schedulingIsEnabled(), 'Only the string "1" should enable scheduling');

        setAppSetting(SCHEDULING_ENABLED_KEY, '0');
        $this->assertFalse(schedulingIsEnabled());

        setAppSetting(SCHEDULING_ENABLED_KEY, '1');
        $this->assertTrue(schedulingIsEnabled());
    }
}
