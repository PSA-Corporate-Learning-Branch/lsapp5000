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
            'Name' => 'Trusted Name',
            'Email' => 'trusted@example.com',
            'Title' => 'Trusted Title',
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

        $this->assertSame('Trusted Name', $resolved['Name']);
        $this->assertSame('trusted@example.com', $resolved['Email']);
        $this->assertSame('Trusted Title', $resolved['Title']);
        $this->assertSame('Nick', $resolved['preferred_name']);
        $this->assertSame('555-0101', $resolved['Phone']);
        $this->assertNull($resolved['Status']);
        $this->assertNull($resolved['Role']);
        $this->assertNull($resolved['role_level']);
    }

    public function testAdminCanEditAdminFieldsButNotRoleLevelWithoutSuper(): void
    {
        $current = [
            'Name' => 'Trusted Name',
            'Email' => 'trusted@example.com',
            'Title' => 'Trusted Title',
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

        $this->assertSame('Admin Edit', $resolved['Name']);
        $this->assertSame('admin@example.com', $resolved['Email']);
        $this->assertSame('Admin Title', $resolved['Title']);
        $this->assertSame('Inactive', $resolved['Status']);
        $this->assertSame('Leaders', $resolved['Role']);
        $this->assertSame('Director', $resolved['Director']);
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
