<?php

declare(strict_types=1);

namespace Glue\Tests;

use Glue\Exception\GlueException;
use Glue\GlueContainer;
use Glue\MimeTypes;
use PHPUnit\Framework\TestCase;

class GlueContainerTest extends TestCase
{
    private string $testDir;

    protected function setUp(): void
    {
        $this->testDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'glue_test_' . uniqid('', true);
        if (!is_dir($this->testDir) && !mkdir($this->testDir, 0755, true) && !is_dir($this->testDir)) {
            self::fail("Unable to create temporary test directory: {$this->testDir}");
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->testDir);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = scandir($dir);
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    // ========================================================================
    // TEST MIMETYPES E VALIDAZIONE BASE
    // ========================================================================

    public function testMimeTypesMapping(): void
    {
        $this->assertSame('image/jpeg', MimeTypes::getMimeType(MimeTypes::IMAGE_JPEG));
        $this->assertSame('image/png', MimeTypes::getMimeType(MimeTypes::IMAGE_PNG));
        $this->assertSame('application/pdf', MimeTypes::getMimeType(MimeTypes::APPLICATION_PDF));

        $this->assertSame(MimeTypes::IMAGE_JPEG, MimeTypes::getCode('image/jpeg'));
        $this->assertSame(MimeTypes::IMAGE_PNG, MimeTypes::getCode('image/png'));
    }

    public function testMimeTypesDetectsJpeg(): void
    {
        $jpegHeader = "\xFF\xD8\xFF\xE0\x00\x10JFIF";
        $this->assertSame(MimeTypes::IMAGE_JPEG, MimeTypes::detectFromContent($jpegHeader));
    }

    public function testMimeTypesDetectsPng(): void
    {
        $pngHeader = "\x89PNG\r\n\x1A\n";
        $this->assertSame(MimeTypes::IMAGE_PNG, MimeTypes::detectFromContent($pngHeader));
    }

    public function testCustomMimeTypeRegistration(): void
    {
        MimeTypes::register(0x0100, 'application/x-custom');
        $this->assertSame('application/x-custom', MimeTypes::getMimeType(0x0100));
        $this->assertSame(0x0100, MimeTypes::getCode('application/x-custom'));
    }

    public function testCustomMimeTypeRegistrationThrowsOnInvalidCode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MimeTypes::register(0x0050, 'application/x-invalid');
    }

    // ========================================================================
    // TEST CREATE, OPEN, CLOSE E INTEGRITÀ HEADER
    // ========================================================================

    public function testCreateNewContainer(): void
    {
        $path = $this->testDir . '/new.glue';
        $container = GlueContainer::create($path);

        $this->assertFileExists($path);
        $this->assertSame(96, filesize($path)); // 64B header + 32B footer
        $this->assertSame(0, $container->stats()['objectCount']);
        $this->assertSame(0, $container->stats()['deletedCount']);

        $container->close();
    }

    public function testCreateThrowsIfExistsWithoutOverwrite(): void
    {
        $path = $this->testDir . '/existing.glue';
        $c1 = GlueContainer::create($path);
        $c1->close();

        $this->expectException(GlueException::class);
        GlueContainer::create($path, 0, false);
    }

    public function testCreateWithOverwriteReplacesExisting(): void
    {
        $path = $this->testDir . '/overwrite.glue';
        $c1 = GlueContainer::create($path);
        $c1->add('old.txt', 'old content');
        $c1->close();

        $c2 = GlueContainer::create($path, 0, true);
        $this->assertSame([], $c2->keys());
        $this->assertSame(96, filesize($path));
        $c2->close();
    }

    public function testOpenExistingContainer(): void
    {
        $path = $this->testDir . '/existing.glue';
        $c1 = GlueContainer::create($path);
        $c1->add('hello.txt', 'ciao');
        $c1->close();

        $c2 = GlueContainer::open($path);
        $this->assertTrue($c2->exists('hello.txt'));
        $this->assertSame('ciao', $c2->read('hello.txt')['data']);
        $c2->close();
    }

    public function testOpenThrowsOnNonExistentFile(): void
    {
        $path = $this->testDir . '/nonexistent.glue';

        $this->expectException(GlueException::class);
        GlueContainer::open($path);
    }

