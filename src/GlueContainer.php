<?php

declare(strict_types=1);

namespace Glue;

use Glue\Exception\GlueException;

/**
 * Reference PHP implementation of the GLUE v1.0 binary container format.
 *
 * Layout:
 * Fixed Header (64B) -> Data Area -> Key Store -> Index Area -> Free-Space Map -> Commit Footer (32B)
 */
class GlueContainer
{
    public const MAGIC_HEADER = "GLUE\x00\x01";
    public const MAGIC_RECORD = 'REC1';
    public const MAGIC_FOOTER = "GLUEEND\x00";

    public const VERSION_1_0 = 0x0100; // checksums: FNV-1a 64-bit (payload + index)
    public const VERSION_2_0 = 0x0200; // same layout as 1.0; checksums: CRC32 (zero-extended to 64 bit)

    public const FLAG_COMPRESSED = 0x01;
    public const FLAG_ENCRYPTED  = 0x02;
    public const FLAG_READ_ONLY  = 0x04;

    public const STATUS_DELETED = 0x0000;
    public const STATUS_ACTIVE  = 0x0001;

    public const STATE_CLEAN = 0x0000;
    public const STATE_DIRTY = 0x0001;

    public const HEADER_SIZE        = 64;
    public const RECORD_HEADER_SIZE = 40;
    public const INDEX_ENTRY_SIZE   = 64;
    public const FREE_ENTRY_SIZE    = 16;
    public const FOOTER_SIZE        = 32;
    public const MIN_SPLIT_BLOCK    = 48; // 40B record header + 8B minimum aligned slot
    public const MAX_KEY_LENGTH     = 65535;

    public const JOURNAL_MAGIC  = 'GLUEJRN1';
    public const JOURNAL_SUFFIX = '.journal';

    private string $filePath;

    /** @var resource|null */
    private $handle = null;

    private bool $readOnly = false;
    private int $flags = 0;
    private int $version = self::VERSION_2_0;
    private int $dataAreaStart = self::HEADER_SIZE;
    private int $keyStoreOffset = self::HEADER_SIZE;
    private int $indexOffset = self::HEADER_SIZE;
    private int $freeMapOffset = self::HEADER_SIZE;
    private int $deletedCount = 0;

    /**
     * In-memory active index keyed by UTF-8 key string.
     *
     * @var array<string, array{
     *     keyOffset: int,
     *     keyLength: int,
     *     status: int,
     *     checksum: int,
     *     dataOffset: int,
     *     payloadLength: int,
     *     allocatedSize: int,
     *     mimeType: int,
     *     createdAt: int,
     *     updatedAt: int
     * }>
     */
    private array $index = [];

    /**
     * In-memory free blocks in the Data Area.
     *
     * @var array<int, array{offset: int, size: int}>
     */
    private array $freeMap = [];

    /** Bytes of the rollback journal of the transaction in progress (kept for in-process rollback). */
    private ?string $txnJournal = null;

    private function __construct(string $filePath, bool $readOnly)
    {
        $this->filePath = $filePath;
        $this->readOnly = $readOnly;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Opens an existing .glue container, performs crash recovery if needed,
     * and loads the active index and free-space map into memory.
     *
     * @throws GlueException
     */
    public static function open(string $filePath, bool $readOnly = false): self
    {
        if (!is_file($filePath)) {
            throw new GlueException("GLUE container file not found: {$filePath}");
        }

        $mode = $readOnly ? 'rb' : 'c+b';
        $handle = @fopen($filePath, $mode);
        if ($handle === false) {
            throw new GlueException("Unable to open GLUE container: {$filePath}");
        }

        $container = new self($filePath, $readOnly);
        $container->handle = $handle;

        $lockType = $readOnly ? LOCK_SH : LOCK_EX;
        if (!flock($handle, $lockType)) {
            $container->close();
            throw new GlueException("Unable to acquire file lock on: {$filePath}");
        }

        try {
            $container->initializeFromDisk();
        } catch (\Throwable $e) {
            $container->close();
            throw $e instanceof GlueException
                ? $e
                : new GlueException('Failed opening GLUE container: ' . $e->getMessage(), 0, $e);
        }

        flock($handle, LOCK_UN);

        return $container;
    }

    /**
     * Creates a new empty .glue container file (96 bytes: 64B header + 32B clean footer).
     *
     * $formatVersion 2 (default) uses CRC32 checksums (fast, built into PHP); 1 creates a legacy 1.0
     * file with FNV-1a 64-bit checksums that 1.x libraries can still open.
     *
     * @throws GlueException
     */
    public static function create(
        string $filePath,
        int $flags = 0,
        bool $overwrite = false,
        int $formatVersion = 2
    ): self {
        if ($formatVersion !== 1 && $formatVersion !== 2) {
            throw new GlueException("Unsupported formatVersion: {$formatVersion} (use 1 or 2)");
        }
        if (file_exists($filePath) && !$overwrite) {
            throw new GlueException("GLUE container already exists: {$filePath}");
        }

        $handle = @fopen($filePath, 'c+b');
        if ($handle === false) {
            throw new GlueException("Unable to create GLUE container: {$filePath}");
        }

        $container = new self($filePath, false);
        $container->handle = $handle;
        @unlink($filePath . self::JOURNAL_SUFFIX); // stale journal of an overwritten file

        if (!flock($handle, LOCK_EX)) {
            $container->close();
            throw new GlueException("Unable to lock new GLUE container: {$filePath}");
        }

        try {
            ftruncate($handle, 0);
            rewind($handle);

            $container->flags = $flags & ~self::FLAG_READ_ONLY;
            $container->version = $formatVersion === 2 ? self::VERSION_2_0 : self::VERSION_1_0;
            $container->dataAreaStart = self::HEADER_SIZE;
            $container->keyStoreOffset = self::HEADER_SIZE;
            $container->indexOffset = self::HEADER_SIZE;
            $container->freeMapOffset = self::HEADER_SIZE;
            $container->deletedCount = 0;
            $container->index = [];
            $container->freeMap = [];

            $now = time();
            $indexChecksum = $container->checksum('');

            $container->writeFooterAt(self::HEADER_SIZE, $indexChecksum, self::STATE_CLEAN, $now);
            $container->writeHeader(0, 0);
            $container->flushSync();
        } catch (\Throwable $e) {
            $container->close();
            throw $e instanceof GlueException
                ? $e
                : new GlueException('Failed creating GLUE container: ' . $e->getMessage(), 0, $e);
        }

        flock($handle, LOCK_UN);

        return $container;
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            @fflush($this->handle);
            @flock($this->handle, LOCK_UN);
            @fclose($this->handle);
            $this->handle = null;
        }
    }

