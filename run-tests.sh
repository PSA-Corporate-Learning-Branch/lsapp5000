#!/bin/bash

echo "================================================"
echo "Course Management System - Test Suite"
echo "================================================"
echo

if ! command -v php &> /dev/null; then
    echo "Error: PHP is not installed"
    exit 1
fi

if [ ! -f "vendor/bin/phpunit" ]; then
    echo "Installing dependencies..."
    composer install --quiet
fi

echo "Cleaning up test database..."
rm -f tests/test_database.db

echo "Running tests..."
echo

if [ "$1" == "--coverage" ]; then
    echo "Running tests with coverage report..."
    vendor/bin/phpunit --testdox --coverage-text
elif [ "$1" == "--unit" ]; then
    echo "Running unit tests only..."
    vendor/bin/phpunit --testdox --testsuite Unit
elif [ "$1" == "--integration" ]; then
    echo "Running integration tests only..."
    vendor/bin/phpunit --testdox --testsuite Integration
else
    vendor/bin/phpunit --testdox
fi

EXIT_CODE=$?

if [ $EXIT_CODE -eq 0 ]; then
    echo
    echo "✅ All tests passed!"
else
    echo
    echo "❌ Some tests failed. Please review the output above."
fi

exit $EXIT_CODE