<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class ApiClassesRequestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            UPDATE people
            SET role_level = CASE IDIR
                WHEN 'TEST001' THEN 0
                WHEN 'TEST002' THEN 1
                ELSE role_level
            END,
            Super = CASE IDIR
                WHEN 'TEST002' THEN '0'
                ELSE Super
            END
        ");
    }

    public function testGetClassReturnsExpandedCourseAndVenueFields(): void
    {
        $response = $this->requestPage(
            'api/classes.php',
            ['id' => 'CLASS001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );
        $body = json_decode($response['body'], true);
        $class = $body['data'] ?? [];

        $this->assertSame(200, $response['status']);
        $this->assertSame('CLASS001', $class['ClassID'] ?? null);
        $this->assertSame('Test Venue 1', $class['venue_name_full'] ?? null);
        $this->assertSame('Victoria', $class['venue_city_full'] ?? null);
    }

    public function testAdminCanCreateClassViaJsonPost(): void
    {
        $response = $this->requestPage(
            'api/classes.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'class-create-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'class-create-csrf'],
            [],
            'POST',
            json_encode([
                'CourseID' => 'COURSE001',
                'Status' => 'Active',
                'StartDate' => '2026-05-01',
                'EndDate' => '2026-05-02',
                'VenueID' => 1,
                'VenueName' => 'Test Venue 1',
                'VenueCity' => 'Victoria',
                'DeliveryMethod' => 'Classroom',
            ])
        );
        $body = json_decode($response['body'], true);
        $class = $body['data'] ?? [];

        $stored = $this->db->prepare("
            SELECT CourseID, CourseName, Status, VenueID, VenueName, VenueCity, DeliveryMethod, ModifiedBy
            FROM classes WHERE ClassID = ?
        ");
        $stored->execute([$class['ClassID'] ?? '']);
        $row = $stored->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertMatchesRegularExpression('/^COURSE001-\d{14}$/', $class['ClassID'] ?? '');
        $this->assertSame('COURSE001', $row['CourseID'] ?? null);
        $this->assertSame('Test Course 1', $row['CourseName'] ?? null);
        $this->assertSame('Victoria', $row['VenueCity'] ?? null);
        $this->assertSame('Classroom', $row['DeliveryMethod'] ?? null);
        $this->assertSame('TEST002', $row['ModifiedBy'] ?? null);
    }

    public function testAdminCanPatchClassFields(): void
    {
        $response = $this->requestPage(
            'api/classes.php',
            ['id' => 'CLASS002'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'class-patch-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'class-patch-csrf'],
            [],
            'PATCH',
            json_encode([
                'Status' => 'Completed',
                'VenueCity' => 'Kelowna',
                'Assigned' => 'TEST002',
            ])
        );
        $body = json_decode($response['body'], true);
        $row = $this->db->query("
            SELECT Status, VenueCity, Assigned, ModifiedBy
            FROM classes WHERE ClassID = 'CLASS002'
        ")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertSame('Completed', $body['data']['Status'] ?? null);
        $this->assertSame('Kelowna', $row['VenueCity'] ?? null);
        $this->assertSame('TEST002', $row['Assigned'] ?? null);
        $this->assertSame('TEST002', $row['ModifiedBy'] ?? null);
    }

    public function testDeleteClassSetsStatusCancelled(): void
    {
        $response = $this->requestPage(
            'api/classes.php',
            ['id' => 'CLASS003'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'class-delete-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'class-delete-csrf'],
            [],
            'DELETE'
        );
        $body = json_decode($response['body'], true);
        $status = $this->db->query("SELECT Status FROM classes WHERE ClassID = 'CLASS003'")->fetchColumn();

        $this->assertSame(200, $response['status']);
        $this->assertSame('Class set to Cancelled', $body['data']['message'] ?? null);
        $this->assertSame('Cancelled', $status);
    }
}