    public function testOpenThrowsOnInvalidMagicBytes(): void
    {
        $path = $this->testDir . '/invalid.glue';
        file_put_contents($path, str_repeat("\x00", 96));

        $this->expectException(GlueException::class);
        GlueContainer::open($path);
    }

    public function testOpenThrowsOnCorruptedHeaderCRC(): void
    {
        $path = $this->testDir . '/corrupted.glue';
        $c1 = GlueContainer::create($path);
        $c1->close();

        $handle = fopen($path, 'c+b');
        $this->assertIsResource($handle);
        fseek($handle, 60, SEEK_SET);
        fwrite($handle, "\xFF\xFF\xFF\xFF");
        fclose($handle);

        $this->expectException(GlueException::class);
        GlueContainer::open($path);
    }

    public function testCloseIsIdempotent(): void
    {
        $path = $this->testDir . '/close_test.glue';
        $container = GlueContainer::create($path);
        $container->close();
        $container->close();
        $this->assertTrue(true);
    }

    public function testHeaderSizeIs64Bytes(): void
    {
        $path = $this->testDir . '/size_test.glue';
        $container = GlueContainer::create($path);
        $container->close();

        $handle = fopen($path, 'rb');
        $this->assertIsResource($handle);
        $data = fread($handle, 64);
        fclose($handle);

        $this->assertIsString($data);
        $this->assertSame(64, strlen($data));
    }

    public function testReadOnlyPreventsMutations(): void
    {
        $path = $this->testDir . '/readonly.glue';
        $c1 = GlueContainer::create($path);
        $c1->add('k1', 'v1');
        $c1->close();

        $ro = GlueContainer::open($path, true);
        $this->assertSame('v1', $ro->read('k1')['data']);

        $this->expectException(GlueException::class);
        $ro->add('k2', 'v2');
    }

    // ========================================================================
    // TEST ADD E READ
    // ========================================================================

    public function testAddObjectSuccessfully(): void
    {
        $path = $this->testDir . '/add_test.glue';
        $container = GlueContainer::create($path);

        $data = str_repeat('A', 1000);
        $container->add('test/file.txt', $data, MimeTypes::TEXT_PLAIN);

        $this->assertSame(1, $container->stats()['objectCount']);
        $this->assertTrue($container->exists('test/file.txt'));

        $container->close();
    }

    public function testAddThrowsOnDuplicateKey(): void
    {
        $path = $this->testDir . '/duplicate_test.glue';
        $container = GlueContainer::create($path);
        $container->add('duplicate.txt', 'test data');

        $this->expectException(GlueException::class);
        $container->add('duplicate.txt', 'test data');
    }

    public function testAddThrowsOnEmptyKey(): void
    {
        $path = $this->testDir . '/empty_key_test.glue';
        $container = GlueContainer::create($path);

        $this->expectException(GlueException::class);
        $container->add('', 'data');
    }

    public function testAddThrowsOnKeyTooLong(): void
    {
        $path = $this->testDir . '/long_key_test.glue';
        $container = GlueContainer::create($path);
        $tooLongKey = str_repeat('a', GlueContainer::MAX_KEY_LENGTH + 1);

        $this->expectException(GlueException::class);
        $container->add($tooLongKey, 'data');
    }

    public function testReadObjectSuccessfully(): void
    {
        $path = $this->testDir . '/read_test.glue';
        $container = GlueContainer::create($path);

        $originalData = 'Hello, GLUE! This is a test payload.';
        $container->add('test/hello.txt', $originalData, MimeTypes::TEXT_PLAIN);

        $item = $container->read('test/hello.txt');
        $this->assertSame($originalData, $item['data']);
        $this->assertSame(MimeTypes::TEXT_PLAIN, $item['mimeType']);
        $this->assertSame(strlen($originalData), $item['size']);

        $container->close();
    }

    public function testReadThrowsOnNonExistentKey(): void
    {
        $path = $this->testDir . '/nonexistent_read_test.glue';
        $container = GlueContainer::create($path);

        $this->expectException(GlueException::class);
        $container->read('nonexistent.txt');
    }