    /**
     * Adds a new object to the container.
     *
     * @throws GlueException
     */
    public function add(string $key, string $payload, ?int $mimeType = null): void
    {
        $this->assertWritable();
        $this->assertValidKey($key);

        if (isset($this->index[$key])) {
            throw new GlueException("Key already exists in container: {$key}");
        }

        $handle = $this->assertHandle();
        if (!flock($handle, LOCK_EX)) {
            throw new GlueException('Unable to acquire LOCK_EX for add().');
        }

        try {
            $now = time();
            $resolvedMime = $mimeType ?? MimeTypes::detectFromContent($payload);
            $payloadLen = strlen($payload);
            $allocSize = self::align8($payloadLen);
            $totalNeeded = self::RECORD_HEADER_SIZE + $allocSize;
            $payloadChecksum = $this->checksum($payload);
            $keyHash = self::fnv1a64($key);

            $this->beginTxn();

            $newFreeMap = $this->freeMap;
            $dataOffset = $this->allocateBlock($newFreeMap, $totalNeeded);
            $appendedAtEnd = ($dataOffset === $this->keyStoreOffset);

            $this->writeRecord($dataOffset, $keyHash, $payload, $payloadLen, $allocSize, self::STATUS_ACTIVE, $now);

            $newKeyStoreOffset = $appendedAtEnd
                ? $this->keyStoreOffset + $totalNeeded
                : $this->keyStoreOffset;

            $newIndex = $this->index;
            $newIndex[$key] = [
                'keyOffset'     => 0,
                'keyLength'     => strlen($key),
                'status'        => self::STATUS_ACTIVE,
                'checksum'      => $payloadChecksum,
                'dataOffset'    => $dataOffset,
                'payloadLength' => $payloadLen,
                'allocatedSize' => $allocSize,
                'mimeType'      => $resolvedMime,
                'createdAt'     => $now,
                'updatedAt'     => $now,
            ];

            $this->commitSnapshot($newKeyStoreOffset, $newIndex, $newFreeMap, $this->deletedCount, $now);

            $this->keyStoreOffset = $newKeyStoreOffset;
            $this->index = $newIndex;
            $this->freeMap = $newFreeMap;
            $this->commitTxn();
        } catch (\Throwable $e) {
            $this->rollbackCurrentTxn();
            throw $e;
        } finally {
            flock($handle, LOCK_UN);
        }
    }

    /**
     * Reads an object payload and metadata by key.
     *
     * @return array{key: string, data: string, mimeType: int, size: int, checksum: int, createdAt: int, updatedAt: int}
     * @throws GlueException
     */
    public function read(string $key, bool $verifyChecksum = true): array
    {
        if (!isset($this->index[$key])) {
            throw new GlueException("Key not found in container: {$key}");
        }

        $entry = $this->index[$key];
        $handle = $this->assertHandle();

        if (!flock($handle, LOCK_SH)) {
            throw new GlueException('Unable to acquire LOCK_SH for read().');
        }

        try {
            $recordOffset = $entry['dataOffset'];
            $record = $this->readRecordHeaderAt($recordOffset);

            if ($record['status'] !== self::STATUS_ACTIVE) {
                throw new GlueException("Record for key '{$key}' is marked as DELETED.");
            }

            if ($record['payloadLength'] !== $entry['payloadLength']) {
                throw new GlueException("Payload length mismatch for key '{$key}'.");
            }

            $payloadOffset = $recordOffset + self::RECORD_HEADER_SIZE;
            $data = $entry['payloadLength'] > 0
                ? $this->readExactAt($payloadOffset, $entry['payloadLength'])
                : '';

            if ($verifyChecksum) {
                $actualChecksum = $this->checksum($data);
                if ($actualChecksum !== $entry['checksum']) {
                    throw new GlueException("Payload checksum mismatch for key '{$key}'.");
                }
            }

            return [
                'key'       => $key,
                'data'      => $data,
                'mimeType'  => $entry['mimeType'],
                'size'      => $entry['payloadLength'],
                'checksum'  => $entry['checksum'],
                'createdAt' => $entry['createdAt'],
                'updatedAt' => $entry['updatedAt'],
            ];
        } finally {
            flock($handle, LOCK_UN);
        }
    }

    /**
     * Updates an existing object payload (copy-on-write metadata + free block reuse).
     *
     * @throws GlueException
     */
    public function update(string $key, string $payload, ?int $mimeType = null): void
    {
        $this->assertWritable();

        if (!isset($this->index[$key])) {
            throw new GlueException("Cannot update non-existent key: {$key}");
        }

        $handle = $this->assertHandle();
        if (!flock($handle, LOCK_EX)) {
            throw new GlueException('Unable to acquire LOCK_EX for update().');
        }

        try {
            $now = time();
            $oldEntry = $this->index[$key];
            $resolvedMime = $mimeType ?? $oldEntry['mimeType'];
            $payloadLen = strlen($payload);
            $allocSize = self::align8($payloadLen);
            $totalNeeded = self::RECORD_HEADER_SIZE + $allocSize;
            $payloadChecksum = $this->checksum($payload);
            $keyHash = self::fnv1a64($key);

            $this->beginTxn();

            $newFreeMap = $this->freeMap;
            $newDataOffset = $this->allocateBlock($newFreeMap, $totalNeeded);
            $appendedAtEnd = ($newDataOffset === $this->keyStoreOffset);

            $this->writeRecord($newDataOffset, $keyHash, $payload, $payloadLen, $allocSize, self::STATUS_ACTIVE, $now);

            $oldBlockOffset = $oldEntry['dataOffset'];
            $oldBlockSize = self::RECORD_HEADER_SIZE + $oldEntry['allocatedSize'];
            $this->addFreeBlock($newFreeMap, $oldBlockOffset, $oldBlockSize);

            $newKeyStoreOffset = $appendedAtEnd
                ? $this->keyStoreOffset + $totalNeeded
                : $this->keyStoreOffset;

            $newIndex = $this->index;
            $newIndex[$key] = [
                'keyOffset'     => 0,
                'keyLength'     => strlen($key),
                'status'        => self::STATUS_ACTIVE,
                'checksum'      => $payloadChecksum,
                'dataOffset'    => $newDataOffset,
                'payloadLength' => $payloadLen,
                'allocatedSize' => $allocSize,
                'mimeType'      => $resolvedMime,
                'createdAt'     => $oldEntry['createdAt'],
                'updatedAt'     => $now,
            ];

            $newDeletedCount = $this->deletedCount + 1;

            $this->commitSnapshot($newKeyStoreOffset, $newIndex, $newFreeMap, $newDeletedCount, $now);

            $this->keyStoreOffset = $newKeyStoreOffset;
            $this->index = $newIndex;
            $this->freeMap = $newFreeMap;
            $this->deletedCount = $newDeletedCount;
            $this->commitTxn();
            $this->markDeleted([$oldBlockOffset]);
        } catch (\Throwable $e) {
            $this->rollbackCurrentTxn();
            throw $e;
        } finally {
            flock($handle, LOCK_UN);
        }
    }

