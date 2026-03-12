<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class CsvImportTest extends TestCase
{
    private string $testDataDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDataDir = __DIR__ . '/../fixtures/csv/';

        if (!is_dir($this->testDataDir)) {
            mkdir($this->testDataDir, 0777, true);
        }

        $this->createTestCsvFiles();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->testDataDir)) {
            $files = glob($this->testDataDir . '*.csv');
            foreach ($files as $file) {
                unlink($file);
            }
            rmdir($this->testDataDir);
        }

        parent::tearDown();
    }

    private function createTestCsvFiles(): void
    {
        file_put_contents(
            $this->testDataDir . 'people.csv',
            "IDIR,Role,Name,Email,Status\n" .
            "CSV001,Instructor,CSV Test User 1,csv1@test.com,Active\n" .
            "CSV002,Admin,CSV Test User 2,csv2@test.com,Inactive\n"
        );

        file_put_contents(
            $this->testDataDir . 'venues.csv',
            "VenueID,VenueName,City,Active\n" .
            "101,CSV Venue 1,Victoria,Active\n" .
            "102,CSV Venue 2,Vancouver,Inactive\n"
        );

        file_put_contents(
            $this->testDataDir . 'courses.csv',
            "CourseID,CourseName,Status\n" .
            "CSV_COURSE_1,CSV Test Course 1,Active\n" .
            "CSV_COURSE_2,CSV Test Course 2,Draft\n"
        );
    }

    public function testImportPeopleCsv(): void
    {
        $csvPath = $this->testDataDir . 'people.csv';
        $this->importCsv($csvPath, 'people', ['IDIR', 'Role', 'Name', 'Email', 'Status']);

        $stmt = $this->db->query("SELECT * FROM people WHERE IDIR LIKE 'CSV%' ORDER BY IDIR");
        $people = $stmt->fetchAll();

        $this->assertCount(2, $people);
        $this->assertEquals('CSV001', $people[0]['IDIR']);
        $this->assertEquals('CSV Test User 1', $people[0]['Name']);
        $this->assertEquals('CSV002', $people[1]['IDIR']);
        $this->assertEquals('Admin', $people[1]['Role']);
    }

    public function testImportVenuesCsv(): void
    {
        $csvPath = $this->testDataDir . 'venues.csv';
        $this->importCsv($csvPath, 'venues', ['VenueID', 'VenueName', 'City', 'Active']);

        $stmt = $this->db->query("SELECT * FROM venues WHERE VenueID > 100 ORDER BY VenueID");
        $venues = $stmt->fetchAll();

        $this->assertCount(2, $venues);
        $this->assertEquals('CSV Venue 1', $venues[0]['VenueName']);
        $this->assertEquals('Victoria', $venues[0]['City']);
    }

    public function testImportCoursesCsv(): void
    {
        $csvPath = $this->testDataDir . 'courses.csv';
        $this->importCsv($csvPath, 'courses', ['CourseID', 'CourseName', 'Status']);

        $stmt = $this->db->query("SELECT * FROM courses WHERE CourseID LIKE 'CSV_%' ORDER BY CourseID");
        $courses = $stmt->fetchAll();

        $this->assertCount(2, $courses);
        $this->assertEquals('CSV Test Course 1', $courses[0]['CourseName']);
        $this->assertEquals('Draft', $courses[1]['Status']);
    }

    public function testHandleEmptyCsv(): void
    {
        file_put_contents($this->testDataDir . 'empty.csv', "IDIR,Name\n");
        $this->importCsv($this->testDataDir . 'empty.csv', 'people', ['IDIR', 'Name']);

        $stmt = $this->db->query("SELECT COUNT(*) as count FROM people");
        $result = $stmt->fetch();

        $this->assertEquals(0, $result['count']);
    }

    public function testHandleSpecialCharactersInCsv(): void
    {
        file_put_contents(
            $this->testDataDir . 'special.csv',
            "IDIR,Name\n" .
            'SPEC001,"User with, comma"' . "\n" .
            'SPEC002,"User with ""quotes"""' . "\n"
        );

        $this->importCsv($this->testDataDir . 'special.csv', 'people', ['IDIR', 'Name']);

        $stmt = $this->db->query("SELECT * FROM people WHERE IDIR LIKE 'SPEC%' ORDER BY IDIR");
        $people = $stmt->fetchAll();

        $this->assertCount(2, $people);
        $this->assertEquals('User with, comma', $people[0]['Name']);
        $this->assertEquals('User with "quotes"', $people[1]['Name']);
    }

    private function importCsv(string $csvPath, string $tableName, array $columns): void
    {
        if (($handle = fopen($csvPath, 'r')) !== false) {
            $header = fgetcsv($handle, 0, ',', '"', '\\');

            $placeholders = array_fill(0, count($columns), '?');
            $sql = sprintf(
                'INSERT OR REPLACE INTO %s (%s) VALUES (%s)',
                $tableName,
                implode(',', $columns),
                implode(',', $placeholders)
            );

            $stmt = $this->db->prepare($sql);

            while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                if (count($data) === count($columns)) {
                    $stmt->execute($data);
                }
            }

            fclose($handle);
        }
    }
}