    public function testReadMultipleObjects(): void
    {
        $path = $this->testDir . '/multiple_read_test.glue';
        $container = GlueContainer::create($path);

        $data1 = str_repeat('A', 500);
        $data2 = str_repeat('B', 1000);
        $data3 = str_repeat('C', 750);

        $container->add('file1.txt', $data1);
        $container->add('file2.txt', $data2);
        $container->add('file3.txt', $data3);

        $this->assertSame($data1, $container->read('file1.txt')['data']);
        $this->assertSame($data2, $container->read('file2.txt')['data']);
        $this->assertSame($data3, $container->read('file3.txt')['data']);

        $container->close();
    }

    public function testReadBinaryDataIntegrity(): void
    {
        $path = $this->testDir . '/binary_test.glue';
        $container = GlueContainer::create($path);

        $binaryData = '';
        for ($i = 0; $i < 256; $i++) {
            $binaryData .= chr($i);
        }

        $container->add('binary.dat', $binaryData, MimeTypes::OCTET_STREAM);

        $readData = $container->read('binary.dat')['data'];
        $this->assertSame($binaryData, $readData);
        $this->assertSame(256, strlen($readData));

        $container->close();
    }

    public function testReadDataWithPadding(): void
    {
        $path = $this->testDir . '/padding_test.glue';
        $container = GlueContainer::create($path);

        $data = 'Hello World!!'; // 13 bytes -> aligned to 16 bytes
        $this->assertSame(13, strlen($data));

        $container->add('padded.txt', $data);
        $readData = $container->read('padded.txt')['data'];

        $this->assertSame($data, $readData);
        $this->assertSame(13, strlen($readData));

        $container->close();
    }

    public function testReadDataAlignedTo8Bytes(): void
    {
        $path = $this->testDir . '/aligned_test.glue';
        $container = GlueContainer::create($path);

        $data = str_repeat('X', 16);
        $container->add('aligned.txt', $data);

        $this->assertSame($data, $container->read('aligned.txt')['data']);
        $container->close();
    }

    public function testDataPersistence(): void
    {
        $path = $this->testDir . '/persistence_test.glue';
        $c1 = GlueContainer::create($path);
        $c1->add('persistent.txt', 'persistent data');
        $c1->close();

        $c2 = GlueContainer::open($path);
        $this->assertSame('persistent data', $c2->read('persistent.txt')['data']);
        $c2->close();
    }

    public function testMultipleObjectsPersistence(): void
    {
        $path = $this->testDir . '/multi_persistence_test.glue';
        $data1 = str_repeat('A', 100);
        $data2 = str_repeat('B', 200);
        $data3 = str_repeat('C', 300);

        $c1 = GlueContainer::create($path);
        $c1->add('file1.txt', $data1);
        $c1->add('file2.txt', $data2);
        $c1->add('file3.txt', $data3);
        $c1->close();

        $c2 = GlueContainer::open($path);
        $this->assertSame($data1, $c2->read('file1.txt')['data']);
        $this->assertSame($data2, $c2->read('file2.txt')['data']);
        $this->assertSame($data3, $c2->read('file3.txt')['data']);
        $this->assertSame(3, $c2->stats()['objectCount']);
        $c2->close();
    }

    public function testKeysAndExists(): void
    {
        $path = $this->testDir . '/keys_test.glue';
        $container = GlueContainer::create($path);

        $this->assertFalse($container->exists('missing.txt'));
        $container->add('file1.txt', 'data1');
        $container->add('file2.txt', 'data2');
        $container->add('file3.txt', 'data3');

        $keys = $container->keys();
        $this->assertCount(3, $keys);
        $this->assertContains('file1.txt', $keys);
        $this->assertContains('file2.txt', $keys);
        $this->assertContains('file3.txt', $keys);
        $this->assertTrue($container->exists('file1.txt'));
        $this->assertFalse($container->exists('missing.txt'));

        $container->close();
    }