    /**
     * Logically deletes an object and registers its Data Area slot in the Free-Space Map.
     *
     * @throws GlueException
     */
    public function delete(string $key): void
    {
        $this->assertWritable();

        if (!isset($this->index[$key])) {
            throw new GlueException("Key not found in container: {$key}");
        }

        $handle = $this->assertHandle();
        if (!flock($handle, LOCK_EX)) {
            throw new GlueException('Unable to acquire LOCK_EX for delete().');
        }

        try {
            $now = time();
            $entry = $this->index[$key];
            $blockOffset = $entry['dataOffset'];
            $blockSize = self::RECORD_HEADER_SIZE + $entry['allocatedSize'];

            $this->beginTxn();

            $newIndex = $this->index;
            unset($newIndex[$key]);

            $newFreeMap = $this->freeMap;
            $this->addFreeBlock($newFreeMap, $blockOffset, $blockSize);

            $newDeletedCount = $this->deletedCount + 1;

            $this->commitSnapshot($this->keyStoreOffset, $newIndex, $newFreeMap, $newDeletedCount, $now);

            $this->index = $newIndex;
            $this->freeMap = $newFreeMap;
            $this->deletedCount = $newDeletedCount;
            $this->commitTxn();
            $this->markDeleted([$blockOffset]);
        } catch (\Throwable $e) {
            $this->rollbackCurrentTxn();
            throw $e;
        } finally {
            flock($handle, LOCK_UN);
        }
    }

    public function exists(string $key): bool
    {
        return isset($this->index[$key]);
    }

    /**
     * @return string[]
     */
    public function keys(): array
    {
        return array_keys($this->index);
    }

    /**
     * @return array{
     *     objectCount: int,
     *     deletedCount: int,
     *     freeBlocks: int,
     *     freeBytes: int,
     *     dataAreaSize: int,
     *     keyStoreSize: int,
     *     indexSize: int,
     *     freeMapSize: int,
     *     fileSize: int,
     *     fragmentationRatio: float
     * }
     */
    public function stats(): array
    {
        $objectCount = count($this->index);
        $totalRecords = $objectCount + $this->deletedCount;
        $fragRatio = $totalRecords > 0 ? (float) ($this->deletedCount / $totalRecords) : 0.0;

        $freeBytes = 0;
        foreach ($this->freeMap as $block) {
            $freeBytes += $block['size'];
        }

        $fileSize = is_file($this->filePath) ? (int) filesize($this->filePath) : 0;

        return [
            'objectCount'        => $objectCount,
            'deletedCount'       => $this->deletedCount,
            'freeBlocks'         => count($this->freeMap),
            'freeBytes'          => $freeBytes,
            'dataAreaSize'       => max(0, $this->keyStoreOffset - $this->dataAreaStart),
            'keyStoreSize'       => max(0, $this->indexOffset - $this->keyStoreOffset),
            'indexSize'          => max(0, $this->freeMapOffset - $this->indexOffset),
            'freeMapSize'        => count($this->freeMap) * self::FREE_ENTRY_SIZE,
            'fileSize'           => $fileSize,
            'fragmentationRatio' => $fragRatio,
        ];
    }

    public function needsOptimize(float $threshold = 0.25): bool
    {
        $stats = $this->stats();
        return $stats['fragmentationRatio'] > $threshold;
    }

    /**
     * Atomically compacts the container into a temporary file in the same directory
     * and replaces the target container via rename().
     *
     * @throws GlueException
     */
    public function optimize(bool $upgrade = false): void
    {
        $this->assertWritable();

        // $upgrade = true converts a format 1.x file to 2.0 (CRC32 checksums recomputed from the payload).
        // The result cannot be opened by 1.x libraries, so the conversion is never implicit.
        $targetVersion = $upgrade ? self::VERSION_2_0 : $this->version;
        $convert = $targetVersion !== $this->version;

        $handle = $this->assertHandle();
        if (!flock($handle, LOCK_EX)) {
            throw new GlueException('Unable to acquire LOCK_EX for optimize().');
        }

        $tmpPath = $this->filePath . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        $tmpHandle = @fopen($tmpPath, 'c+b');
        if ($tmpHandle === false) {
            flock($handle, LOCK_UN);
            throw new GlueException("Unable to create temporary file for optimize(): {$tmpPath}");
        }

        try {
            $now = time();
            $cursor = self::HEADER_SIZE;
            $keyPool = '';
            $compactedIndex = [];

            foreach ($this->index as $key => $entry) {
                $recordOffset = $entry['dataOffset'];
                $record = $this->readRecordHeaderAt($recordOffset);

                if ($record['status'] !== self::STATUS_ACTIVE) {
                    continue;
                }

                $payloadOffset = $recordOffset + self::RECORD_HEADER_SIZE;
                $payload = $entry['payloadLength'] > 0
                    ? $this->readExactAt($payloadOffset, $entry['payloadLength'])
                    : '';

                $allocSize = self::align8($entry['payloadLength']);
                $paddingLen = $allocSize - $entry['payloadLength'];
                $padding = $paddingLen > 0 ? str_repeat("\x00", $paddingLen) : '';
                $recordBytes = $this->packRecordHeader(
                    self::fnv1a64($key),
                    $entry['payloadLength'],
                    $allocSize,
                    self::STATUS_ACTIVE,
                    $now
                ) . $payload . $padding;

                $this->writeExactToHandle($tmpHandle, $cursor, $recordBytes);

                $keyOffsetInPool = strlen($keyPool);
                $keyPool .= $key;

                if ($convert) {
                    // verify against the OLD checksum before re-stamping with the new one
                    if ($this->checksum($payload) !== $entry['checksum']) {
                        throw new GlueException("Payload checksum mismatch for key '{$key}' during conversion.");
                    }
                    $newChecksum = self::checksumFor($targetVersion, $payload);
                } else {
                    $newChecksum = $entry['checksum'];
                }

                $compactedIndex[$key] = [
                    'keyOffset'     => $keyOffsetInPool,
                    'keyLength'     => strlen($key),
                    'status'        => self::STATUS_ACTIVE,
                    'checksum'      => $newChecksum,
                    'dataOffset'    => $cursor,
                    'payloadLength' => $entry['payloadLength'],
                    'allocatedSize' => $allocSize,
                    'mimeType'      => $entry['mimeType'],
                    'createdAt'     => $entry['createdAt'],
                    'updatedAt'     => $entry['updatedAt'],
                ];

                $cursor += strlen($recordBytes);
            }

            $newKeyStoreOffset = $cursor;
            $this->writeExactToHandle($tmpHandle, $newKeyStoreOffset, $keyPool);

            $newIndexOffset = $newKeyStoreOffset + strlen($keyPool);
            $indexBytes = '';
            foreach ($compactedIndex as $key => $meta) {
                $absKeyOffset = $newKeyStoreOffset + $meta['keyOffset'];
                $compactedIndex[$key]['keyOffset'] = $absKeyOffset;
                $indexBytes .= $this->packIndexEntry(
                    $absKeyOffset,
                    $meta['keyLength'],
                    self::STATUS_ACTIVE,
                    $meta['checksum'],
                    $meta['dataOffset'],
                    $meta['payloadLength'],
                    $meta['allocatedSize'],
                    $meta['mimeType'],
                    $meta['createdAt'],
                    $meta['updatedAt']
                );
            }

            $this->writeExactToHandle($tmpHandle, $newIndexOffset, $indexBytes);

            $newFreeMapOffset = $newIndexOffset + strlen($indexBytes);
            $indexChecksum = self::checksumFor($targetVersion, $indexBytes);

            $footerBytes = $this->packFooter($indexChecksum, self::STATE_CLEAN, $now);
            $this->writeExactToHandle($tmpHandle, $newFreeMapOffset, $footerBytes);

            $headerBytes = $this->packHeader(
                self::HEADER_SIZE,
                $newKeyStoreOffset,
                $newIndexOffset,
                $newFreeMapOffset,
                count($compactedIndex),
                0,
                $targetVersion
            );
            $this->writeExactToHandle($tmpHandle, 0, $headerBytes);

            fflush($tmpHandle);
            ftruncate($tmpHandle, $newFreeMapOffset + self::FOOTER_SIZE);
            fflush($tmpHandle);
            // the compacted copy must be on disk BEFORE it replaces the original
            if (function_exists('fsync') && !@fsync($tmpHandle)) {
                throw new GlueException('Failed to fsync the compacted container.');
            }
            fclose($tmpHandle);
            $tmpHandle = null;

            // Close current handle before atomic replace (required on Windows, safe on POSIX)
            fclose($handle);
            $this->handle = null;

            if (!@rename($tmpPath, $this->filePath)) {
                throw new GlueException("Atomic rename failed from {$tmpPath} to {$this->filePath}");
            }

            $this->fsyncDir();

            $reopened = @fopen($this->filePath, 'c+b');
            if ($reopened === false) {
                throw new GlueException("Unable to reopen compacted container: {$this->filePath}");
            }

            $this->handle = $reopened;
            $this->version = $targetVersion;
            $this->dataAreaStart = self::HEADER_SIZE;
            $this->keyStoreOffset = $newKeyStoreOffset;
            $this->indexOffset = $newIndexOffset;
            $this->freeMapOffset = $newFreeMapOffset;
            $this->deletedCount = 0;
            $this->index = $compactedIndex;
            $this->freeMap = [];
        } catch (\Throwable $e) {
            if (is_resource($tmpHandle)) {
                @fclose($tmpHandle);
            }
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
            if (!is_resource($this->handle)) {
                $reopened = @fopen($this->filePath, $this->readOnly ? 'rb' : 'c+b');
                if ($reopened !== false) {
                    $this->handle = $reopened;
                }
            }
            throw $e instanceof GlueException
                ? $e
                : new GlueException('optimize() failed: ' . $e->getMessage(), 0, $e);
        } finally {
            if (is_resource($this->handle)) {
                flock($this->handle, LOCK_UN);
            }
        }
    }

