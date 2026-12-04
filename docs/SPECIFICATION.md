# GLUE Binary Format Specification v1.0

**Generic Logical Unified Entity**  
**Version:** 1.0  
**Date:** November 2026  
**Status:** Final  

---

## 1. Introduction

GLUE is a single-file, self-contained binary container format designed for aggregating thousands or millions of small-to-medium files into a single physical file, without compression, while maintaining direct **O(1)** access to individual objects.

Inspired by mainframe **VSAM** (Virtual Storage Access Method) datasets, GLUE solves the **inode explosion problem** in shared hosting environments, accelerates bulk transfers over FTP/SFTP, and provides a portable, zero-dependency container for dynamic CMS assets and AI/RAG document collections.

### 1.1 Design Principles

1. **Physical Aggregation**: Many logical objects stored in a single physical container (`.glue` file).
2. **Direct Indexing**: Each object is identified by a unique UTF-8 key pointing directly to its byte offset and length.
3. **Selective O(1) Access**: Retrieval via `seek`/`read` without scanning or decompressing the container.
4. **DELETE / UPDATE / OPTIMIZE Lifecycle**: Logical deletion (`DELETE`) and updates (`UPDATE`) reclaim blocks via an inline Free-Space Map; physical compaction is handled separately by an atomic `OPTIMIZE` operation.
5. **Crash-Safety**: Copy-on-write metadata updates combined with a 32-byte Commit Footer (`CLEAN`/`DIRTY` state flag) for deterministic recovery.
6. **Zero External Dependencies**: Self-contained binary layout requiring no external database (such as SQLite) or compression libraries.

### 1.2 Format Comparison

| Feature | `.tar` | `.zip` | Barecat | **GLUE v1.0** |
| :--- | :--- | :--- | :--- | :--- |
| **Structure** | Single stream | Single archive | Multi-file (shards + SQLite) | **Single-file self-contained** |
| **External Dependencies** | None | None | Requires SQLite | **None (pure binary)** |
| **Random Access** | O(n) sequential scan | O(1) via Central Dir | O(1) via SQLite | **O(1) via inline binary index** |
| **DELETE Support** | No | Requires full rewrite | No (append-only) | **Yes (logical + FreeMap reuse)** |
| **UPDATE Support** | No | Requires full rewrite | No | **Yes (copy-on-write + reuse)** |
| **Compaction** | N/A | Full rewrite | N/A | **Explicit atomic `OPTIMIZE`** |
| **Target Workload** | Sequential backups | Static distribution | Static ML training sets | **Dynamic CMS, SaaS, RAG/AI assets** |

### 1.3 Format Characteristics

* **File Extension**: `.glue`
* **Byte Order**: Little-Endian (all multi-byte integers)
* **Alignment**: 8-byte aligned records for optimal I/O performance on modern architectures
* **Compression**: Not included in v1 (raw binary storage; already-compressed media and embeddings incur zero CPU overhead)
* **Encryption**: Reserved for future versions (Header Flag bit 1)

---

## 2. Container Structure Overview

A `.glue` file consists of five contiguous areas laid out in a strict deterministic order:

```text
+--------------------------------------------------------------------------+
| 1. FIXED HEADER (64 bytes - Offset 0)                                    |
|    Magic Bytes | Version | Flags | Area Pointers | Counters | CRC32      |
+--------------------------------------------------------------------------+
| 2. DATA AREA (Offset 64 -> KeyStore Offset)                              |
|    [Record Header (40B) + Payload + 8B Padding] ... [Free Blocks] ...    |
+--------------------------------------------------------------------------+
| 3. KEY STORE (KeyStore Offset -> Index Offset)                           |
|    Contiguous UTF-8 Key Strings (unterminated, length in Index Entry)    |
+--------------------------------------------------------------------------+
| 4. INDEX AREA (Index Offset -> FreeMap Offset)                           |
|    Array of fixed 64-byte Index Entries                                  |
+--------------------------------------------------------------------------+
| 5. FREE-SPACE MAP (FreeMap Offset -> FileSize - 32)                      |
|    Array of fixed 16-byte Free Block Entries                             |
+--------------------------------------------------------------------------+
| 6. COMMIT FOOTER (Last 32 bytes - FileSize - 32)                         |
|    Index Checksum | State Flag (CLEAN/DIRTY) | Timestamp | Magic End     |
+--------------------------------------------------------------------------+
```

