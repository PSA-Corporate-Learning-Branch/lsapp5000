<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class PersonEditHelperTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/person_edit_helpers.php';
    }

    public function testNonAdminCannotOverrideDirectoryManagedFields(): void
    {
        $current = [
            'name' => 'Trusted Name',
            'email' => 'trusted@example.com',
            'title' => 'Trusted Title',
        ];
        $post = [
            'name' => 'Tampered Name',
            'email' => 'tampered@example.com',
            'title' => 'Tampered Title',
            'preferred_name' => 'Nick',
            'phone' => '555-0101',
            'pronouns' => 'they/them',
        ];

        $resolved = resolveEditablePersonFields($post, $current, false, false);

        $this->assertSame('Trusted Name', $resolved['name']);
        $this->assertSame('trusted@example.com', $resolved['email']);
        $this->assertSame('Trusted Title', $resolved['title']);
        $this->assertSame('Nick', $resolved['preferred_name']);
        $this->assertSame('555-0101', $resolved['phone']);
        $this->assertNull($resolved['status']);
        $this->assertNull($resolved['role']);
        $this->assertNull($resolved['role_level']);
    }

    public function testAdminCanEditAdminFieldsButNotRoleLevelWithoutSuper(): void
    {
        $current = [
            'name' => 'Trusted Name',
            'email' => 'trusted@example.com',
            'title' => 'Trusted Title',
        ];
        $post = [
            'name' => 'Admin Edit',
            'email' => 'admin@example.com',
            'title' => 'Admin Title',
            'status' => 'Inactive',
            'role' => 'Leaders',
            'director' => 'Director',
            'role_level' => '2',
        ];

        $resolved = resolveEditablePersonFields($post, $current, true, false);

        $this->assertSame('Admin Edit', $resolved['name']);
        $this->assertSame('admin@example.com', $resolved['email']);
        $this->assertSame('Admin Title', $resolved['title']);
        $this->assertSame('Inactive', $resolved['status']);
        $this->assertSame('Leaders', $resolved['role']);
        $this->assertSame('Director', $resolved['director']);
        $this->assertNull($resolved['role_level']);
    }

    public function testSuperCanEditRoleLevel(): void
    {
        $resolved = resolveEditablePersonFields(['role_level' => '2'], [], true, true);
        $this->assertSame(2, $resolved['role_level']);
    }

    public function testProfilePhotoDimensionValidationRejectsOversizedImages(): void
    {
        $this->assertSame('Could not read image dimensions.', validateProfilePhotoDimensions(null));
        $this->assertSame('Image dimensions are too large.', validateProfilePhotoDimensions([7000, 1000]));
        $this->assertSame('Image dimensions are too large.', validateProfilePhotoDimensions([5000, 6000]));
        $this->assertSame('Image dimensions are too large.', validateProfilePhotoDimensions([6000, 5000]));
        $this->assertNull(validateProfilePhotoDimensions([1000, 1000]));
    }
}
