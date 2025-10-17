<?php
/**
 * Script to clean up excessive newlines in courses.csv
 * Replaces multiple consecutive newlines with double newlines
 */

// Input and output file paths
$inputFile = 'courses.csv';
$outputFile = 'courses-cleaned.csv';
$backupFile = 'courses-backup-' . date('Y-m-d-His') . '.csv';

// Check if input file exists
if (!file_exists($inputFile)) {
    die("Error: $inputFile not found!\n");
}

// Create backup
echo "Creating backup: $backupFile\n";
if (!copy($inputFile, $backupFile)) {
    die("Error: Failed to create backup!\n");
}

// Open files
$input = fopen($inputFile, 'r');
$output = fopen($outputFile, 'w');

if (!$input || !$output) {
    die("Error: Could not open files!\n");
}

$rowCount = 0;
$cleanedCount = 0;

// Process CSV row by row
while (($row = fgetcsv($input, 0, ',', '"', '\\')) !== false) {
    $rowCount++;
    $modified = false;
    
    // Process each cell in the row
    foreach ($row as $key => $value) {
        // Replace multiple consecutive newlines with double newlines
        $originalValue = $value;
        
        // Pattern matches 3 or more consecutive newlines
        $cleanedValue = preg_replace('/\n{3,}/', "\n\n", $value);
        
        // Also clean up Windows-style line endings if present
        $cleanedValue = preg_replace('/(\r\n){3,}/', "\r\n\r\n", $cleanedValue);
        
        // Update the value
        $row[$key] = $cleanedValue;
        
        // Track if we made changes
        if ($originalValue !== $cleanedValue) {
            $modified = true;
        }
    }
    
    if ($modified) {
        $cleanedCount++;
    }
    
    // Write the cleaned row
    fputcsv($output, $row, ',', '"', '\\');
}

// Close files
fclose($input);
fclose($output);

echo "Processing complete!\n";
echo "Total rows processed: $rowCount\n";
echo "Rows with cleaned newlines: $cleanedCount\n";

// Ask user if they want to replace the original file
echo "\nDo you want to replace the original courses.csv with the cleaned version? (y/n): ";
$handle = fopen("php://stdin", "r");
$response = trim(fgets($handle));
fclose($handle);

if (strtolower($response) === 'y') {
    if (rename($outputFile, $inputFile)) {
        echo "Original file has been replaced with cleaned version.\n";
        echo "Backup saved as: $backupFile\n";
    } else {
        echo "Error: Could not replace original file. Cleaned version saved as: $outputFile\n";
    }
} else {
    echo "Cleaned version saved as: $outputFile\n";
    echo "Original file unchanged.\n";
}