Because the metadata areas are contiguous and the Commit Footer always occupies the final 32 bytes of the file, every area size is derived deterministically from the Header pointers:

* `Data Area Size = KeyStore Offset - Data Area Start Offset`
* `Key Store Size = Index Offset - KeyStore Offset`
* `Index Size = FreeMap Offset - Index Offset`
* `FreeMap Size = (FileSize - 32) - FreeMap Offset`

In an empty newly created container with 0 objects, `KeyStore Offset = Index Offset = FreeMap Offset = 64`, followed immediately by the 32-byte Commit Footer for a total initial file size of 96 bytes.

---

## 3. Fixed Header (64 bytes)

The Fixed Header occupies bytes `0..63` of every `.glue` file.

### 3.1 Header Structure

| Offset | Size | Field | Type | Description | Initial Value |
| :--- | :--- | :--- | :--- | :--- | :--- |
| 0–5 | 6 | Magic Bytes | `char[6]` | Format identifier: `"GLUE\x00\x01"` | `"GLUE\x00\x01"` |
| 6–7 | 2 | Version | `uint16` | Format version (`0x0100` = v1.0) | `0x0100` |
| 8–11 | 4 | Flags | `uint32` | Configuration bitmask | `0x00000000` |
| 12–19 | 8 | Data Area Start Offset | `uint64` | Offset where Data Area begins | `64` (`0x40`) |
| 20–27 | 8 | KeyStore Offset | `uint64` | Offset where Key Store begins | `64` (`0x40`) |
| 28–35 | 8 | Index Offset | `uint64` | Offset where Index Area begins | `64` (`0x40`) |
| 36–43 | 8 | FreeMap Offset | `uint64` | Offset where Free-Space Map begins | `64` (`0x40`) |
| 44–51 | 8 | Object Count | `uint64` | Number of **active** objects | `0` |
| 52–59 | 8 | Deleted Count | `uint64` | Number of logically **deleted** objects | `0` |
| 60–63 | 4 | Header CRC32 | `uint32` | IEEE 802.3 CRC32 of bytes `0..59` | Calculated |

**Total: 64 bytes**

### 3.2 Field Details

* **Magic Bytes**: Fixed sequence `0x47 0x4C 0x55 0x45 0x00 0x01` (ASCII `"GLUE"` + null byte + major version hint).
* **Version**: Encoded as `uint16 LE` (`0x0100` = v1.0). Readers must reject unsupported major versions.
* **Flags**: Bitmask for extensions:
  * Bit 0 (`0x01`): Compression enabled (reserved for v2)
  * Bit 1 (`0x02`): Encryption enabled (reserved for v2)
  * Bit 2 (`0x04`): Read-only mode
  * Bits 3–31: Reserved (must be `0`)
* **Area Offsets (`Data Area Start`, `KeyStore`, `Index`, `FreeMap`)**: Explicit 64-bit offsets enabling direct `seek` access without sequential scans.
* **Object Count / Deleted Count**: `Object Count` tracks active objects; `Deleted Count` tracks logically deleted records still occupying space in the Data Area. Recommended auto-optimize threshold: `Deleted Count / (Object Count + Deleted Count) > 0.25`.
* **Header CRC32**: Standard CRC32 calculated over bytes `0..59`. If mismatched, the container header is corrupt and must not be opened.

---

## 4. Data Area Record Structure

Every object stored in the Data Area is preceded by a fixed **40-byte Record Header**. This enables O(1) verification on read and sequential record scanning during disaster recovery (`REPAIR`).

### 4.1 Record Header Structure

