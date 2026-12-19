# GLUE Binary Format Specification v2.0 (and legacy v1.0)

**Generic Logical Unified Entity**  
**Version:** 2.0 (1.0 remains readable and writable; see Section 11)  
**Date:** December 2026  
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
| 6–7 | 2 | Version | `uint16` | Format version (`0x0100` = v1.0, FNV-1a checksums; `0x0200` = v2.0, CRC32 checksums) | `0x0200` |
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
* **Version**: Encoded as `uint16 LE` (`0x0100` = v1.0, `0x0200` = v2.0). Readers must reject unsupported major versions. The magic bytes are identical in v1 and v2; the version field alone selects the checksum algorithm (Section 5.2.1).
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
| 4–11 | 8 | Key Hash | `uint64` | **FNV-1a 64-bit** hash of the UTF-8 Key (in both v1 and v2) | `0xA1B2C3D4E5F67890` |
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
| 12–19 | 8 | Checksum | `uint64` | Checksum of the payload data: **FNV-1a 64-bit** (v1) or **CRC32** zero-extended to 64 bits (v2) |
| 20–27 | 8 | Data Offset | `uint64` | Absolute offset of the Record Header in the Data Area |
| 28–35 | 8 | Payload Length | `uint64` | Exact size of the payload in bytes |
| 36–43 | 8 | Allocated Size | `uint64` | Aligned payload size in bytes (excluding 40B header) |
| 44–45 | 2 | MIME Type | `uint16` | Numeric MIME type code (Section 8) |
| 46–47 | 2 | Reserved | `uint16` | Reserved for alignment (`0x0000`) |
| 48–55 | 8 | Created At | `uint64` | Unix timestamp (seconds) of creation |
| 56–63 | 8 | Updated At | `uint64` | Unix timestamp (seconds) of last update |

**Total: 64 bytes per active object**

#### 5.2.1 Checksum algorithm by format version

The payload checksum (Index Entry) and the Index Checksum (Commit Footer) use the algorithm selected by the header **Version**:

| Format | Algorithm | Stored as |
| :--- | :--- | :--- |
| v1.x (`0x01xx`) | **FNV-1a 64-bit** (`offset_basis = 0xcbf29ce484222325`, `prime = 0x100000001b3`) | `uint64 LE` |
| v2.x (`0x02xx`) | **CRC32** (IEEE 802.3, polynomial `0xEDB88320` reflected, i.e. zlib `crc32`) | `uint32` value zero-extended to `uint64 LE` |

Rationale for v2: FNV-1a is inherently serial (each byte depends on the previous result) and runs at roughly 0.7 GB/s even in C, so it dominated read and write cost for payloads of a few KB and above. CRC32 is available in the standard library of Python (`zlib.crc32`) and PHP (`crc32()`), needs no native extension, and runs at memory-bandwidth speed on current CPUs. CRC32 detects accidental corruption (any burst up to 32 bits, all odd numbers of bit flips with the usual polynomial properties), but it is not a cryptographic hash: it does not protect against deliberate tampering.

The **Key Hash** in Record Headers is FNV-1a 64-bit in **both** versions (keys are short and the value is only a hint during index rebuilds). The Header, Record Header and Journal CRC32 fields are CRC32 in both versions.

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
| 0–7 | 8 | Index Checksum | `uint64` | Checksum of the entire Index Area bytes (FNV-1a 64-bit in v1, zero-extended CRC32 in v2; Section 5.2.1) |
| 8–9 | 2 | State Flag | `uint16` | `0x0000` = CLEAN, `0x0001` = DIRTY |
| 10–11 | 2 | Reserved | `uint16` | Reserved (`0x0000`) |
| 12–15 | 4 | Reserved | `uint32` | Reserved (`0x00000000`) |
| 16–23 | 8 | Last Operation Timestamp | `uint64` | Unix timestamp of last committed operation |
| 24–31 | 8 | Footer Magic | `char[8]` | Fixed identifier: `"GLUEEND\x00"` |

**Total: 32 bytes**

### 6.2 Crash-Safe Write Protocol (revision 1.0.2)