    /**
     * Extracts all active objects into a target directory.
     *
     * @throws GlueException
     */
    public function extract(string $targetDir): int
    {
        if (is_file($targetDir)) {
            throw new GlueException("Invalid target directory: {$targetDir}");
        }

        if (!is_dir($targetDir) && !@mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            throw new GlueException("Unable to create target directory: {$targetDir}");
        }

        $baseReal = realpath($targetDir);
        if ($baseReal === false) {
            throw new GlueException("Invalid target directory: {$targetDir}");
        }

        $count = 0;
        foreach ($this->keys() as $key) {
            $item = $this->read($key, true);
            $safeRelative = ltrim(str_replace(['\\', "\0"], ['/', ''], $key), '/');
            $destPath = $baseReal . DIRECTORY_SEPARATOR . $safeRelative;

            $destRealDir = realpath(dirname($destPath));
            if ($destRealDir === false) {
                if (!@mkdir(dirname($destPath), 0775, true) && !is_dir(dirname($destPath))) {
                    throw new GlueException('Unable to create subdirectory for key: ' . $key);
                }
                $destRealDir = realpath(dirname($destPath));
            }

            if ($destRealDir === false || !str_starts_with($destRealDir . DIRECTORY_SEPARATOR, $baseReal . DIRECTORY_SEPARATOR)) {
                throw new GlueException("Path traversal blocked for key: {$key}");
            }

            if (@file_put_contents($destPath, $item['data']) === false) {
                throw new GlueException("Failed writing extracted file: {$destPath}");
            }

            $count++;
        }

        return $count;
    }

    /**
     * Initializes container state and runs automatic recovery if the footer indicates DIRTY.
     *
     * @throws GlueException
     */
    private function initializeFromDisk(): void
    {
        $this->recoverJournal();
        $fileSize = $this->getFileSize();
        if ($fileSize < self::HEADER_SIZE + self::FOOTER_SIZE) {
            throw new GlueException('File is too small to be a valid GLUE v1 container.');
        }

        $headerBytes = $this->readExactAt(0, self::HEADER_SIZE);
        $header = $this->unpackHeader($headerBytes);

        if ($header['magic'] !== self::MAGIC_HEADER) {
            throw new GlueException('Invalid GLUE header magic bytes.');
        }

        $majorVersion = ($header['version'] >> 8) & 0xFF;
        if ($majorVersion !== 1 && $majorVersion !== 2) {
            throw new GlueException('Unsupported GLUE major version: ' . $majorVersion);
        }

        $expectedCrc = crc32(substr($headerBytes, 0, 60));
        if ($header['headerCrc'] !== $expectedCrc) {
            throw new GlueException('GLUE header CRC32 mismatch.');
        }

        $this->version = (int) $header['version'];
        $this->flags = $header['flags'];
        $this->dataAreaStart = $header['dataAreaStart'];
        $this->keyStoreOffset = $header['keyStoreOffset'];
        $this->indexOffset = $header['indexOffset'];
        $this->freeMapOffset = $header['freeMapOffset'];
        $this->deletedCount = $header['deletedCount'];
        $this->validateLayout($fileSize);

        $footer = $this->readFooterAt($fileSize - self::FOOTER_SIZE);
        $footerValid = ($footer['magic'] === self::MAGIC_FOOTER);
        $isDirty = !$footerValid || ($footer['stateFlag'] === self::STATE_DIRTY);

        if ($isDirty && !$this->readOnly) {
            $this->recoverFromDirtyState($header);
        }

        $this->loadIndexAndFreeMap($header['objectCount'], $isDirty ? null : $footer['indexChecksum']);
    }

    /**
     * Rejects headers whose region offsets are out of order or outside the file (PHP integers are signed,
     * so 64-bit values >= 2^63 arrive negative and fail the ordering test as well).
     *
     * Everything read or written later is derived from these offsets, so a damaged or hostile file
     * must fail here with a GlueException instead of causing huge seeks, allocations or sparse growth.
     *
     * @throws GlueException
     */
    private function validateLayout(int $fileSize): void
    {
        if (
            !(self::HEADER_SIZE <= $this->dataAreaStart
                && $this->dataAreaStart <= $this->keyStoreOffset
                && $this->keyStoreOffset <= $this->indexOffset
                && $this->indexOffset <= $this->freeMapOffset
                && $this->freeMapOffset <= $fileSize)
        ) {
            throw new GlueException('Corrupt GLUE header: region offsets are inconsistent with the file size.');
        }
    }