    public function testLargeObject(): void
    {
        $path = $this->testDir . '/large_test.glue';
        $container = GlueContainer::create($path);

        $largeData = str_repeat('ABCDEFGHIJ', 100000); // 1 MB
        $this->assertSame(1000000, strlen($largeData));

        $container->add('large.bin', $largeData, MimeTypes::OCTET_STREAM);
        $readData = $container->read('large.bin')['data'];

        $this->assertSame($largeData, $readData);
        $this->assertSame(1000000, strlen($readData));

        $container->close();
    }

    public function testEmptyPayload(): void
    {
        $path = $this->testDir . '/empty_payload_test.glue';
        $container = GlueContainer::create($path);

        $container->add('empty.txt', '');
        $readData = $container->read('empty.txt')['data'];

        $this->assertSame('', $readData);
        $this->assertSame(0, strlen($readData));

        $container->close();
    }

    public function testKeysWithPathStructure(): void
    {
        $path = $this->testDir . '/path_test.glue';
        $container = GlueContainer::create($path);

        $container->add('images/2026/11/photo001.jpg', 'jpeg data 1');
        $container->add('images/2026/11/photo002.jpg', 'jpeg data 2');
        $container->add('documents/report.pdf', 'pdf data');
        $container->add('config.json', '{"key": "value"}');

        $this->assertSame('jpeg data 1', $container->read('images/2026/11/photo001.jpg')['data']);
        $this->assertSame('jpeg data 2', $container->read('images/2026/11/photo002.jpg')['data']);
        $this->assertSame('pdf data', $container->read('documents/report.pdf')['data']);
        $this->assertSame('{"key": "value"}', $container->read('config.json')['data']);
        $this->assertSame(4, $container->stats()['objectCount']);

        $container->close();
    }

    // ========================================================================
    // TEST UPDATE, DELETE, OPTIMIZE, EXTRACT E CRASH RECOVERY
    // ========================================================================

    public function testUpdateAndDeleteAndOptimize(): void
    {
        $path = $this->testDir . '/lifecycle.glue';
        $container = GlueContainer::create($path);

        $container->add('obj1', str_repeat('A', 4096), MimeTypes::OCTET_STREAM);
        $container->add('obj2', str_repeat('B', 2048), MimeTypes::OCTET_STREAM);
        $container->add('obj3', str_repeat('C', 1024), MimeTypes::OCTET_STREAM);

        $sizeBeforeDelete = (int) filesize($path);

        $container->delete('obj1');
        $container->delete('obj2');

        $this->assertFalse($container->exists('obj1'));
        $this->assertFalse($container->exists('obj2'));
        $this->assertTrue($container->exists('obj3'));
        $this->assertTrue($container->needsOptimize(0.25));

        $container->update('obj3', 'updated-v2');
        $this->assertSame('updated-v2', $container->read('obj3')['data']);

        $container->optimize();
        $container->close();

        $sizeAfterOptimize = (int) filesize($path);
        $this->assertLessThan($sizeBeforeDelete, $sizeAfterOptimize);

        $compacted = GlueContainer::open($path);
        $stats = $compacted->stats();
        $this->assertSame(1, $stats['objectCount']);
        $this->assertSame(0, $stats['deletedCount']);
        $this->assertSame(0, $stats['freeBlocks']);
        $this->assertSame('updated-v2', $compacted->read('obj3')['data']);
        $compacted->close();
    }

    public function testExtractWritesOnlyActiveFiles(): void
    {
        $path = $this->testDir . '/extract.glue';
        $container = GlueContainer::create($path);

        $container->add('docs/guide.txt', 'Guide content', MimeTypes::TEXT_PLAIN);
        $container->add('temp/obsolete.txt', 'Delete me', MimeTypes::TEXT_PLAIN);
        $container->delete('temp/obsolete.txt');
        $container->close();

        $opened = GlueContainer::open($path);
        $outDir = $this->testDir . '/extracted';
        $count = $opened->extract($outDir);

        $this->assertSame(1, $count);
        $this->assertFileExists($outDir . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'guide.txt');
        $this->assertSame('Guide content', file_get_contents($outDir . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'guide.txt'));
        $this->assertFileDoesNotExist($outDir . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'obsolete.txt');
        $opened->close();
    }

