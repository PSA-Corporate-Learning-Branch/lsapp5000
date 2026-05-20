<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

class DatabaseConnectionTest extends TestCase
{
    public function testDatabaseIsWritable(): void
    {
        $stmt = $this->db->prepare('INSERT INTO people (IDIR, Name) VALUES (?, ?)');
        $result = $stmt->execute(['TEST999', 'Test User']);

        $this->assertTrue($result);

        $stmt = $this->db->query("SELECT * FROM people WHERE IDIR = 'TEST999'");
        $person = $stmt->fetch();

        $this->assertEquals('TEST999', $person['IDIR']);
        $this->assertEquals('Test User', $person['Name']);
    }

    public function testForeignKeysEnabled(): void
    {
        $stmt = $this->db->query('PRAGMA foreign_keys');
        $result = $stmt->fetch();

        $this->assertEquals(1, $result['foreign_keys']);
    }

    public function testTablesExist(): void
    {
        $expectedTables = [
            'people', 'venues', '_courses', 'classes',
            'topics', 'audiences', 'delivery_methods',
            'partners', 'platforms', 'courses_people',
            'classes_changes', 'classes_notes',
            'development_partners', 'courses_development_partners',
            'functions', 'functions_people', 'teams',
            'courses_changes', 'courses_changes_categories',
            'courses_changes_comments', 'courses_changes_timeline',
            'sync_runs', 'course_changes',
            'api_tokens', 'api_rate_limits',
            'email_templates', 'email_log', 'email_queue',
            'learners', 'enrollments', 'completions', 'cohorts',
            'cohort_sessions', 'cohort_enrollments',
            'session_attendance', 'cohort_completions',
            'scorm_data', 'facilitators',
        ];

        $stmt = $this->db->query("SELECT name FROM sqlite_master WHERE type='table'");
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($expectedTables as $table) {
            $this->assertContains($table, $tables, "Table $table should exist");
        }

        $stmt = $this->db->query("SELECT name FROM sqlite_master WHERE type='view' AND name='courses'");
        $this->assertSame('courses', $stmt->fetchColumn(), 'Phase E.1 compatibility view `courses` should exist over `_courses`');
    }
}