| Offset | Size | Field | Type | Description | Example |
| :--- | :--- | :--- | :--- | :--- | :--- |
| 0–3 | 4 | Record Magic | `char[4]` | Record identifier: `"REC1"` | `0x52 0x45 0x43 0x31` |
| 4–11 | 8 | Key Hash | `uint64` | **FNV-1a 64-bit** hash of the UTF-8 Key | `0xA1B2C3D4E5F67890` |
| 12–19 | 8 | Payload Length | `uint64` | Exact payload size in bytes | `15342` |
| 20–27 | 8 | Allocated Size | `uint64` | Payload size rounded up to multiple of 8 | `15344` |
| 28–29 | 2 | Status | `uint16` | `0x0001` = ACTIVE, `0x0000` = DELETED | `0x0001` |
| 30–31 | 2 | Reserved | `uint16` | Reserved for alignment (`0x0000`) | `0x0000` |
| 32–35 | 4 | Record CRC32 | `uint32` | CRC32 of bytes `0..31` of this Record Header | Calculated |
| 36–39 | 4 | Reserved | `uint32` | Reserved for future extensions (`0x00000000`) | `0x00000000` |

**Total: 40 bytes**

### 4.2 Field Details

* **Record Magic**: Fixed `"REC1"` (`0x52 0x45 0x43 0x31`).
* **Key Hash**: 64-bit FNV-1a hash of the UTF-8 key string, enabling fast probabilistic matching during index rebuilds without reading the Key Store.
* **Payload Length vs. Allocated Size**: `Payload Length` is the exact byte length of the object; `Allocated Size` is `((Payload Length + 7) & ~7)`. The total on-disk footprint of a record is `40 + Allocated Size` bytes.
* **Status**: `0x0001` = ACTIVE, `0x0000` = DELETED. When deleted, the entire `40 + Allocated Size` block becomes eligible for the Free-Space Map.
* **Record CRC32**: Standard CRC32 over bytes `0..31` of the Record Header.

### 4.3 Payload and Alignment Padding

Immediately following the 40-byte Record Header is the raw binary payload, followed by `Allocated Size - Payload Length` zero bytes (`0x00`) so the next Record Header starts on an 8-byte boundary.

---

## 5. Metadata Areas: Key Store, Index, and Free-Space Map

GLUE v1 uses a **Copy-on-Write** strategy for metadata: whenever objects are added, updated, or deleted, the updated Key Store, Index Area, Free-Space Map, and Commit Footer are written cleanly past the end of the Data Area, and the 64-byte Fixed Header is updated atomically only after flushing metadata to disk.

### 5.1 Key Store (String Pool)

A contiguous stream of raw UTF-8 key strings (no null terminators). Each key's start offset and byte length (1 to 65,535 bytes; implementations may enforce a practical cap such as 255 or 1024 bytes) are stored in its corresponding Index Entry. Deleted keys remain as dead space until `OPTIMIZE` compacts the container.

### 5.2 Index Entry (64 bytes, fixed)

The Index Area consists of `Object Count` consecutive 64-byte entries:

| Offset | Size | Field | Type | Description |
| :--- | :--- | :--- | :--- | :--- |
| 0–7 | 8 | Key Offset | `uint64` | Absolute file offset of the UTF-8 key in the Key Store |
| 8–9 | 2 | Key Length | `uint16` | Byte length of the key string |
| 10–11 | 2 | Status | `uint16` | `0x0001` = ACTIVE |
| 12–19 | 8 | Checksum | `uint64` | **FNV-1a 64-bit** checksum of the payload data |
| 20–27 | 8 | Data Offset | `uint64` | Absolute offset of the Record Header in the Data Area |
| 28–35 | 8 | Payload Length | `uint64` | Exact size of the payload in bytes |
| 36–43 | 8 | Allocated Size | `uint64` | Aligned payload size in bytes (excluding 40B header) |
| 44–45 | 2 | MIME Type | `uint16` | Numeric MIME type code (Section 8) |
| 46–47 | 2 | Reserved | `uint16` | Reserved for alignment (`0x0000`) |
| 48–55 | 8 | Created At | `uint64` | Unix timestamp (seconds) of creation |
| 56–63 | 8 | Updated At | `uint64` | Unix timestamp (seconds) of last update |

**Total: 64 bytes per active object**

GLUE v1 standardizes on **FNV-1a 64-bit** (`offset_basis = 0xcbf29ce484222325`, `prime = 0x100000001b3`) stored as `uint64 LE` (or native 64-bit unsigned integer). It is natively supported in C, Python, Rust, Go, and PHP (`hash('fnv1a64', ...)`), requires zero external libraries, and processes payloads in a single streaming pass without memory duplication.