    /**
     * Restores the last committed snapshot referenced by the Fixed Header.
     *
     * @param array<string, int|string> $header
     * @throws GlueException
     */
    private function recoverFromDirtyState(array $header): void
    {
        $indexLen = max(0, $header['freeMapOffset'] - $header['indexOffset']);
        $indexBytes = $indexLen > 0 ? $this->readExactAt($header['indexOffset'], $indexLen) : '';
        $indexChecksum = $this->checksum($indexBytes);

        $freeMapBytes = $this->readFreeMapBytesFromDisk($header['freeMapOffset']);
        $recoveredFooterOffset = $header['freeMapOffset'] + strlen($freeMapBytes);

        $this->writeFooterAt($recoveredFooterOffset, $indexChecksum, self::STATE_CLEAN, time());
        $this->flushSync();
        ftruncate($this->assertHandle(), $recoveredFooterOffset + self::FOOTER_SIZE);
        $this->flushSync();
    }

    /**
     * @throws GlueException
     */
    private function loadIndexAndFreeMap(int $objectCount, ?int $expectedIndexChecksum): void
    {
        $indexSize = max(0, $this->freeMapOffset - $this->indexOffset);
        $expectedIndexBytes = $objectCount * self::INDEX_ENTRY_SIZE;
        if ($indexSize !== $expectedIndexBytes) {
            throw new GlueException('Index area size does not match object count.');
        }

        $indexBytes = $indexSize > 0 ? $this->readExactAt($this->indexOffset, $indexSize) : '';
        if ($expectedIndexChecksum !== null && $this->checksum($indexBytes) !== $expectedIndexChecksum) {
            throw new GlueException('Index checksum mismatch against Commit Footer.');
        }

        $loadedIndex = [];
        for ($i = 0; $i < $objectCount; $i++) {
            $rawEntry = substr($indexBytes, $i * self::INDEX_ENTRY_SIZE, self::INDEX_ENTRY_SIZE);
            $entry = unpack(
                'PkeyOffset/vkeyLength/vstatus/Pchecksum/PdataOffset/PpayloadLength/PallocatedSize/vmimeType/vreserved/PcreatedAt/PupdatedAt',
                $rawEntry
            );
            if ($entry === false) {
                throw new GlueException('Failed unpacking index entry.');
            }

            if (
                $entry['keyLength'] > 0
                && !($this->keyStoreOffset <= $entry['keyOffset']
                    && $entry['keyOffset'] <= $this->indexOffset
                    && $entry['keyLength'] <= $this->indexOffset - $entry['keyOffset'])
            ) {
                throw new GlueException('Corrupt index entry: key lies outside the Key Store.');
            }
            if (
                $entry['status'] === self::STATUS_ACTIVE
                && !($this->dataAreaStart <= $entry['dataOffset']
                    && $entry['dataOffset'] <= $this->keyStoreOffset
                    && $entry['payloadLength'] >= 0
                    && $entry['payloadLength'] <= $entry['allocatedSize']
                    && $entry['allocatedSize'] <= $this->keyStoreOffset - $entry['dataOffset'] - self::RECORD_HEADER_SIZE)
            ) {
                throw new GlueException('Corrupt index entry: record lies outside the data area.');
            }

            $key = $entry['keyLength'] > 0
                ? $this->readExactAt($entry['keyOffset'], $entry['keyLength'])
                : '';

            $loadedIndex[$key] = [
                'keyOffset'     => $entry['keyOffset'],
                'keyLength'     => $entry['keyLength'],
                'status'        => $entry['status'],
                'checksum'      => $entry['checksum'],
                'dataOffset'    => $entry['dataOffset'],
                'payloadLength' => $entry['payloadLength'],
                'allocatedSize' => $entry['allocatedSize'],
                'mimeType'      => $entry['mimeType'],
                'createdAt'     => $entry['createdAt'],
                'updatedAt'     => $entry['updatedAt'],
            ];
        }

        $freeMap = $this->parseFreeMap($this->readFreeMapBytesFromDisk($this->freeMapOffset));
        if (!$this->readOnly) {
            $this->checkNoOverlap($loadedIndex, $freeMap);
        }
        $this->index = $loadedIndex;
        $this->freeMap = $freeMap;
    }