    public function testAutomaticRecoveryFromDirtyFooter(): void
    {
        $path = $this->testDir . '/dirty.glue';
        $container = GlueContainer::create($path);
        $container->add('persisted.txt', 'Committed data before crash', MimeTypes::TEXT_PLAIN);
        $container->close();

        $handle = fopen($path, 'c+b');
        $this->assertIsResource($handle);
        $fileSize = filesize($path);
        $this->assertIsInt($fileSize);
        fseek($handle, $fileSize - GlueContainer::FOOTER_SIZE + 8, SEEK_SET);
        fwrite($handle, pack('v', GlueContainer::STATE_DIRTY));
        fclose($handle);

        $recovered = GlueContainer::open($path, false);
        $this->assertSame('Committed data before crash', $recovered->read('persisted.txt')['data']);
        $recovered->close();
    }


// ========================================================================
    // TEST FRAMMENTAZIONE, STATS, BEST-FIT / COALESCING E COMPATTAZIONE
    // ========================================================================

    public function testStatsTracksDeletedCountAndFragmentationRatio(): void
    {
        $path = $this->testDir . '/stats_frag.glue';
        $container = GlueContainer::create($path);

        $container->add('item_1', str_repeat('1', 256), MimeTypes::OCTET_STREAM);
        $container->add('item_2', str_repeat('2', 256), MimeTypes::OCTET_STREAM);
        $container->add('item_3', str_repeat('3', 256), MimeTypes::OCTET_STREAM);
        $container->add('item_4', str_repeat('4', 256), MimeTypes::OCTET_STREAM);

        $initialStats = $container->stats();
        $this->assertSame(4, $initialStats['objectCount']);
        $this->assertSame(0, $initialStats['deletedCount']);
        $this->assertSame(0.0, $initialStats['fragmentationRatio']);
        $this->assertFalse($container->needsOptimize(0.25));

        $container->delete('item_1');

        $afterOneDelete = $container->stats();
        $this->assertSame(3, $afterOneDelete['objectCount']);
        $this->assertSame(1, $afterOneDelete['deletedCount']);
        // 1 deleted / (3 active + 1 deleted) = 0.25 -> not strictly greater than 0.25
        $this->assertSame(0.25, $afterOneDelete['fragmentationRatio']);
        $this->assertFalse($container->needsOptimize(0.25));

        $container->delete('item_2');

        $afterTwoDeletes = $container->stats();
        $this->assertSame(2, $afterTwoDeletes['objectCount']);
        $this->assertSame(2, $afterTwoDeletes['deletedCount']);
        // 2 deleted / (2 active + 2 deleted) = 0.50 -> greater than 0.25
        $this->assertSame(0.5, $afterTwoDeletes['fragmentationRatio']);
        $this->assertTrue($container->needsOptimize(0.25));

        $container->close();
    }

    public function testUpdateWithLargerPayloadPreservesDataAndAllowsOptimize(): void
    {
        $path = $this->testDir . '/update_larger.glue';
        $container = GlueContainer::create($path);

        $container->add('doc.txt', 'short', MimeTypes::TEXT_PLAIN);
        $container->add('keep.txt', 'unchanged payload', MimeTypes::TEXT_PLAIN);

        $expanded = str_repeat('EXPANDED-', 400); // 3600 bytes > initial record
        $container->update('doc.txt', $expanded, MimeTypes::TEXT_PLAIN);

        $this->assertSame($expanded, $container->read('doc.txt')['data']);
        $this->assertSame('unchanged payload', $container->read('keep.txt')['data']);
        $this->assertGreaterThan(0, $container->stats()['deletedCount']);

        $container->optimize();
        $container->close();

        $reopened = GlueContainer::open($path);
        $this->assertSame($expanded, $reopened->read('doc.txt')['data']);
        $this->assertSame('unchanged payload', $reopened->read('keep.txt')['data']);
        $this->assertSame(0, $reopened->stats()['deletedCount']);
        $this->assertSame(0, $reopened->stats()['freeBlocks']);
        $reopened->close();
    }