### 5.3 Free-Space Map Entry (16 bytes, fixed)

Tracks reusable holes in the Data Area (each representing a full record slot: `40 + Allocated Size` bytes):

| Offset | Size | Field | Type | Description |
| :--- | :--- | :--- | :--- | :--- |
| 0–7 | 8 | Block Offset | `uint64` | Absolute offset of the free record slot in the Data Area |
| 8–15 | 8 | Block Size | `uint64` | Total reusable byte size (`40 + Allocated Size`) |

**Allocation & Coalescing Strategy:**
* Adjacent free blocks in the Free-Space Map are coalesced (merged) upon deletion.
* When inserting a new record requiring `TotalNeeded = 40 + Allocated Size` bytes, the allocator scans the Free-Space Map using **Best-Fit** (smallest block with `Block Size >= TotalNeeded`).
* If a free block is larger than `TotalNeeded` and the remainder is at least `48` bytes (`40B Record Header + 8B minimum aligned slot`), the block is split and the remainder stays in the Free-Space Map.
* If no free block fits, the record is appended at the end of the Data Area (`KeyStore Offset`).

---

## 6. Commit Footer and Crash Recovery

The Commit Footer is always the **final 32 bytes** of a `.glue` file (`FileSize - 32`).

### 6.1 Footer Structure (32 bytes, fixed)

| Offset | Size | Field | Type | Description |
| :--- | :--- | :--- | :--- | :--- |
| 0–7 | 8 | Index Checksum | `uint64` | **FNV-1a 64-bit** checksum of the entire Index Area bytes |
| 8–9 | 2 | State Flag | `uint16` | `0x0000` = CLEAN, `0x0001` = DIRTY |
| 10–11 | 2 | Reserved | `uint16` | Reserved (`0x0000`) |
| 12–15 | 4 | Reserved | `uint32` | Reserved (`0x00000000`) |
| 16–23 | 8 | Last Operation Timestamp | `uint64` | Unix timestamp of last committed operation |
| 24–31 | 8 | Footer Magic | `char[8]` | Fixed identifier: `"GLUEEND\x00"` |

**Total: 32 bytes**

### 6.2 Crash-Safe Write Protocol

Every mutating operation (`ADD`, `UPDATE`, `DELETE`) executes the following sequence under an exclusive file lock (`LOCK_EX`):

1. Mark the current Commit Footer `State Flag = DIRTY` (`0x0001`) and flush.
2. Write the new Data Record (into a free block not referenced by the previous committed index, or appended at the end of the Data Area). For `DELETE` or `UPDATE`, keep the previous data intact until the new metadata is committed so a crash before step 7 leaves the previous snapshot intact.
3. Write the updated Key Store starting at the new end of the Data Area.
4. Write the updated Index Area immediately after the Key Store.
5. Write the updated Free-Space Map immediately after the Index Area.
6. Write a new Commit Footer with `State Flag = DIRTY` and `Index Checksum = FNV1A64(IndexBytes)`, then flush (`fflush` / `fsync`).
7. Atomically overwrite the 64-byte Fixed Header at offset `0` with the new pointers and counters, then flush (`fflush` / `fsync`).
8. Overwrite the Commit Footer `State Flag = CLEAN` (`0x0000`) and flush.
9. Truncate any trailing bytes past `Footer End` and release `LOCK_EX`.

### 6.3 Automatic Recovery Protocol

Upon `OPEN`:

1. Read and validate the 64-byte Fixed Header (Magic, Version, Header CRC32).
2. Read the last 32 bytes (`FileSize - 32`) as the Commit Footer and validate `Footer Magic == "GLUEEND\x00"`.
3. If `State Flag == CLEAN` (`0x0000`), verify `Index Checksum` matches the Index Area referenced by the Header and proceed normally.
4. If `State Flag == DIRTY` (`0x0001`) or `Footer Magic` is invalid (interrupted write):
   * Read the Index Area at `header.indexOffset` (length `header.freeMapOffset - header.indexOffset`), which still reflects the last committed snapshot.
   * Recompute the end of the last committed Free-Space Map (`footerOffset`), truncate any uncommitted trailing data after `footerOffset + 32`, rewrite a valid `CLEAN` Commit Footer with the verified `Index Checksum`, and flush.