    /**
     * A writer allocates from the free map, so overlapping blocks would overwrite live data.
     *
     * @param array<string, array<string, int>> $index
     * @param array<int, array{offset: int, size: int}> $freeMap
     * @throws GlueException
     */
    private function checkNoOverlap(array $index, array $freeMap): void
    {
        $spans = [];
        foreach ($index as $meta) {
            if ($meta['status'] === self::STATUS_ACTIVE) {
                $spans[] = [$meta['dataOffset'], $meta['dataOffset'] + self::RECORD_HEADER_SIZE + $meta['allocatedSize']];
            }
        }
        foreach ($freeMap as $block) {
            $spans[] = [$block['offset'], $block['offset'] + $block['size']];
        }
        usort($spans, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $previousEnd = 0;
        foreach ($spans as [$start, $end]) {
            if ($start < $previousEnd) {
                throw new GlueException('Corrupt container: overlapping records or free blocks.');
            }
            $previousEnd = $end;
        }
    }

    /**
     * Writes updated Key Store, Index Area, Free-Space Map, Footer, and Fixed Header.
     *
     * @param array<string, array<string, int>> $newIndex
     * @param array<int, array{offset: int, size: int}> $newFreeMap
     * @throws GlueException
     */
    private function commitSnapshot(
        int $newKeyStoreOffset,
        array $newIndex,
        array $newFreeMap,
        int $newDeletedCount,
        int $timestamp
    ): void {
        // Atomicity comes from the rollback journal published by beginTxn(), not from the write order.
        $keyPool = '';
        foreach ($newIndex as $key => $meta) {
            $meta['keyOffset'] = $newKeyStoreOffset + strlen($keyPool);
            $newIndex[$key] = $meta;
            $keyPool .= $key;
        }

        $newIndexOffset = $newKeyStoreOffset + strlen($keyPool);
        $indexBytes = '';
        foreach ($newIndex as $meta) {
            $indexBytes .= $this->packIndexEntry(
                $meta['keyOffset'],
                $meta['keyLength'],
                $meta['status'],
                $meta['checksum'],
                $meta['dataOffset'],
                $meta['payloadLength'],
                $meta['allocatedSize'],
                $meta['mimeType'],
                $meta['createdAt'],
                $meta['updatedAt']
            );
        }

        $newFreeMapOffset = $newIndexOffset + strlen($indexBytes);
        $freeMapBytes = '';
        foreach ($newFreeMap as $block) {
            $freeMapBytes .= pack('PP', $block['offset'], $block['size']);
        }

        $footerOffset = $newFreeMapOffset + strlen($freeMapBytes);
        $footer = $this->packFooter($this->checksum($indexBytes), self::STATE_CLEAN, $timestamp);

        $this->writeExactAt($newKeyStoreOffset, $keyPool . $indexBytes . $freeMapBytes . $footer);
        $this->writeHeaderAt(
            0,
            self::HEADER_SIZE,
            $newKeyStoreOffset,
            $newIndexOffset,
            $newFreeMapOffset,
            count($newIndex),
            $newDeletedCount
        );
        ftruncate($this->assertHandle(), $footerOffset + self::FOOTER_SIZE);
        $this->flushSync();

        $this->keyStoreOffset = $newKeyStoreOffset;
        $this->indexOffset    = $newIndexOffset;
        $this->freeMapOffset  = $newFreeMapOffset;
        $this->deletedCount   = $newDeletedCount;
        $this->index          = $newIndex;
        $this->freeMap        = $newFreeMap;
    }

    // ------------------------------------------------------------------ rollback journal

    private function journalPath(): string
    {
        return $this->filePath . self::JOURNAL_SUFFIX;
    }

    private function fsyncDir(): void
    {
        $dir = @fopen(dirname(realpath($this->filePath) ?: $this->filePath), 'rb');
        if ($dir !== false) {
            if (function_exists('fsync')) {
                @fsync($dir);
            }
            @fclose($dir);
        }
    }

    /** Durably creates the journal: write + fsync(file) + fsync(directory). */
    private function journalPublish(string $data): void
    {
        $jf = @fopen($this->journalPath(), 'wb');
        if ($jf === false) {
            throw new GlueException('Unable to write the rollback journal.');
        }
        $ok = (fwrite($jf, $data) === strlen($data)) && fflush($jf)
            && (!function_exists('fsync') || fsync($jf));
        fclose($jf);
        if (!$ok) {
            throw new GlueException('Unable to write the rollback journal.');
        }
        $this->fsyncDir();
    }

    /** Removes the journal and makes the removal durable (this is the commit point). */
    private function journalDiscard(): void
    {
        if (is_file($this->journalPath()) && !@unlink($this->journalPath())) {
            throw new GlueException('Unable to remove the rollback journal.');
        }
        $this->fsyncDir();
    }

    /** Saves the last committed snapshot (header + everything from the Key Store on). */
    private function beginTxn(): void
    {
        $handle = $this->assertHandle();
        fflush($handle);
        $fileSize = $this->getFileSize();
        $tailOff = min($this->keyStoreOffset, $fileSize);
        $header = $this->readExactAt(0, self::HEADER_SIZE);
        $tail = $fileSize > $tailOff ? $this->readExactAt($tailOff, $fileSize - $tailOff) : '';
        $body = pack('a8VPPP', self::JOURNAL_MAGIC, 1, $fileSize, $tailOff, strlen($tail)) . $header . $tail;
        $data = $body . pack('V', crc32($body));
        $this->journalPublish($data);
        $this->txnJournal = $data;
    }

    /**
     * @return array{0:int,1:int,2:string,3:string}|null [origSize, tailOff, header, tail] or null if torn/invalid
     */
    private function parseJournal(string $data): ?array
    {
        $head = 8 + 4 + 8 + 8 + 8;
        if (strlen($data) < $head + self::HEADER_SIZE + 4) {
            return null;
        }
        $h = unpack('a8magic/Vversion/PorigSize/PtailOff/PtailLen', $data);
        if ($h === false || $h['magic'] !== self::JOURNAL_MAGIC || $h['version'] !== 1) {
            return null;
        }
        if (strlen($data) !== $head + self::HEADER_SIZE + $h['tailLen'] + 4
            || $h['tailOff'] + $h['tailLen'] !== $h['origSize']) {
            return null;
        }
        $crc = unpack('Vcrc', substr($data, -4))['crc'];
        if (crc32(substr($data, 0, -4)) !== $crc) {
            return null;
        }

        return [
            $h['origSize'],
            $h['tailOff'],
            substr($data, $head, self::HEADER_SIZE),
            substr($data, $head + self::HEADER_SIZE, $h['tailLen']),
        ];
    }

    /** @param array{0:int,1:int,2:string,3:string} $parsed */
    private function applyJournal(array $parsed): void
    {
        [$origSize, $tailOff, $header, $tail] = $parsed;
        $this->writeExactAt($tailOff, $tail);
        $this->writeExactAt(0, $header);
        ftruncate($this->assertHandle(), $origSize);
        $this->flushSync();
    }

    private function rollbackCurrentTxn(): void
    {
        $data = $this->txnJournal;
        $this->txnJournal = null;
        if ($data === null) {
            return;
        }
        try {
            $parsed = $this->parseJournal($data);
            if ($parsed !== null) {
                $this->applyJournal($parsed);
            }
            $this->journalDiscard();
        } catch (\Throwable $e) {
            // the on-disk journal will be replayed by the next open()
        }
    }

    /** Commit point: after this the new snapshot is the only truth. */
    private function commitTxn(): void
    {
        $this->txnJournal = null;
        $this->journalDiscard();
    }

    /** A surviving journal at open() means a transaction was interrupted: roll it back. */
    private function recoverJournal(): void
    {
        $path = $this->journalPath();
        if (!is_file($path)) {
            return;
        }
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new GlueException('Unable to read the rollback journal.');
        }
        $parsed = $this->parseJournal($data);
        if ($this->readOnly) {
            if ($parsed !== null) {
                throw new GlueException(
                    'A hot rollback journal exists (interrupted write). Open the container read-write once to recover it.'
                );
            }
            return;
        }
        if ($parsed !== null) {
            $this->applyJournal($parsed);
        }
        // An unparsable journal is a torn one: it was never completed, so the container was not touched.
        $this->journalDiscard();
    }

    /** Cosmetic, best-effort: flags freed records as DELETED after the commit point. */
    private function markDeleted(array $offsets): void
    {
        try {
            foreach ($offsets as $off) {
                $this->writeRecordStatusAt($off, self::STATUS_DELETED);
            }
            fflush($this->assertHandle());
        } catch (GlueException $e) {
            // harmless: the block is already in the committed Free-Space Map
        }
    }

    /**
     * Best-Fit allocator over Free-Space Map; falls back to appending at current keyStoreOffset.
     *
     * @param array<int, array{offset: int, size: int}> $freeMap
     */
    private function allocateBlock(array &$freeMap, int $totalNeeded): int
    {
        $bestIndex = null;
        $bestSize = null;

        foreach ($freeMap as $idx => $block) {
            if ($block['size'] >= $totalNeeded) {
                if ($bestSize === null || $block['size'] < $bestSize) {
                    $bestIndex = $idx;
                    $bestSize = $block['size'];
                }
            }
        }

        if ($bestIndex === null) {
            return $this->keyStoreOffset;
        }

        $chosen = $freeMap[$bestIndex];
        $remainder = $chosen['size'] - $totalNeeded;

        if ($remainder >= self::MIN_SPLIT_BLOCK) {
            $freeMap[$bestIndex] = [
                'offset' => $chosen['offset'] + $totalNeeded,
                'size'   => $remainder,
            ];
        } else {
            unset($freeMap[$bestIndex]);
            $freeMap = array_values($freeMap);
        }

        return $chosen['offset'];
    }