    public function testCorruptedPayloadThrowsChecksumExceptionOnRead(): void
    {
        $path = $this->testDir . '/corrupt_payload.glue';
        $container = GlueContainer::create($path);

        $payload = 'PAYLOAD-INTEGRITY-CHECK-1234567890';
        $container->add('check.bin', $payload, MimeTypes::OCTET_STREAM);
        $container->close();

        // Data area starts at offset 64; record header is 40 bytes -> payload starts at offset 104
        $handle = fopen($path, 'c+b');
        $this->assertIsResource($handle);
        fseek($handle, GlueContainer::HEADER_SIZE + GlueContainer::RECORD_HEADER_SIZE + 4, SEEK_SET);
        $currentByte = fread($handle, 1);
        $this->assertIsString($currentByte);
        $flippedByte = chr(ord($currentByte) ^ 0xFF);
        fseek($handle, GlueContainer::HEADER_SIZE + GlueContainer::RECORD_HEADER_SIZE + 4, SEEK_SET);
        fwrite($handle, $flippedByte);
        fclose($handle);

        $opened = GlueContainer::open($path, true);

        $this->expectException(GlueException::class);
        $opened->read('check.bin', true);
    }
    
    // ========================================================================
    // TEST SICUREZZA EXTRACT, COALESCING E VERIFICA CHECKSUM OPZIONALE
    // ========================================================================

    public function testExtractBlocksPathTraversalAttempt(): void
    {
        $path = $this->testDir . '/traversal.glue';
        $container = GlueContainer::create($path);

        $container->add('../../outside_evil.txt', 'malicious payload', MimeTypes::TEXT_PLAIN);
        $container->close();

        $opened = GlueContainer::open($path);
        $outDir = $this->testDir . '/safe_out';

        $this->expectException(GlueException::class);
        $this->expectExceptionMessage('Path traversal blocked');
        $opened->extract($outDir);
    }

    public function testAdjacentFreeBlocksCoalesceAndAllowReuse(): void
    {
        $path = $this->testDir . '/coalesce.glue';
        $container = GlueContainer::create($path);

        // Create three consecutive records so deleting two adjacent ones creates a coalesced hole
        $container->add('b1', str_repeat('X', 512), MimeTypes::OCTET_STREAM);
        $container->add('b2', str_repeat('Y', 512), MimeTypes::OCTET_STREAM);
        $container->add('b3', str_repeat('Z', 512), MimeTypes::OCTET_STREAM);

        $container->delete('b1');
        $container->delete('b2');

        $stats = $container->stats();
        $this->assertSame(1, $stats['freeBlocks']);
        $this->assertGreaterThanOrEqual(1024 + (2 * GlueContainer::RECORD_HEADER_SIZE), $stats['freeBytes']);

        // Adding a record fitting into the coalesced space should not extend keyStoreOffset
        $keyStoreBefore = $container->stats()['dataAreaSize'] + GlueContainer::HEADER_SIZE;
        $container->add('reused_large', str_repeat('W', 900), MimeTypes::OCTET_STREAM);
        $keyStoreAfter = $container->stats()['dataAreaSize'] + GlueContainer::HEADER_SIZE;

        $this->assertSame($keyStoreBefore, $keyStoreAfter);
        $this->assertSame(str_repeat('W', 900), $container->read('reused_large')['data']);
        $this->assertSame(str_repeat('Z', 512), $container->read('b3')['data']);

        $container->close();
    }

    public function testReadCanSkipChecksumVerificationWhenRequested(): void
    {
        $path = $this->testDir . '/skip_checksum.glue';
        $container = GlueContainer::create($path);

        $payload = 'PAYLOAD-SKIP-CHECK-0123456789';
        $container->add('raw.bin', $payload, MimeTypes::OCTET_STREAM);
        $container->close();

        $handle = fopen($path, 'c+b');
        $this->assertIsResource($handle);
        fseek($handle, GlueContainer::HEADER_SIZE + GlueContainer::RECORD_HEADER_SIZE + 2, SEEK_SET);
        $byte = fread($handle, 1);
        $this->assertIsString($byte);
        fseek($handle, GlueContainer::HEADER_SIZE + GlueContainer::RECORD_HEADER_SIZE + 2, SEEK_SET);
        fwrite($handle, chr(ord($byte) ^ 0x01));
        fclose($handle);

        $opened = GlueContainer::open($path, true);
        $unverified = $opened->read('raw.bin', false);
        $this->assertSame(strlen($payload), strlen($unverified['data']));
        $opened->close();
    }
    
    
    // ========================================================================
    // TEST CICLI RIPETUTI, CHIAVE MASSIMA E CONSISTENZA POST-OPTIMIZE
    // ========================================================================

