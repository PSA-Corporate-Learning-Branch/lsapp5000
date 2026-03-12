<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class DevelopmentPartnersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCreateDevelopmentPartner(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO development_partners (status, type, name, description, url, contact_name, contact_email)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $result = $stmt->execute(['active', 'consulting', 'New Partner', 'Description here', 'https://newpartner.com', 'Contact Name', 'contact@newpartner.com']);

        $this->assertTrue($result);

        $id = $this->db->lastInsertId();
        $stmt = $this->db->prepare("SELECT * FROM development_partners WHERE id = ?");
        $stmt->execute([$id]);
        $partner = $stmt->fetch();

        $this->assertEquals('New Partner', $partner['name']);
        $this->assertEquals('active', $partner['status']);
        $this->assertEquals('consulting', $partner['type']);
    }

    public function testReadDevelopmentPartner(): void
    {
        $stmt = $this->db->prepare("SELECT * FROM development_partners WHERE id = ?");
        $stmt->execute([1]);
        $partner = $stmt->fetch();

        $this->assertNotFalse($partner);
        $this->assertEquals('Test Dev Partner', $partner['name']);
        $this->assertEquals('active', $partner['status']);
        $this->assertEquals('jane@example.com', $partner['contact_email']);
    }

    public function testUpdateDevelopmentPartner(): void
    {
        $stmt = $this->db->prepare("UPDATE development_partners SET name = ?, status = ? WHERE id = ?");
        $stmt->execute(['Updated Partner', 'inactive', 1]);

        $stmt = $this->db->prepare("SELECT * FROM development_partners WHERE id = ?");
        $stmt->execute([1]);
        $partner = $stmt->fetch();

        $this->assertEquals('Updated Partner', $partner['name']);
        $this->assertEquals('inactive', $partner['status']);
    }

    public function testDeleteDevelopmentPartnerCascadesJunction(): void
    {
        // Verify junction record exists
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM courses_development_partners WHERE development_partner_id = ?");
        $stmt->execute([1]);
        $this->assertEquals(1, $stmt->fetch()['cnt']);

        // Delete the partner
        $this->db->exec("DELETE FROM development_partners WHERE id = 1");

        // Junction record should be cascade-deleted
        $stmt->execute([1]);
        $this->assertEquals(0, $stmt->fetch()['cnt']);
    }

    public function testLinkCourseToPartner(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO courses_development_partners (course_id, development_partner_id)
            VALUES (?, ?)
        ");
        $result = $stmt->execute(['COURSE002', 1]);
        $this->assertTrue($result);

        // Check the link exists
        $stmt = $this->db->prepare("
            SELECT dp.name, cdp.course_id
            FROM courses_development_partners cdp
            JOIN development_partners dp ON cdp.development_partner_id = dp.id
            WHERE cdp.course_id = ? AND cdp.development_partner_id = ?
        ");
        $stmt->execute(['COURSE002', 1]);
        $link = $stmt->fetch();

        $this->assertEquals('Test Dev Partner', $link['name']);
        $this->assertEquals('COURSE002', $link['course_id']);
    }

    public function testUniqueConstraintOnCoursePartnerLink(): void
    {
        // COURSE001 is already linked to partner 1 in the fixture
        $this->expectException(\PDOException::class);
        $this->db->exec("
            INSERT INTO courses_development_partners (course_id, development_partner_id)
            VALUES ('COURSE001', 1)
        ");
    }

    public function testFilterActivePartners(): void
    {
        $stmt = $this->db->query("SELECT * FROM development_partners WHERE status = 'active'");
        $active = $stmt->fetchAll();

        $this->assertCount(1, $active);
        $this->assertEquals('Test Dev Partner', $active[0]['name']);
    }

    public function testGetCoursesForPartner(): void
    {
        $stmt = $this->db->prepare("
            SELECT c.CourseID, c.CourseName
            FROM courses c
            JOIN courses_development_partners cdp ON c.CourseID = cdp.course_id
            WHERE cdp.development_partner_id = ?
        ");
        $stmt->execute([1]);
        $courses = $stmt->fetchAll();

        $this->assertCount(1, $courses);
        $this->assertEquals('COURSE001', $courses[0]['CourseID']);
    }

    public function testForeignKeyToNonExistentCourse(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("
            INSERT INTO courses_development_partners (course_id, development_partner_id)
            VALUES ('NONEXISTENT', 1)
        ");
    }

    public function testForeignKeyToNonExistentPartner(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("
            INSERT INTO courses_development_partners (course_id, development_partner_id)
            VALUES ('COURSE001', 999)
        ");
    }
}