---

## 7. OPTIMIZE Operation (Physical Compaction)

`OPTIMIZE` eliminates all fragmentation, deleted records, and dead keys in the Key Store:

1. Create a temporary file `<filename>.glue.tmp.<pid>` in the same directory (guaranteeing same-filesystem atomic rename).
2. Write a fresh 64-byte Header (`State = DIRTY` in Footer).
3. Stream each `ACTIVE` record sequentially from the source container into the temporary container (8-byte aligned, contiguous, zero holes).
4. Write the compacted Key Store, compacted Index Area, empty Free-Space Map (`0` entries), and `CLEAN` Commit Footer.
5. Update the temporary file's 64-byte Header (`Deleted Count = 0`) and flush to disk (`fflush` / `fsync`).
6. Close handles as required by the OS and atomically replace the original file (`rename(temp, original)`).

---

## 8. MIME Type Mapping Table

| Code | MIME Type | Description |
| :--- | :--- | :--- |
| `0x0000` | `application/octet-stream` | Unknown or generic binary |
| `0x0001` | `image/jpeg` | JPEG image |
| `0x0002` | `image/png` | PNG image |
| `0x0003` | `image/webp` | WebP image |
| `0x0004` | `image/gif` | GIF image |
| `0x0010` | `application/pdf` | PDF document |
| `0x0011` | `application/msword` | Legacy Word document (`.doc`) |
| `0x0012` | `application/vnd.openxmlformats-officedocument.wordprocessingml.document` | Word document (`.docx`) |
| `0x0020` | `video/mp4` | MP4 video |
| `0x0021` | `video/quicktime` | QuickTime video (`.mov`) |
| `0x0030` | `audio/mpeg` | MP3 audio |
| `0x0040` | `application/zip` | ZIP archive |
| `0x00FF` | `text/plain` | Plain text |

Codes `0x0100–0xFFFF` are reserved for application-defined custom MIME types.

---

## 9. Hex Dump of an Empty Initialized `.glue` File (96 bytes)

```text
Offset   00 01 02 03 04 05 06 07 08 09 0A 0B 0C 0D 0E 0F
----------------------------------------------------------------
00000000 47 4C 55 45 00 01 00 01 00 00 00 00 40 00 00 00  GLUE........@...
00000010 00 00 00 00 40 00 00 00 00 00 00 00 40 00 00 00  ....@.......@...
00000020 00 00 00 00 40 00 00 00 00 00 00 00 00 00 00 00  ....@...........
00000030 00 00 00 00 00 00 00 00 00 00 00 00 XX XX XX XX  ................
00000040 25 23 22 84 E4 9C F2 CB 00 00 00 00 00 00 00 00  %#".............
00000050 TT TT TT TT TT TT TT TT 47 4C 55 45 45 4E 44 00  ........GLUEEND.
```

* `0x00..0x3F` (64B): Fixed Header (`DataStart = 0x40`, `KeyStoreOffset = 0x40`, `IndexOffset = 0x40`, `FreeMapOffset = 0x40`, `ObjectCount = 0`, `DeletedCount = 0`, `HeaderCRC32`).
* `0x40..0x5F` (32B): Commit Footer (`IndexChecksum = FNV1A64("") = 0xCBF29CE484222325` in LE, `StateFlag = 0x0000 CLEAN`, `Timestamp`, `"GLUEEND\x00"`).

---

## 10. Scalability & Concurrency Notes

* **Concurrency**: Unlimited concurrent readers via shared locks (`LOCK_SH`); serialized writers via exclusive locks (`LOCK_EX`).
* **Memory Footprint**: Keeping compact index pointers in RAM allows handling 500,000+ objects within standard PHP shared-hosting memory limits (128–256 MB). For multi-million object datasets, shard across multiple `.glue` containers using a deterministic key prefix or hash ring.

---

## 11. License

Released under the **MIT License**.