    /**
     * Adds a freed block and merges adjacent free blocks to prevent fragmentation.
     *
     * @param array<int, array{offset: int, size: int}> $freeMap
     */
    private function addFreeBlock(array &$freeMap, int $offset, int $size): void
    {
        $freeMap[] = ['offset' => $offset, 'size' => $size];
        usort($freeMap, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);

        $merged = [];
        foreach ($freeMap as $block) {
            if (empty($merged)) {
                $merged[] = $block;
                continue;
            }

            $lastIdx = count($merged) - 1;
            $lastEnd = $merged[$lastIdx]['offset'] + $merged[$lastIdx]['size'];

            if ($lastEnd === $block['offset']) {
                $merged[$lastIdx]['size'] += $block['size'];
            } else {
                $merged[] = $block;
            }
        }

        $freeMap = $merged;
    }

    /**
     * @return array<int, array{offset: int, size: int}>
     */
    private function parseFreeMap(string $bytes): array
    {
        $len = strlen($bytes);
        $blocks = [];

        for ($offset = 0; $offset + self::FREE_ENTRY_SIZE <= $len; $offset += self::FREE_ENTRY_SIZE) {
            $entry = unpack('PblockOffset/PblockSize', substr($bytes, $offset, self::FREE_ENTRY_SIZE));
            if ($entry !== false && $entry['blockSize'] !== 0) {
                if (
                    !($entry['blockSize'] > 0
                        && $this->dataAreaStart <= $entry['blockOffset']
                        && $entry['blockOffset'] <= $this->keyStoreOffset
                        && $entry['blockSize'] <= $this->keyStoreOffset - $entry['blockOffset'])
                ) {
                    throw new GlueException('Corrupt Free-Space Map: block lies outside the data area.');
                }
                $blocks[] = [
                    'offset' => $entry['blockOffset'],
                    'size'   => $entry['blockSize'],
                ];
            }
        }

        return $blocks;
    }

    /**
     * @throws GlueException
     */
    private function readFreeMapBytesFromDisk(int $freeMapOffset): string
    {
        $fileSize = $this->getFileSize();
        $maxAvailable = max(0, $fileSize - $freeMapOffset);

        for ($pos = $freeMapOffset; $pos + self::FOOTER_SIZE <= $fileSize; $pos += self::FREE_ENTRY_SIZE) {
            $candidateFooter = $this->readExactAt($pos, self::FOOTER_SIZE);
            $unpacked = $this->unpackFooter($candidateFooter);
            if ($unpacked['magic'] === self::MAGIC_FOOTER) {
                return $this->readExactAt($freeMapOffset, $pos - $freeMapOffset);
            }
        }

        return $maxAvailable > 0 ? $this->readExactAt($freeMapOffset, $maxAvailable) : '';
    }

    /**
     * @throws GlueException
     */
    private function writeRecord(
        int $offset,
        int $keyHash,
        string $payload,
        int $payloadLen,
        int $allocSize,
        int $status,
        int $timestamp
    ): void {
        $paddingLen = $allocSize - $payloadLen;
        $padding = $paddingLen > 0 ? str_repeat("\x00", $paddingLen) : '';
        $header = $this->packRecordHeader($keyHash, $payloadLen, $allocSize, $status, $timestamp);
        $this->writeExactAt($offset, $header . $payload . $padding);
    }

    /**
     * @throws GlueException
     */
    private function writeRecordStatusAt(int $recordOffset, int $status): void
    {
        $record = $this->readRecordHeaderAt($recordOffset);
        $raw = $this->readExactAt($recordOffset, self::RECORD_HEADER_SIZE);

        $updatedPrefix = substr($raw, 0, 28) . pack('vv', $status, $record['reserved']);
        $newCrc = crc32($updatedPrefix);
        $updatedHeader = $updatedPrefix . pack('VV', $newCrc, $record['reserved2']);

        $this->writeExactAt($recordOffset, $updatedHeader);
    }

    /**
     * @return array{magic: string, keyHash: int, payloadLength: int, allocatedSize: int, status: int, reserved: int, recordCrc: int, reserved2: int}
     * @throws GlueException
     */
    private function readRecordHeaderAt(int $offset): array
    {
        $raw = $this->readExactAt($offset, self::RECORD_HEADER_SIZE);
        $unpacked = unpack(
            'a4magic/PkeyHash/PpayloadLength/PallocatedSize/vstatus/vreserved/VrecordCrc/Vreserved2',
            $raw
        );

        if ($unpacked === false || $unpacked['magic'] !== self::MAGIC_RECORD) {
            throw new GlueException("Invalid record header magic at offset {$offset}.");
        }

        $expectedCrc = crc32(substr($raw, 0, 32));
        if ($unpacked['recordCrc'] !== $expectedCrc) {
            throw new GlueException("Record header CRC32 mismatch at offset {$offset}.");
        }

        return $unpacked;
    }

    private function packRecordHeader(int $keyHash, int $payloadLen, int $allocSize, int $status, int $timestamp): string
    {
        $prefix = pack(
            'a4PPPvv',
            self::MAGIC_RECORD,
            $keyHash,
            $payloadLen,
            $allocSize,
            $status,
            0
        );
        $crc = crc32($prefix);

        return $prefix . pack('VV', $crc, 0);
    }

    private function packIndexEntry(
        int $keyOffset,
        int $keyLength,
        int $status,
        int $checksum,
        int $dataOffset,
        int $payloadLength,
        int $allocatedSize,
        int $mimeType,
        int $createdAt,
        int $updatedAt
    ): string {
        return pack(
            'PvvPPPPvvPP',
            $keyOffset,
            $keyLength,
            $status,
            $checksum,
            $dataOffset,
            $payloadLength,
            $allocatedSize,
            $mimeType,
            0,
            $createdAt,
            $updatedAt
        );
    }

    private function packHeader(
        int $dataAreaStart,
        int $keyStoreOffset,
        int $indexOffset,
        int $freeMapOffset,
        int $objectCount,
        int $deletedCount,
        ?int $version = null
    ): string {
        $prefix = pack(
            'a6vVPPPPPP',
            self::MAGIC_HEADER,
            $version ?? $this->version,
            $this->flags,
            $dataAreaStart,
            $keyStoreOffset,
            $indexOffset,
            $freeMapOffset,
            $objectCount,
            $deletedCount
        );
        $crc = crc32($prefix);

        return $prefix . pack('V', $crc);
    }

    /**
     * @throws GlueException
     */
    private function writeHeader(int $objectCount, int $deletedCount): void
    {
        $this->writeHeaderAt(
            0,
            $this->dataAreaStart,
            $this->keyStoreOffset,
            $this->indexOffset,
            $this->freeMapOffset,
            $objectCount,
            $deletedCount
        );
    }

