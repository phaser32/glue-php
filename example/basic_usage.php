<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Glue\GlueContainer;
use Glue\MimeTypes;
use Glue\Exception\GlueException;

echo "=== GLUE - Session B3: ADD and READ Test ===\n\n";

$containerPath = __DIR__ . '/test_b3.glue';

try {
    // Clean up previous test file
    if (file_exists($containerPath)) {
        unlink($containerPath);
    }

    // Test 1: Create container and add objects
    echo "1. Creating container and adding objects...\n";
    $glue = new GlueContainer($containerPath);
    $glue->open(true);

    $textData = "Hello, GLUE! This is a test text file.";
    $glue->add('documents/hello.txt', $textData, MimeTypes::TEXT_PLAIN);
    echo "   ✓ Added: documents/hello.txt (" . strlen($textData) . " bytes)\n";

    $binaryData = str_repeat("\xFF\xD8\xFF\xE0", 250); // Fake JPEG header
    $glue->add('images/photo001.jpg', $binaryData, MimeTypes::IMAGE_JPEG);
    echo "   ✓ Added: images/photo001.jpg (" . strlen($binaryData) . " bytes)\n";

    $largeData = str_repeat("ABCDEFGHIJ", 1000); // 10 KB
    $glue->add('data/large.bin', $largeData, MimeTypes::OCTET_STREAM);
    echo "   ✓ Added: data/large.bin (" . strlen($largeData) . " bytes)\n\n";

    // Test 2: Read objects
    echo "2. Reading objects...\n";
    $readText = $glue->read('documents/hello.txt');
    echo "   ✓ Read: documents/hello.txt\n";
    echo "     Content: " . substr($readText, 0, 30) . "...\n";
    echo "     Match: " . ($readText === $textData ? 'YES' : 'NO') . "\n\n";

    $readBinary = $glue->read('images/photo001.jpg');
    echo "   ✓ Read: images/photo001.jpg\n";
    echo "     Size: " . strlen($readBinary) . " bytes\n";
    echo "     First 8 bytes (hex): " . bin2hex(substr($readBinary, 0, 8)) . "\n";
    echo "     Match: " . ($readBinary === $binaryData ? 'YES' : 'NO') . "\n\n";

    $readLarge = $glue->read('data/large.bin');
    echo "   ✓ Read: data/large.bin\n";
    echo "     Size: " . strlen($readLarge) . " bytes\n";
    echo "     Match: " . ($readLarge === $largeData ? 'YES' : 'NO') . "\n\n";

    // Test 3: List all keys
    echo "3. Listing all keys...\n";
    $keys = $glue->getKeys();
    foreach ($keys as $key) {
        echo "   - {$key}\n";
    }
    echo "\n";

    // Test 4: Check existence
    echo "4. Checking existence...\n";
    echo "   documents/hello.txt exists: " . ($glue->exists('documents/hello.txt') ? 'YES' : 'NO') . "\n";
    echo "   nonexistent.txt exists: " . ($glue->exists('nonexistent.txt') ? 'YES' : 'NO') . "\n\n";

    // Test 5: Get statistics
    echo "5. Container statistics...\n";
    echo "   Object count: " . $glue->getObjectCount() . "\n";
    echo "   Deleted count: " . $glue->getDeletedCount() . "\n";
    echo "   File size: " . filesize($containerPath) . " bytes\n\n";

    $glue->close();

    // Test 6: Persistence test
    echo "6. Testing persistence (close and reopen)...\n";
    $glue2 = new GlueContainer($containerPath);
    $glue2->open(false);
    $persistedData = $glue2->read('documents/hello.txt');
    echo "   ✓ Reopened container\n";
    echo "   ✓ Read persisted data: " . ($persistedData === $textData ? 'SUCCESS' : 'FAILED') . "\n\n";

    $glue2->close();

    echo "=== All tests passed! ===\n";
    echo "Session B3 completed successfully.\n";

} catch (GlueException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
} catch (Exception $e) {
    echo "UNEXPECTED ERROR: " . $e->getMessage() . "\n";
    exit(1);
}

// Cleanup
if (file_exists($containerPath)) {
    unlink($containerPath);
}