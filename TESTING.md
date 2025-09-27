# Testing Documentation

## Overview
This project uses PHPUnit 10.5 for testing with both unit and integration test suites.

## Setup
1. Install dependencies: `composer install`
2. Database is automatically created for each test run

## Running Tests

### Run all tests
```bash
./run-tests.sh
```

### Run with coverage
```bash
./run-tests.sh --coverage
```

### Run unit tests only
```bash
./run-tests.sh --unit
```

### Run integration tests only
```bash
./run-tests.sh --integration
```

### Using PHPUnit directly
```bash
vendor/bin/phpunit
```

## Test Structure

```
tests/
├── bootstrap.php           # Test bootstrap file
├── TestCase.php            # Base test class
├── setup.sql              # Database schema for tests
├── fixtures/              # Test data fixtures
│   └── basic_data.sql
├── Unit/                  # Unit tests
│   ├── DatabaseConnectionTest.php
│   ├── CsvImportTest.php
│   └── CrudOperationsTest.php
└── Integration/           # Integration tests
    └── PageRenderingTest.php
```

## Test Coverage

### Unit Tests
- Database connection and configuration
- CSV import functionality
- CRUD operations (Create, Read, Update, Delete)
- Foreign key constraints
- Transaction handling

### Integration Tests
- Page rendering queries
- Search functionality
- Pagination
- Filtering by keywords
- Venue availability
- Class conflict detection
- Statistics generation

## CI/CD Integration

Tests run automatically on GitHub Actions for:
- Push to main or develop branches
- Pull requests to main branch
- PHP versions: 8.2, 8.3, 8.4

See `.github/workflows/tests.yml` for configuration.

## Notes

- Tests use SQLite in-memory database for speed
- Each test run starts with a fresh database
- Foreign key constraints are enabled in tests
- Test database is automatically cleaned up