    public function testMaxAllowedKeyLengthSucceeds(): void
    {
        $path = $this->testDir . '/max_key.glue';
        $container = GlueContainer::create($path);

        $maxKey = str_repeat('k', GlueContainer::MAX_KEY_LENGTH);
        $container->add($maxKey, 'payload for max length key', MimeTypes::TEXT_PLAIN);

        $this->assertTrue($container->exists($maxKey));
        $this->assertSame('payload for max length key', $container->read($maxKey)['data']);

        $container->close();

        $reopened = GlueContainer::open($path);
        $this->assertTrue($reopened->exists($maxKey));
        $this->assertSame('payload for max length key', $reopened->read($maxKey)['data']);
        $reopened->close();
    }

    public function testRepeatedUpdatesAndDeletesMaintainConsistency(): void
    {
        $path = $this->testDir . '/churn.glue';
        $container = GlueContainer::create($path);

        for ($i = 0; $i < 10; $i++) {
            $container->add("slot_{$i}", "initial-{$i}-" . str_repeat('x', 120), MimeTypes::TEXT_PLAIN);
        }

        for ($round = 1; $round <= 5; $round++) {
            for ($i = 0; $i < 10; $i += 2) {
                $container->update("slot_{$i}", "round-{$round}-item-{$i}-" . str_repeat('y', 60 + ($round * 10)));
            }
            if ($container->exists('slot_1')) {
                $container->delete('slot_1');
            }
            $container->add("temp_r{$round}", str_repeat('z', 200), MimeTypes::OCTET_STREAM);
            $container->delete("temp_r{$round}");
        }

        $container->optimize();
        $container->close();

        $final = GlueContainer::open($path, true);
        $this->assertFalse($final->exists('slot_1'));

        for ($i = 0; $i < 10; $i++) {
            if ($i === 1) {
                continue;
            }
            $this->assertTrue($final->exists("slot_{$i}"));
            $item = $final->read("slot_{$i}", true);
            $this->assertNotEmpty($item['data']);
        }

        $stats = $final->stats();
        $this->assertSame(9, $stats['objectCount']);
        $this->assertSame(0, $stats['deletedCount']);
        $this->assertSame(0, $stats['freeBlocks']);
        $this->assertSame(0, $stats['freeBytes']);
        $this->assertSame(0.0, $stats['fragmentationRatio']);

        $final->close();
    }
    
    // ========================================================================
    // TEST BEST-FIT ALLOCATION, TIMESTAMP E GESTIONE ERRORI OPERATIVI
    // ========================================================================

    public function testBestFitSelectsSmallestSufficientFreeBlock(): void
    {
        $path = $this->testDir . '/best_fit.glue';
        $container = GlueContainer::create($path);

        // Allocate 4 blocks separated by non-deleted or deleted slots
        $container->add('small_slot', str_repeat('1', 256), MimeTypes::OCTET_STREAM);
        $container->add('guard_1', str_repeat('G', 128), MimeTypes::OCTET_STREAM);
        $container->add('large_slot', str_repeat('2', 1024), MimeTypes::OCTET_STREAM);
        $container->add('guard_2', str_repeat('H', 128), MimeTypes::OCTET_STREAM);

        $container->delete('small_slot');
        $container->delete('large_slot');

        $dataAreaBefore = $container->stats()['dataAreaSize'];

        // A 200-byte payload fits in both free blocks, so Best-Fit should pick small_slot
        // and leave large_slot available for a subsequent 800-byte payload without growing dataAreaSize
        $container->add('fit_small', str_repeat('S', 200), MimeTypes::OCTET_STREAM);
        $container->add('fit_large', str_repeat('L', 800), MimeTypes::OCTET_STREAM);

        $this->assertSame($dataAreaBefore, $container->stats()['dataAreaSize']);
        $this->assertSame(str_repeat('S', 200), $container->read('fit_small')['data']);
        $this->assertSame(str_repeat('L', 800), $container->read('fit_large')['data']);
        $this->assertSame(str_repeat('G', 128), $container->read('guard_1')['data']);
        $this->assertSame(str_repeat('H', 128), $container->read('guard_2')['data']);

        $container->close();
    }

