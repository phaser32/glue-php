# GLUE PHP (`glue-php`)

**GLUE PHP** is a lightweight, zero-external-dependency PHP library implementing the **GLUE Binary Format v1.0** (`.glue`) container specification. Inspired by IBM VSAM record/index concepts and designed for single-file portability, it provides deterministic random access, in-place free-space reuse, optional payload integrity verification, and crash-safe metadata commits.

## Key Features

- **Single-File Binary Container (`.glue`)**: Stores metadata, 8-byte aligned records, keys, index entries, free-space tracking, and a commit footer inside a single portable file.
- **Zero Heavy Dependencies**: Requires only PHP `^8.1` with standard `ext-hash` (`fnv1a64`, used for key hashes and legacy 1.0 files) and `ext-zlib` (`crc32`, used for the format 2.0 checksums) — ideal for shared hosting, CLI tools, asset bundles, and embedded/local data stores.
- **Random Access & Mutable Operations**: Supports adding, reading, updating, deleting, listing keys, checking existence, and safely extracting active entries without rewriting the whole archive on every change.
- **Best-Fit Free-Space Map & Coalescing**: Reclaims space from deleted or shrunk records using best-fit allocation and merges adjacent free blocks to curb internal fragmentation.
- **Journaled Atomic Commits & Crash Recovery**: Each `add`/`update`/`delete` saves the previous header and metadata to a short-lived `<file>.journal` (fsynced) before touching them and `fsync`s the container once at commit; an interrupted write is rolled back by the next read-write `open()`. Legacy `DIRTY` footers are still recovered. The journal format is shared with `glue-python`, so either library can recover a file the other left mid-write.
- **Built-in MIME Type Registry & Auto-Detection**: Includes standard MIME mappings, signature-based content detection, and custom type registration.

## Why GLUE?

| Capability | `.tar` | `.zip` | SQLite / DB-Backed (e.g., Barecat) | GLUE v1.0 (`glue-php`) |
| :--- | :--- | :--- | :--- | :--- |
| Single portable file | Yes | Yes | Yes (DB file + blobs) | Yes (`.glue`) |
| Direct indexed lookup | No (sequential scan) | Via central directory | Via SQL / B-tree | Yes (in-memory index from disk) |
| Delete / Update without full archive rewrite | No | Poor / entry rewrite | Yes | Yes (free-space map + `optimize()`) |
| External database / extra extensions | None | `ext-zip` / `zlib` | SQLite / DB engine | None (`ext-hash`, `ext-zlib`) |
| Crash-safe commits (rollback journal) | No | No | Yes | Yes (v1.0.2+) |

## Requirements

- **PHP**: `^8.1`
- **Extensions**: `ext-hash`, `ext-zlib`
- **Development / Testing**: PHPUnit (`^10.0 || ^11.0`) via Composer

## Installation

Install via Composer:

```bash
composer require phaserdesign/glue-php
```

Clone for local development and run the test suite:

```bash
git clone https://github.com/phaserdesign/glue-php.git
cd glue-php
composer install
composer test
```

## Quick Start

```php
<?php

declare(strict_types=1);

use Glue\GlueContainer;
use Glue\MimeTypes;

require __DIR__ . '/vendor/autoload.php';

$containerPath = __DIR__ . '/assets.glue';

// Create a new GLUE container
$container = GlueContainer::create($containerPath);

// Add objects (explicit MIME code or automatic detection)
$container->add('config/app.json', json_encode(['env' => 'production']), MimeTypes::APPLICATION_JSON);
$container->add('images/avatar.png', $pngBinaryBytes);

// Read an object with checksum verification (CRC32 in format 2.0)
$entry = $container->read('config/app.json', true);
echo $entry['data'];

// Update an existing object
$container->update('config/app.json', json_encode(['env' => 'staging']));

// Delete an object (marks record and registers free space)
$container->delete('images/avatar.png');

// Check fragmentation and compact when needed
$stats = $container->stats();
if ($container->needsOptimize(0.25)) {
    $container->optimize();
}

// Safely extract all active entries to a directory
$container->extract(__DIR__ . '/extracted');

$container->close();
```

## Format Versions (1.0 and 2.0)

New files are created as **format 2.0** (CRC32 checksums, same binary layout as 1.0; see `docs/SPECIFICATION.md`, sections 5.2.1 and 11). Format 1.0 files are still read and written, each with its own algorithm.

* Files created by this version are **refused by 1.0.x libraries** with `Unsupported GLUE major version: 2`. To keep producing legacy files: `GlueContainer::create($path, 0, false, 1)`.
* To convert an old file while compacting it: `$container->optimize(true);`. Every payload is verified against its old checksum first; on a mismatch the conversion aborts and the original file is untouched.
* Reader hardening: damaged or hostile files are rejected with `GlueException` (region offsets, index entries, free-map blocks and, for writers, overlaps are validated before use). A fuzzer over 38,000 damaged files found sparse file growth on writable open in the previous code; it is fixed and covered by `tests/ReaderRobustnessTest.php`.
* Integrity scope: CRC32 (and FNV-1a in 1.0 files) detects accidental corruption only; it is not tamper-proof. For tamper evidence, sign or hash the file externally.
* `optimize()` now also `fsync`s the compacted copy before the atomic rename and the directory afterwards.

## Binary Layout Overview

A `.glue` v1.0 container is structured sequentially as:

```text
+-------------------------------------------------------------------+
| Fixed Header (64 bytes)                                           |
+-------------------------------------------------------------------+
| Data Area (8-byte aligned REC1 records + padded payloads)         |
+-------------------------------------------------------------------+
| Key Store (UTF-8 key strings)                                     |
+-------------------------------------------------------------------+
| Index Area (64-byte fixed metadata entries)                       |
+-------------------------------------------------------------------+
| Free-Space Map (16-byte offset/size entries for available holes)  |
+-------------------------------------------------------------------+
| Commit Footer (32 bytes: checksum, CLEAN/DIRTY state, magic)      |
+-------------------------------------------------------------------+
```

For full byte-level offsets, field types, and recovery rules, see [`docs/SPECIFICATION.md`](docs/SPECIFICATION.md).

## Benchmarks & Cross-Language Verification

The `benchmarks/bench_verify.php` script measures read-only open time and full integrity verification in PHP against containers produced by the Python benchmark suite (`glue-python/benchmarks/bench_rag.py`).

### Suggested Repository Layout Addition

```text
glue-php/
├── benchmarks/
│   └── bench_verify.php
```

### How to Run

1. Generate the benchmark fixtures and `general_manifest.json` using `glue-python`:

```bash
python3 glue-python/benchmarks/bench_rag.py --items 500 --chunks 1000 --seed 42 --out-dir /tmp/glue-rag-bench
```

2. Run the PHP verification and timing script against the generated directory:

```bash
php benchmarks/bench_verify.php --dir /tmp/glue-rag-bench --iterations 5 --report /tmp/glue-rag-bench/php_report.json
```

### Options

- `--dir <path>`: Directory containing `general.glue`, `general_manifest.json`, and optional `rag_corpus.glue` (default: `/tmp/glue-rag-bench`).
- `--iterations <n>`: Number of full open-and-verify cycles used to compute average timings (default: `1`).
- `--report <json_path>`: Optional path where a JSON summary report is written.
- `--help`: Prints CLI usage information.

Keep generated test files (`*.glue`, `general_manifest.json`, `*_report.json`) outside tracked source files or ignored via `.gitignore`.

## License

This project is licensed under the [MIT License](LICENSE).