> **Revision note (1.0.2).** Earlier drafts described a "copy-on-write" sequence in which the previous snapshot stayed intact until the header switch. That is not true of the layout: the new Key Store, Index and Free-Space Map (and records appended at the end of the Data Area) are written starting at the **same offset** as the previous ones, so a crash could destroy the last committed snapshot. Writers MUST use the rollback journal below. The on-disk layout of the container itself is unchanged.

Every mutating operation (`ADD`, `UPDATE`, `DELETE`, or a batch of them) executes under an exclusive file lock (`LOCK_EX`) held for the whole transaction:

1. **Journal.** Read the Fixed Header and everything from `KeyStoreOffset` to the end of the file (the *tail*: Key Store, Index, Free-Space Map, Footer). Write them to the sidecar file `<container>.journal` (format in 6.4), `fsync` the journal file, then `fsync` the containing directory.
2. Write new Data Records only into free blocks of the **last committed** Free-Space Map or at the end of the Data Area (`KeyStoreOffset`). Blocks released by `UPDATE`/`DELETE` during the transaction MUST NOT be allocated again before the commit, because the last committed index still references them.
3. Write the new Key Store, Index, Free-Space Map and a `CLEAN` Commit Footer (`Index Checksum = Checksum(IndexBytes)` per Section 5.2.1) starting at the new end of the Data Area, then overwrite the Fixed Header, then truncate the file to `Footer End`.
4. `fsync` the container file once.
5. Delete the journal and `fsync` the directory. **This is the commit point.**
6. Optionally flag the released Data Records `DELETED` (cosmetic, best effort, not journaled).

Atomicity does not depend on the order of steps 3–4: until step 5 completes, the journal is sufficient to restore the previous snapshot.

### 6.3 Automatic Recovery Protocol

Upon `OPEN`:

0. If `<container>.journal` exists, validate it (6.4). A valid journal means a transaction was interrupted: restore the saved header and tail, truncate the file to the saved size, `fsync`, delete the journal, `fsync` the directory, then continue. A torn/invalid journal was never completed (the container was not modified yet) and is simply deleted. A read-only open that finds a valid journal MUST fail with an error asking for a read-write open.
1. Read and validate the 64-byte Fixed Header (Magic, Version, Header CRC32).
2. Read the last 32 bytes (`FileSize - 32`) as the Commit Footer and validate `Footer Magic == "GLUEEND\x00"`.
3. If `State Flag == CLEAN` (`0x0000`), verify `Index Checksum` matches the Index Area referenced by the Header and proceed normally.
4. If `State Flag == DIRTY` (`0x0001`) or `Footer Magic` is invalid (interrupted write):
   * Read the Index Area at `header.indexOffset` (length `header.freeMapOffset - header.indexOffset`), which still reflects the last committed snapshot.
   * Recompute the end of the last committed Free-Space Map (`footerOffset`), truncate any uncommitted trailing data after `footerOffset + 32`, rewrite a valid `CLEAN` Commit Footer with the verified `Index Checksum`, and flush.

### 6.4 Rollback Journal Format

All integers little-endian.

| Offset | Size | Field | Description |
| :--- | :--- | :--- | :--- |
| 0 | 8 | Magic | `"GLUEJRN1"` |
| 8 | 4 | Version | `1` |
| 12 | 8 | Original File Size | Size of the container before the transaction |
| 20 | 8 | Tail Offset | Previous `KeyStoreOffset` |
| 28 | 8 | Tail Length | `Original File Size - Tail Offset` |
| 36 | 64 | Saved Header | Previous Fixed Header |
| 100 | Tail Length | Saved Tail | Previous Key Store + Index + Free-Space Map + Footer |
| 100+Tail | 4 | CRC32 | `crc32` of all preceding journal bytes |

A journal belongs to the container file with the same name and must be kept alongside it.


---

## 7. OPTIMIZE Operation (Physical Compaction)

`OPTIMIZE` eliminates all fragmentation, deleted records, and dead keys in the Key Store:

1. Create a temporary file `<filename>.glue.tmp.<pid>` in the same directory (guaranteeing same-filesystem atomic rename).
2. Write a fresh 64-byte Header (`State = DIRTY` in Footer).
3. Stream each `ACTIVE` record sequentially from the source container into the temporary container (8-byte aligned, contiguous, zero holes).
4. Write the compacted Key Store, compacted Index Area, empty Free-Space Map (`0` entries), and `CLEAN` Commit Footer.
5. Update the temporary file's 64-byte Header (`Deleted Count = 0`) and flush to disk (`fflush` / `fsync`).
6. Close handles as required by the OS, atomically replace the original file (`rename(temp, original)`) and `fsync` the containing directory so the rename itself is durable.

`OPTIMIZE` keeps the file's format version. With the upgrade option it writes a v2 file instead, verifying each payload against its old checksum before stamping the new one (Section 11). Space requirement: the compacted copy is written next to the original, so the filesystem needs free space of about the size of the live data until the replace completes.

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
* `0x40..0x5F` (32B): Commit Footer (`IndexChecksum = FNV1A64("") = 0xCBF29CE484222325` in LE for v1; `CRC32("") = 0` for v2; `StateFlag = 0x0000 CLEAN`, `Timestamp`, `"GLUEEND\x00"`).
* The dump above is a **v1.0** file. A v2.0 empty file differs only in the Version bytes (`00 02`, offsets `0x06..0x07`), in the Header CRC32, and in the footer's `IndexChecksum`, which is all zeros.

---

## 10. Scalability & Concurrency Notes

* **Concurrency**: Unlimited concurrent readers via shared locks (`LOCK_SH`); serialized writers via exclusive locks (`LOCK_EX`) held for the entire transaction. Every commit rewrites Key Store, Index and Free-Space Map, so its cost is O(number of objects); group many mutations into one transaction. A reader keeps its index in memory and does not observe changes made after it opened the file.
* **Memory Footprint**: Keeping compact index pointers in RAM allows handling 500,000+ objects within standard PHP shared-hosting memory limits (128–256 MB). For multi-million object datasets, shard across multiple `.glue` containers using a deterministic key prefix or hash ring.

---

## 11. Format Versions and Migration

* **Layout**: v1 and v2 share the same binary layout, record structure, journal and recovery rules. They differ only in the checksum algorithm (Section 5.2.1), selected by the header Version.
* **Readers**: A v2-capable library must read both v1.x and v2.x files. A v1-only library must refuse a v2 file with a clear error (`Unsupported GLUE major version: 2`), because it would otherwise report false checksum errors or, worse, append records with a different algorithm.
* **Writers**: A library keeps writing a file with the algorithm of the file's own Version; algorithms are never mixed inside one file. New files are created as v2 by default; creating a v1 file must be requested explicitly.
* **Conversion**: `optimize(upgrade)` rewrites the file as v2. While copying, every payload is verified against its **old** checksum before the new one is computed; any mismatch aborts the conversion and leaves the original file untouched. Conversion is never implicit, because the resulting file is no longer readable by v1-only libraries.
* **Recovery**: The rollback journal (Section 6.4) stores the raw header and tail of the file, so it works unchanged for both versions, and a journal written by one language implementation is recovered by the other.

### 11.1 Reader validation (damaged or untrusted files)

A reader MUST validate the following before using any offset or length taken from the file, and MUST reject a violation with a format error (never with an unrelated runtime error, an unbounded allocation or a seek/write far beyond the end of the file). All values are unsigned 64-bit: implementations with signed integers MUST treat values `>= 2^63` as invalid.

1. **Header**: `64 <= Data Area Start <= Key Store Offset <= Index Offset <= Free-Space Map Offset <= file size`.
2. **Index entries**: the key lies inside `[Key Store Offset, Index Offset)`; for an active entry, `Data Offset >= Data Area Start`, `Payload Length <= Allocated Size` and `Data Offset + 40 + Allocated Size <= Key Store Offset`. Keys are UTF-8.
3. **Free-Space Map**: every block has a non-zero size and lies inside `[Data Area Start, Key Store Offset)`.
4. **Writers only**: active records and free blocks MUST NOT overlap each other (a writer allocates from the Free-Space Map, so an overlap would overwrite live data).

Checksums (Section 5.2.1) detect accidental corruption only; they are not a defence against a deliberately crafted file, which is why the structural checks above are required in addition.

---

## 12. License

Released under the **MIT License**.

---