    /**
     * @throws GlueException
     */
    private function writeHeaderAt(
        int $offset,
        int $dataAreaStart,
        int $keyStoreOffset,
        int $indexOffset,
        int $freeMapOffset,
        int $objectCount,
        int $deletedCount
    ): void {
        $bytes = $this->packHeader(
            $dataAreaStart,
            $keyStoreOffset,
            $indexOffset,
            $freeMapOffset,
            $objectCount,
            $deletedCount
        );
        $this->writeExactAt($offset, $bytes);
    }

    /**
     * @return array{magic: string, version: int, flags: int, dataAreaStart: int, keyStoreOffset: int, indexOffset: int, freeMapOffset: int, objectCount: int, deletedCount: int, headerCrc: int}
     * @throws GlueException
     */
    private function unpackHeader(string $bytes): array
    {
        $unpacked = unpack(
            'a6magic/vversion/Vflags/PdataAreaStart/PkeyStoreOffset/PindexOffset/PfreeMapOffset/PobjectCount/PdeletedCount/VheaderCrc',
            $bytes
        );

        if ($unpacked === false) {
            throw new GlueException('Unable to unpack GLUE header.');
        }

        return $unpacked;
    }

    private function packFooter(int $indexChecksum, int $stateFlag, int $timestamp): string
    {
        return pack(
            'PvvVPa8',
            $indexChecksum,
            $stateFlag,
            0,
            0,
            $timestamp,
            self::MAGIC_FOOTER
        );
    }

    /**
     * @throws GlueException
     */
    private function writeFooterAt(int $offset, int $indexChecksum, int $stateFlag, int $timestamp): void
    {
        $this->writeExactAt($offset, $this->packFooter($indexChecksum, $stateFlag, $timestamp));
    }

    /**
     * @throws GlueException
     */
    private function setFooterState(int $footerOffset, int $stateFlag, int $timestamp): void
    {
        $footer = $this->readFooterAt($footerOffset);
        $this->writeFooterAt($footerOffset, $footer['indexChecksum'], $stateFlag, $timestamp);
    }

    /**
     * @return array{indexChecksum: int, stateFlag: int, reserved1: int, reserved2: int, timestamp: int, magic: string}
     * @throws GlueException
     */
    private function readFooterAt(int $offset): array
    {
        $raw = $this->readExactAt($offset, self::FOOTER_SIZE);
        return $this->unpackFooter($raw);
    }

    /**
     * @return array{indexChecksum: int, stateFlag: int, reserved1: int, reserved2: int, timestamp: int, magic: string}
     * @throws GlueException
     */
    private function unpackFooter(string $bytes): array
    {
        $unpacked = unpack(
            'PindexChecksum/vstateFlag/vreserved1/Vreserved2/Ptimestamp/a8magic',
            $bytes
        );

        if ($unpacked === false) {
            throw new GlueException('Unable to unpack GLUE commit footer.');
        }

        return $unpacked;
    }

    private static function align8(int $size): int
    {
        return ($size + 7) & ~7;
    }

    private static function fnv1a64(string $data): int
    {
        $raw = hash('fnv1a64', $data, true);
        $unpacked = unpack('J', $raw);
        return $unpacked !== false ? (int) $unpacked[1] : 0;
    }

    /**
     * Payload/index checksum of this file: CRC32 for format 2.x, FNV-1a 64 for 1.x.
     * The value is stored in the 64-bit checksum fields (CRC32 is zero-extended). The key hash in
     * record headers stays FNV-1a 64 in both versions.
     */
    private function checksum(string $data): int
    {
        return self::checksumFor($this->version, $data);
    }

    private static function checksumFor(int $version, string $data): int
    {
        return (($version >> 8) & 0xFF) >= 2 ? crc32($data) : self::fnv1a64($data);
    }

    /**
     * @throws GlueException
     */
    private function assertWritable(): void
    {
        if ($this->readOnly || ($this->flags & self::FLAG_READ_ONLY) !== 0) {
            throw new GlueException('Container is opened in read-only mode.');
        }
    }

    /**
     * @throws GlueException
     */
    private function assertValidKey(string $key): void
    {
        $len = strlen($key);
        if ($len === 0 || $len > self::MAX_KEY_LENGTH) {
            throw new GlueException('Key length must be between 1 and ' . self::MAX_KEY_LENGTH . ' bytes.');
        }
    }

    /**
     * @return resource
     * @throws GlueException
     */
    private function assertHandle()
    {
        if (!is_resource($this->handle)) {
            throw new GlueException('GLUE container file handle is not open.');
        }

        return $this->handle;
    }

    /**
     * @throws GlueException
     */
    private function getFileSize(): int
    {
        $handle = $this->assertHandle();
        $stat = fstat($handle);
        if ($stat === false || !isset($stat['size'])) {
            throw new GlueException('Unable to determine GLUE container file size.');
        }

        return (int) $stat['size'];
    }

    /**
     * @throws GlueException
     */
    private function readExactAt(int $offset, int $length): string
    {
        $handle = $this->assertHandle();
        if ($offset < 0 || $length < 0) {
            throw new GlueException("Invalid read request (offset={$offset}, length={$length}).");
        }
        if (fseek($handle, $offset, SEEK_SET) !== 0) {
            throw new GlueException("Failed seeking to offset {$offset}.");
        }

        $buffer = '';
        $remaining = $length;

        while ($remaining > 0) {
            // bounded chunks: a hostile length must hit EOF, not allocate that many bytes up front
            $chunk = fread($handle, min($remaining, 1048576));
            if ($chunk === false || $chunk === '') {
                throw new GlueException("Unexpected EOF while reading {$length} bytes at offset {$offset}.");
            }
            $buffer .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $buffer;
    }

    /**
     * @throws GlueException
     */
    private function writeExactAt(int $offset, string $data): void
    {
        $this->writeExactToHandle($this->assertHandle(), $offset, $data);
    }

    /**
     * @param resource $handle
     * @throws GlueException
     */
    private function writeExactToHandle($handle, int $offset, string $data): void
    {
        if ($offset < 0) {
            throw new GlueException("Invalid write offset {$offset}.");
        }
        if (fseek($handle, $offset, SEEK_SET) !== 0) {
            throw new GlueException("Failed seeking to offset {$offset} for write.");
        }

        $total = strlen($data);
        $written = 0;

        while ($written < $total) {
            $bytes = fwrite($handle, substr($data, $written));
            if ($bytes === false || $bytes === 0) {
                throw new GlueException("Failed writing data at offset {$offset}.");
            }
            $written += $bytes;
        }
    }

    /**
     * @throws GlueException
     */
    private function flushSync(): void
    {
        $handle = $this->assertHandle();
        if (!fflush($handle)) {
            throw new GlueException('Failed flushing GLUE container buffers.');
        }
        if (function_exists('fsync') && !@fsync($handle)) {
            throw new GlueException('Failed to fsync the GLUE container file.');
        }
    }
}