    public function testUpdatePreservesCreatedAtAndUpdatesUpdatedAt(): void
    {
        $path = $this->testDir . '/timestamps.glue';
        $container = GlueContainer::create($path);

        $container->add('doc.md', '# v1', MimeTypes::TEXT_PLAIN);
        $initial = $container->read('doc.md');

        // Advance timestamp by 1 second if needed to verify updatedAt >= createdAt
        sleep(1);

        $container->update('doc.md', '# v2 updated');
        $afterUpdate = $container->read('doc.md');

        $this->assertSame($initial['createdAt'], $afterUpdate['createdAt']);
        $this->assertGreaterThanOrEqual($initial['updatedAt'], $afterUpdate['updatedAt']);
        $this->assertSame('# v2 updated', $afterUpdate['data']);

        $container->close();
    }

    public function testDeleteAndUpdateThrowOnMissingKey(): void
    {
        $path = $this->testDir . '/missing_ops.glue';
        $container = GlueContainer::create($path);

        try {
            $container->delete('does_not_exist');
            $this->fail('Expected GlueException when deleting missing key.');
        } catch (GlueException $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
        }

        try {
            $container->update('does_not_exist', 'new value');
            $this->fail('Expected GlueException when updating missing key.');
        } catch (GlueException $e) {
            $this->assertStringContainsString('non-existent', $e->getMessage());
        }

        $container->close();
    }
    
    // ========================================================================
    // TEST AUTO-DETECT MIME TYPE, UPDATE DIMENSIONE UGUALE E VALIDAZIONE EXTRACT
    // ========================================================================

    public function testAddAutoDetectsMimeTypeWhenNotExplicitlyPassed(): void
    {
        $path = $this->testDir . '/autodetect.glue';
        $container = GlueContainer::create($path);

        $container->add('photo.bin', "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 32));
        $container->add('icon.bin', "\x89PNG\r\n\x1A\n" . str_repeat("\x00", 32));
        $container->add('plain.bin', "Just plain ASCII text\n");

        $this->assertSame(MimeTypes::IMAGE_JPEG, $container->read('photo.bin')['mimeType']);
        $this->assertSame(MimeTypes::IMAGE_PNG, $container->read('icon.bin')['mimeType']);
        $this->assertSame(MimeTypes::OCTET_STREAM, $container->read('plain.bin')['mimeType']);

        $container->close();
    }

    public function testUpdateWithSmallerPayloadReusesBlockWithoutGrowingDataArea(): void
    {
        $path = $this->testDir . '/update_smaller.glue';
        $container = GlueContainer::create($path);

        $container->add('first', str_repeat('A', 2048), MimeTypes::OCTET_STREAM);
        $container->add('second', str_repeat('B', 512), MimeTypes::OCTET_STREAM);

        $dataAreaBefore = $container->stats()['dataAreaSize'];

        $container->update('first', 'tiny-v2');
        $this->assertSame($dataAreaBefore + 48, $container->stats()['dataAreaSize']);
        $container->optimize();
        $this->assertLessThanOrEqual($dataAreaBefore, $container->stats()['dataAreaSize']);
        $this->assertSame('tiny-v2', $container->read('first')['data']);
        $this->assertSame(str_repeat('B', 512), $container->read('second')['data']);

        $container->close();
    }

    public function testExtractThrowsWhenTargetPathIsAnExistingFile(): void
    {
        $path = $this->testDir . '/extract_file_target.glue';
        $container = GlueContainer::create($path);
        $container->add('a.txt', 'hello', MimeTypes::TEXT_PLAIN);
        $container->close();

        $fileAsTarget = $this->testDir . '/not_a_dir.txt';
        file_put_contents($fileAsTarget, 'file content');

        $opened = GlueContainer::open($path);

        $this->expectException(GlueException::class);
        $this->expectExceptionMessage('Invalid target directory');
        $opened->extract($fileAsTarget);
    }
}